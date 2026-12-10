<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}

require_feature('module_branches');
require_permission('delete', 'module_branches');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/branches/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/branches/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$branchStmt = $pdo->prepare("SELECT id, branch_name, branch_code FROM branches WHERE id = :id LIMIT 1");
$branchStmt->execute(['id' => $id]);
$branch = $branchStmt->fetch();

if (!$branch) {
    redirect('modules/admin/branches/index.php');
}

$hasClasses = $pdo->prepare("SELECT id FROM classes WHERE branch_id = :id LIMIT 1");
$hasClasses->execute(['id' => $id]);

if ($hasClasses->fetch()) {
    flash_set('error', 'Cannot delete "' . $branch['branch_name'] . '" — classes are assigned to this branch. Reassign or delete the classes first.');
    redirect('modules/admin/branches/index.php');
}

$hasStudents = $pdo->prepare("SELECT student_id FROM student_branches WHERE branch_id = :id LIMIT 1");
$hasStudents->execute(['id' => $id]);

if ($hasStudents->fetch()) {
    flash_set('error', 'Cannot delete "' . $branch['branch_name'] . '" — students are assigned to this branch.');
    redirect('modules/admin/branches/index.php');
}

try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM teacher_branches WHERE branch_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM branches WHERE id = :id")->execute(['id' => $id]);
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete branch. Please try again.');
    redirect('modules/admin/branches/index.php');
}

audit_log('DELETE_BRANCH', 'BRANCHES',
    'Deleted branch ' . $branch['branch_name'] . ' (' . $branch['branch_code'] . ') and removed its teachers from it',
    ['entity' => ['branch', $id, $branch['branch_name']], 'branch' => $id]);

flash_set('success', 'Branch deleted successfully.');
redirect('modules/admin/branches/index.php');
