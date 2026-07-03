<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_teachers');
require_permission('delete', 'module_teachers');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/teachers/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/teachers/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("
    SELECT t.id, t.employee_code, u.full_name
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.id = :id
    LIMIT 1
");
$teacherStmt->execute(['id' => $id]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

$hasClasses = $pdo->prepare("SELECT id FROM classes WHERE teacher_id = :id LIMIT 1");
$hasClasses->execute(['id' => $id]);

if ($hasClasses->fetch()) {
    flash_set('error', 'Cannot delete "' . $teacher['full_name'] . '" — they are assigned to one or more classes. Unassign them from all classes first.');
    redirect('modules/admin/teachers/index.php');
}

try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM teacher_branches WHERE teacher_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM teachers WHERE id = :id")->execute(['id' => $id]);
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete teacher profile. Please try again.');
    redirect('modules/admin/teachers/index.php');
}

audit_log('DELETE_TEACHER', 'TEACHERS', 'Deleted teacher profile ID ' . $id . ' (' . $teacher['employee_code'] . ' ' . $teacher['full_name'] . ')');

flash_set('success', 'Teacher profile deleted successfully.');
redirect('modules/admin/teachers/index.php');
