<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('edit', 'module_students');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/students/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/students/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT status FROM students WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$student = $stmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

$newStatus = $student['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$updateStmt = $pdo->prepare("
    UPDATE students
    SET status = :status
    WHERE id = :id
");

$updateStmt->execute([
    'status' => $newStatus,
    'id' => $id
]);

audit_log('TOGGLE_STUDENT_STATUS', 'STUDENTS', 'Student ID ' . $id . ' status changed to ' . $newStatus);

redirect('modules/admin/students/index.php');
