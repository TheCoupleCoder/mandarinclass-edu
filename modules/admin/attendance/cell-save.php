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

// Load the session + its class (scoped to the teacher's own classes for teachers).
$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacher = $tStmt->fetch();
    if (!$teacher) {
        cell_fail(403, 'Teacher profile not found.');
    }
    $sStmt = $pdo->prepare("
        SELECT cs.id, c.id AS class_id, c.status, c.level_id, c.branch_id, c.start_date, c.end_date
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid AND c.teacher_id = :tid
        LIMIT 1
    ");
    $sStmt->execute(['sid' => $classSessionId, 'tid' => $teacher['id']]);
} else {
    $sStmt = $pdo->prepare("
        SELECT cs.id, c.id AS class_id, c.status, c.level_id, c.branch_id, c.start_date, c.end_date
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid
        LIMIT 1
    ");
    $sStmt->execute(['sid' => $classSessionId]);
}

$session = $sStmt->fetch();
if (!$session) {
    cell_fail(404, 'Class session not found.');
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

// The student must be active and rostered in this class.
$vStmt = $pdo->prepare("
    SELECT 1
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    WHERE sc.class_id = :cid AND sc.student_id = :sid AND s.status = 'ACTIVE'
    LIMIT 1
");
$vStmt->execute(['cid' => $session['class_id'], 'sid' => $studentId]);
if (!$vStmt->fetchColumn()) {
    cell_fail(409, 'That student is not an active member of this class.');
}

try {
    $pdo->beginTransaction();
    save_attendance_cell($pdo, [
        'class_id'         => (int)$session['class_id'],
        'class_session_id' => $classSessionId,
        'level_id'         => (int)($session['level_id'] ?? 0),
        'branch_id'        => (int)($session['branch_id'] ?? 0),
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

// Report back the student's fresh balance for this class's level so the register
// can update the credit badge live, without a page reload.
$creditBalance = null;
if (!empty($session['level_id']) && !empty($session['branch_id'])) {
    $creditBalance = credit_balance($pdo, $studentId, (int)$session['branch_id'], (int)$session['level_id']);
}

echo json_encode(['ok' => true, 'status' => $status, 'credit_balance' => $creditBalance]);
