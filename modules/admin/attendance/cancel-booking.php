<?php
/**
 * AJAX endpoint: remove a student from one session occurrence (cancel their
 * BOOKED row for this exact class_session_id + date only — not any other
 * date). Symmetric counterpart to book-student.php's walk-in add.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function cancel_booking_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    cancel_booking_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cancel_booking_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$studentId      = (int)($_POST['student_id'] ?? 0);

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false || $studentId <= 0) {
    cancel_booking_fail(422, 'Invalid request.');
}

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
    cancel_booking_fail(404, 'Class session not found.');
}

// Branch admin: this occurrence belongs to a class at another branch.
// (JSON endpoint — report through cancel_booking_fail(), not the HTML error page.)
if (!can_access_branch($session['branch_id'])) {
    cancel_booking_fail(403, 'That class belongs to another branch.');
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self || !teacher_can_teach_branch($pdo, (int)$self['id'], (int)$session['branch_id'])) {
        cancel_booking_fail(403, 'You are not assigned to this class\'s branch.');
    }
}

$removed = cancel_class_session_booking($pdo, $classSessionId, $date, $studentId);
if (!$removed) {
    cancel_booking_fail(409, 'That student was not booked for this date.');
}

audit_log(
    'CANCEL_STUDENT_BOOKING',
    'ATTENDANCE',
    'Removed student ' . $studentId . ' from class session ' . $classSessionId . ' on ' . $date
);

echo json_encode(['ok' => true]);
