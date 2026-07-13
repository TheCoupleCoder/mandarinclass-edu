<?php
require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_permission('create', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/student/classes/book.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = trim($_POST['date'] ?? '');

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false) {
    flash_set('error', 'Please choose a valid date.');
    redirect('modules/student/classes/book.php');
}

$error = book_class_session_date($pdo, $studentId, $classSessionId, $date, $_SESSION['user_id'] ?? null);

if ($error !== '') {
    flash_set('error', $error);
    redirect('modules/student/classes/book.php');
}

audit_log('BOOK_CLASS_SESSION', 'CLASSES',
    'Student ID ' . $studentId . ' booked class session ' . $classSessionId . ' on ' . $date);

flash_set('success', 'Seat booked for ' . $date . '.');
redirect('modules/student/classes/index.php');
