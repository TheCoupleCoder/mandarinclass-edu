<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('edit', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/teacher/classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/teacher/classes/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    redirect('modules/teacher/classes/index.php');
}
$teacherId = $teacher['id'];

// A teacher may only close their own online class (in-person classes are the office's).
$stmt = $pdo->prepare("
    SELECT id, class_code, class_name, status, end_date, branch_id
    FROM classes
    WHERE id = :id AND teacher_id = :teacher_id AND is_online = 1
    LIMIT 1
");
$stmt->execute(['id' => $id, 'teacher_id' => $teacherId]);
$class = $stmt->fetch();

if (!$class) {
    redirect('modules/teacher/classes/index.php');
}

$today = date('Y-m-d');

// Closing archives the class: stamp today as the end date if one isn't already
// set, and deactivate it. History is preserved.
$endDate = (!empty($class['end_date']) && $class['end_date'] !== '0000-00-00')
    ? $class['end_date']
    : $today;

$pdo->prepare("
    UPDATE classes
    SET status = 'INACTIVE', end_date = :end_date
    WHERE id = :id AND teacher_id = :teacher_id AND is_online = 1
")->execute(['end_date' => $endDate, 'id' => $id, 'teacher_id' => $teacherId]);

audit_log('CLOSE_CLASS', 'TEACHER_CLASSES',
    'Closed the online class ' . $class['class_name'] . ' (' . $class['class_code'] . ')',
    [
        'entity'  => ['class', $id],
        'branch'  => (int)$class['branch_id'],
        'changes' => audit_changes($class, ['status' => 'INACTIVE', 'end_date' => $endDate], [
            'status'   => ['Status', 'audit_words'],
            'end_date' => ['Ends', static fn($v) => date('j M Y', strtotime((string)$v))],
        ]),
    ]);

flash_set('success', 'Class closed and archived.');
redirect('modules/teacher/classes/index.php');
