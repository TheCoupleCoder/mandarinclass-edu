<?php
/**
 * AJAX endpoint: book a student a seat for one session occurrence (walk-in
 * add from the attendance register), by student code. Delegates validation
 * (capacity, cancellation, per-date conflict) to book_class_session_date().
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function book_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    book_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    book_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$studentCode    = trim($_POST['student_code'] ?? '');

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false || $studentCode === '') {
    book_fail(422, 'Invalid request.');
}

$sStmt = $pdo->prepare("
    SELECT c.branch_id, c.id AS class_id, c.class_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :sid
    LIMIT 1
");
$sStmt->execute(['sid' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    book_fail(404, 'Class session not found.');
}

// Branch admin: this occurrence belongs to a class at another branch.
// (JSON endpoint — report through book_fail(), not the HTML error page.)
if (!can_access_branch($session['branch_id'])) {
    book_fail(403, 'That class belongs to another branch.');
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self || !teacher_can_teach_branch($pdo, (int)$self['id'], (int)$session['branch_id'])) {
        book_fail(403, 'You are not assigned to this class\'s branch.');
    }
}

$studentStmt = $pdo->prepare("
    SELECT s.id, s.status, u.full_name
    FROM students s INNER JOIN users u ON s.user_id = u.id
    WHERE s.student_code = :code LIMIT 1
");
$studentStmt->execute(['code' => $studentCode]);
$student = $studentStmt->fetch();
if (!$student) {
    book_fail(404, 'No student found with that code.');
}
if ($student['status'] !== 'ACTIVE') {
    book_fail(409, 'That student is not active.');
}

$error = book_class_session_date($pdo, (int)$student['id'], $classSessionId, $date, $_SESSION['user_id'] ?? null);
if ($error !== '') {
    book_fail(409, $error);
}

audit_log(
    'BOOK_STUDENT_WALKIN',
    'ATTENDANCE',
    'Added walk-in ' . $student['full_name'] . ' (' . $studentCode . ') to ' . $session['class_name'] . ', ' . date('D j M Y', strtotime($date)),
    [
        'entity'  => ['class', (int)$session['class_id']],
        'branch'  => (int)$session['branch_id'],
        'changes' => [[$student['full_name'] . ' (' . $studentCode . '), ' . date('j M', strtotime($date)), 'Not booked', 'Booked (walk-in)']],
    ]
);

echo json_encode(['ok' => true, 'student_name' => $student['full_name']]);
