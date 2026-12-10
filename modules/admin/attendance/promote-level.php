<?php
/**
 * AJAX endpoint: assign or promote a student's level, from either the
 * attendance register (class_session_id given) or a student's profile page
 * (class_session_id omitted). A level is GLOBAL to the student — not tied to
 * a branch — so this never writes a branch; class_session_id here is only
 * used to resolve which branch to check a teacher's access against (their
 * credit balance, reported back for the register's live badge, is global
 * too — see credit_balance()). Any teacher assigned to a branch the student
 * attends may do this; an admin/super admin may always do it. Delegates the
 * write (end old ACTIVE row, insert new one) to assign_student_level(),
 * which also serves as the promotion history.
 *
 * Optionally also converts the old level's credit balance into the new level
 * (convert=1). The credit COUNT never changes — the same balance carries over
 * 1:1, logged as a pair of CONVERSION ledger entries. If the new level's
 * price-per-class is higher, the price gap on those credits is billed as a
 * one-off invoice (a plain student_class_payments ONE_TIME row) that must be
 * created for the promotion to proceed at all — there's no "promote without
 * paying" path once a higher-priced conversion has been requested, otherwise
 * a student could sidestep the price gap entirely by declining. Conversion is
 * refused outright if the new level is CHEAPER (never lets credits shrink in
 * value) or if either level's price can't be determined. A level can have
 * several active packages at different price_per_class — price_basis
 * ('low'/'high', default 'low') picks whether the lowest or highest active
 * tier is used, applied to BOTH levels for a consistent comparison. Gated by
 * can_convert_credits_on_promotion() — admins via module_packages 'edit', and
 * a teacher who may promote this student's level (the balance only moves 1:1
 * and any gap is priced by the server, so no value can be conjured).
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function level_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    level_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    level_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_student_levels_schema($pdo);
ensure_packages_schema($pdo);
ensure_credits_schema($pdo);
ensure_package_billing_columns($pdo); // student_class_payments.item_label / fee_catalog_id, for the invoice

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$studentId      = (int)($_POST['student_id'] ?? 0);
$levelId        = (int)($_POST['level_id'] ?? 0);
$note           = trim($_POST['note'] ?? '');
$convert        = filter_var($_POST['convert'] ?? '', FILTER_VALIDATE_BOOLEAN);

if ($studentId <= 0 || $levelId <= 0) {
    level_fail(422, 'Invalid request.');
}

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE id = :id LIMIT 1");
$studentStmt->execute(['id' => $studentId]);
if (!$studentStmt->fetchColumn()) {
    level_fail(404, 'Student not found.');
}

// Resolve the branch this request is happening in the context of — used only
// for the teacher permission check and (when known) the credit balance
// reported back for the register's live badge. Not stored anywhere.
$branchId = 0;
if ($classSessionId > 0) {
    $sStmt = $pdo->prepare("
        SELECT c.branch_id
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid
        LIMIT 1
    ");
    $sStmt->execute(['sid' => $classSessionId]);
    $session = $sStmt->fetch();
    if (!$session) {
        level_fail(404, 'Class session not found.');
    }
    $branchId = (int)$session['branch_id'];
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self) {
        level_fail(403, 'Teacher profile not found.');
    }
    $teacherId = (int)$self['id'];

    if ($classSessionId > 0) {
        if (!teacher_can_teach_branch($pdo, $teacherId, $branchId)) {
            level_fail(403, 'You are not assigned to this class\'s branch.');
        }
    } else {
        // No specific session in context (profile page) — allow if this
        // teacher shares ANY branch with the student, same check used to let
        // a teacher view that student's profile in the first place.
        $overlapStmt = $pdo->prepare("
            SELECT 1 FROM student_branches sb
            INNER JOIN teacher_branches tb ON sb.branch_id = tb.branch_id
            WHERE sb.student_id = :sid AND tb.teacher_id = :tid
            LIMIT 1
        ");
        $overlapStmt->execute(['sid' => $studentId, 'tid' => $teacherId]);
        if (!$overlapStmt->fetchColumn()) {
            level_fail(403, 'You are not assigned to a branch this student attends.');
        }
    }
}

// Branch admin: a level is global to the student, so the gate is the student
// themself — they must be based at this admin's branch. Covers both entry
// points (the register, which also has a session, and the profile page, which
// does not). JSON endpoint — report through level_fail(), not the HTML page.
if ($classSessionId > 0 && !can_access_branch($branchId)) {
    level_fail(403, 'That class belongs to another branch.');
}
if (!student_in_branch_scope($pdo, $studentId)) {
    level_fail(403, 'That student is not based at your branch.');
}

$levelStmt = $pdo->prepare("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.id = :id AND l.status = 'ACTIVE'
    LIMIT 1
");
$levelStmt->execute(['id' => $levelId]);
$level = $levelStmt->fetch();
if (!$level) {
    level_fail(404, 'That level was not found.');
}

// Captured BEFORE assign_student_level() ends the old ACTIVE row below.
$oldLevel = student_current_level($pdo, $studentId);

// Everything below is recomputed from the DB, never trusted from the client —
// the client's job is only to decide whether to ask for convert=1 at all;
// the server independently derives the balance, prices and owed amount, so a
// blind/tampered convert=1 always produces the correct real charge (if any),
// never a smaller one.
$oldBalance = 0;
$owed       = 0.0;
if ($convert) {
    if (!can_convert_credits_on_promotion()) {
        level_fail(403, 'You do not have permission to convert credits.');
    }
    if ($oldLevel === null) {
        level_fail(422, 'No current level to convert credits from.');
    }
    if ((int)$oldLevel['level_id'] === $levelId) {
        level_fail(422, 'Already at that level.');
    }

    $oldBalance = credit_balance($pdo, $studentId, (int)$oldLevel['level_id']);
    if ($oldBalance <= 0) {
        level_fail(422, 'No positive credit balance to convert.');
    }

    // Which of a level's own active package price tiers to use — a level can
    // have several at different price_per_class. Applied to both sides so the
    // comparison stays consistent (never mixing the old level's high tier
    // against the new level's low tier or vice versa).
    $priceTier = (($_POST['price_basis'] ?? 'low') === 'high') ? 'MAX' : 'MIN';
    $priceOld = level_price_per_class($pdo, (int)$oldLevel['level_id'], $priceTier);
    $priceNew = level_price_per_class($pdo, $levelId, $priceTier);
    if ($priceOld === null || $priceNew === null) {
        level_fail(422, 'Price not available for the old or new level — conversion is not possible.');
    }
    if ($priceNew < $priceOld) {
        level_fail(422, 'The new level is cheaper — credits cannot be converted to a lower-priced level.');
    }

    $owed = round($oldBalance * ($priceNew - $priceOld), 2);
}

$pdo->beginTransaction();
try {
    assign_student_level($pdo, $studentId, $levelId, $_SESSION['user_id'] ?? null, $note);

    if ($convert) {
        // 1:1 carry-over — the credit COUNT never changes, only which level it sits at.
        credit_record($pdo, $studentId, (int)$oldLevel['level_id'], -$oldBalance, 'CONVERSION', [
            'note' => 'Converted to ' . $level['programme_name'] . ' · ' . $level['level_name'] . ' on promotion',
        ]);
        credit_record($pdo, $studentId, $levelId, $oldBalance, 'CONVERSION', [
            'note' => 'Converted from ' . $oldLevel['programme_name'] . ' · ' . $oldLevel['level_name'] . ' on promotion',
        ]);

        if ($owed > 0) {
            $today = date('Y-m-d');
            $pdo->prepare("
                INSERT INTO student_class_payments
                    (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id,
                     billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date)
                VALUES
                    (:s, NULL, NULL, NULL, :l, :label, NULL, :start, :end, 'ONE_TIME', :amt, 0.00, 'UNPAID', NULL)
            ")->execute([
                's'     => $studentId,
                'l'     => $levelId,
                'label' => 'Credit conversion: ' . $oldLevel['level_name'] . ' → ' . $level['level_name']
                    . ' (' . $oldBalance . ' credit' . ($oldBalance === 1 ? '' : 's') . ', '
                    . ($priceTier === 'MAX' ? 'highest' : 'lowest') . ' active price)',
                'start' => $today,
                'end'   => $today,
                'amt'   => $owed,
            ]);
        }
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    level_fail(500, 'Could not save the level change.');
}

$oldLevelText = $oldLevel ? $oldLevel['programme_name'] . ' · ' . $oldLevel['level_name'] : 'No level';
$newLevelText = $level['programme_name'] . ' · ' . $level['level_name'];
$changes = [['Level', $oldLevelText, $newLevelText]];
if ($convert) {
    $changes[] = ['Credits moved to the new level', '—', $oldBalance . ' credit' . ($oldBalance === 1 ? '' : 's')];
    if ($owed > 0) {
        $changes[] = ['Price-gap invoice', '—', audit_money($owed)];
    }
}
if ($note !== '') {
    $changes[] = ['Note', '—', $note];
}
audit_log(
    'PROMOTE_STUDENT_LEVEL',
    'ATTENDANCE',
    ($oldLevel ? 'Moved the student from ' . $oldLevelText . ' to ' : "Set the student's level to ") . $newLevelText
    . ($convert ? ', carrying over ' . $oldBalance . ' credit' . ($oldBalance === 1 ? '' : 's') . ($owed > 0 ? ' and invoicing ' . audit_money($owed) . ' for the price gap' : '') : ''),
    ['entity' => ['student', $studentId], 'changes' => $changes]
);

// Picked up by the next page load (profile.php reloads on success) — the
// register updates its badges in place instead and shows its own toast.
if ($owed > 0) {
    flash_set('success', 'Level updated — an invoice for RM' . number_format($owed, 2) . ' was created for the credit conversion.');
}

echo json_encode([
    'ok'             => true,
    'level_id'       => (int)$level['id'],
    'level_name'     => $level['level_name'],
    'programme_name' => $level['programme_name'],
    'credit_balance' => credit_balance($pdo, $studentId, $levelId),
    'owed'           => $owed,
]);
