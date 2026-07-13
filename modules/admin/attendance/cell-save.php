<?php
/**
 * AJAX endpoint: save (or clear) a single attendance cell from the register matrix.
 * Returns JSON. Mirrors the guards in take.php and delegates the write + credit
 * reconciliation to save_attendance_cell().
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function cell_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    cell_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cell_fail(405, 'Method not allowed.');
}

enforce_csrf_protection(); // dies with 403 on a bad token

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_credits_schema($pdo);
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_bookings_table($pdo);
ensure_attendance_flex_columns($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$studentId      = (int)($_POST['student_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$status         = strtoupper(trim($_POST['status'] ?? ''));

$allowed = ['UNMARKED', 'PRESENT', 'ABSENT', 'LATE', 'MC', 'HOLIDAY'];

if (
    $classSessionId <= 0 || $studentId <= 0 || $date === ''
    || strtotime($date) === false || !in_array($status, $allowed, true)
) {
    cell_fail(422, 'Invalid request.');
}

// Load the session + its class. Classes no longer have one fixed teacher — any
// teacher assigned to the class's branch (teacher_branches) may take attendance
// for it, so the permission check is branch-based rather than classes.teacher_id.
$isTeacher = current_user_role() === ROLE_TEACHER;
$teacher   = null;

if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacher = $tStmt->fetch();
    if (!$teacher) {
        cell_fail(403, 'Teacher profile not found.');
    }
}

$sStmt = $pdo->prepare("
    SELECT cs.id, c.id AS class_id, c.status, c.branch_id, c.start_date, c.end_date
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :sid
    LIMIT 1
");
$sStmt->execute(['sid' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    cell_fail(404, 'Class session not found.');
}

if ($isTeacher && !teacher_can_teach_branch($pdo, (int)$teacher['id'], (int)$session['branch_id'])) {
    cell_fail(403, 'You are not assigned to this class\'s branch.');
}

if (($session['status'] ?? '') !== 'ACTIVE') {
    cell_fail(409, 'This class is inactive, so attendance was not saved.');
}

// Is this a replacement / makeup occurrence? Makeups skip the period & "not held"
// checks (the same way take.php treats makeup mode).
$replStmt = $pdo->prepare("
    SELECT id FROM class_session_replacements
    WHERE original_class_session_id = :sid AND replacement_date = :d
    LIMIT 1
");
$replStmt->execute(['sid' => $classSessionId, 'd' => $date]);
$isMakeup = (bool)$replStmt->fetchColumn();

if (!$isMakeup) {
    // Note: the class-period window is intentionally NOT enforced here — attendance
    // may be taken for dates before/after the class's nominal start/end. A "not held"
    // (cancelled / holiday) date still blocks marking.
    $cStmt = $pdo->prepare("
        SELECT id FROM class_session_cancellations
        WHERE class_session_id = :sid AND session_date = :d
        LIMIT 1
    ");
    $cStmt->execute(['sid' => $classSessionId, 'd' => $date]);
    if ($cStmt->fetchColumn()) {
        cell_fail(409, 'This session is marked as not held, so attendance was not saved.');
    }
}

// The student must be active and have a seat for this exact occurrence — either
// an explicit BOOKED row (walk-in) or class enrollment not overridden off for
// this date (enrolled students are implicit unless removed for this date only;
// see get_class_session_register() / cancel_class_session_booking()).
$stStmt = $pdo->prepare("SELECT status FROM students WHERE id = :id LIMIT 1");
$stStmt->execute(['id' => $studentId]);
if ($stStmt->fetchColumn() !== 'ACTIVE') {
    cell_fail(409, 'That student has not booked a seat for this date.');
}

$bookingStmt = $pdo->prepare("
    SELECT status FROM class_session_bookings
    WHERE class_session_id = :sid AND session_date = :d AND student_id = :stu
    LIMIT 1
");
$bookingStmt->execute(['sid' => $classSessionId, 'd' => $date, 'stu' => $studentId]);
$bookingStatus = $bookingStmt->fetchColumn();

$enrolledStmt = $pdo->prepare("SELECT 1 FROM student_classes WHERE student_id = :s AND class_id = :c LIMIT 1");
$enrolledStmt->execute(['s' => $studentId, 'c' => (int)$session['class_id']]);
$isEnrolled = (bool)$enrolledStmt->fetchColumn();

$hasSeat = ($bookingStatus === 'BOOKED') || ($isEnrolled && $bookingStatus !== 'CANCELLED');
if (!$hasSeat) {
    cell_fail(409, 'That student has not booked a seat for this date.');
}

// Who taught this occurrence? A teacher marking their own class self-assigns on
// first save; an admin must use the "Teacher for this date" picker on the
// register (set-teacher.php) — leaving it unset is not an error, just untracked.
$occTeacher = get_session_teacher($pdo, $classSessionId, $date);
if (!$occTeacher && $isTeacher) {
    set_session_teacher($pdo, $classSessionId, $date, (int)$teacher['id']);
    $occTeacher = ['teacher_id' => (int)$teacher['id']];
}

// Level belongs to the STUDENT, not the class — resolve which (branch, level)
// credit bucket this student's attendance should spend from. The common case is
// exactly one active subscription at this branch; zero means no deduction (same
// silent no-op as the old "class has no level" case); more than one requires an
// explicit level_id in the request (a mid-transition edge case) — otherwise the
// mark is still saved, just without a credit deduction.
$branchId        = (int)($session['branch_id'] ?? 0);
$levelCandidates = $branchId > 0 ? student_level_candidates($pdo, $studentId, $branchId) : [];
$levelId         = 0;
if (count($levelCandidates) === 1) {
    $levelId = (int)$levelCandidates[0]['level_id'];
} elseif (count($levelCandidates) > 1) {
    $requestedLevel = (int)($_POST['level_id'] ?? 0);
    foreach ($levelCandidates as $lc) {
        if ((int)$lc['level_id'] === $requestedLevel) {
            $levelId = $requestedLevel;
            break;
        }
    }
}

try {
    $pdo->beginTransaction();
    save_attendance_cell($pdo, [
        'class_id'         => (int)$session['class_id'],
        'class_session_id' => $classSessionId,
        'level_id'         => $levelId,
        'branch_id'        => $branchId,
        'teacher_id'       => $occTeacher['teacher_id'] ?? null,
    ], $studentId, $date, $status);
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cell_fail(500, 'Failed to save attendance.');
}

audit_log(
    'SAVE_ATTENDANCE_CELL',
    'ATTENDANCE',
    'Set student ' . $studentId . ' to ' . $status . ' for class session ' . $classSessionId . ' on ' . $date
);

// Report back the student's fresh balance for the resolved level so the register
// can update the credit badge live, without a page reload.
$creditBalance = null;
if ($levelId > 0 && $branchId > 0) {
    $creditBalance = credit_balance($pdo, $studentId, $branchId, $levelId);
}

echo json_encode([
    'ok'               => true,
    'status'           => $status,
    'credit_balance'   => $creditBalance,
    'level_ambiguous'  => count($levelCandidates) > 1 && $levelId === 0,
    'level_candidates' => count($levelCandidates) > 1 ? $levelCandidates : [],
]);
