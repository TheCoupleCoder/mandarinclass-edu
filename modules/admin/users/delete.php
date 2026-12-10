<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}

require_feature('module_users');
require_permission('delete', 'module_users');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/users/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/users/index.php');
}

if ((int)($_SESSION['user_id'] ?? 0) === $id) {
    flash_set('error', 'You cannot delete your own account.');
    redirect('modules/admin/users/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$userStmt = $pdo->prepare("SELECT id, full_name, " . access_home_role_sql('users.id') . " AS role FROM users WHERE id = :id LIMIT 1");
$userStmt->execute(['id' => $id]);
$user = $userStmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}

// Branch admin: only the teachers and students of their own branch.
require_user_branch_access($pdo, $user);

$hasTeacher = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
$hasTeacher->execute(['uid' => $id]);

if ($hasTeacher->fetch()) {
    flash_set('error', 'Cannot delete "' . $user['full_name'] . '" — they have a linked Teacher profile. Remove the teacher record first.');
    redirect('modules/admin/users/index.php');
}

$hasStudent = $pdo->prepare("SELECT id FROM students WHERE user_id = :uid LIMIT 1");
$hasStudent->execute(['uid' => $id]);

if ($hasStudent->fetch()) {
    flash_set('error', 'Cannot delete "' . $user['full_name'] . '" — they have a linked Student profile. Remove the student record first.');
    redirect('modules/admin/users/index.php');
}

// Clean up profile picture (file + row) if present
$avatarFile = get_user_avatar($pdo, $id);
if ($avatarFile) {
    $avatarPath = avatar_fs_dir() . '/' . basename($avatarFile);
    if (is_file($avatarPath)) {
        @unlink($avatarPath);
    }
    try {
        $pdo->prepare("DELETE FROM user_avatars WHERE user_id = :id")->execute(['id' => $id]);
    } catch (Exception $e) {
        // table may not exist yet — ignore
    }
}

// Their roles (main + extra) go with the account.
$pdo->prepare("DELETE urb FROM user_role_branches urb JOIN user_roles ur ON ur.id = urb.user_role_id WHERE ur.user_id = :id")->execute(['id' => $id]);
$pdo->prepare("DELETE FROM user_roles WHERE user_id = :id")->execute(['id' => $id]);

$pdo->prepare("DELETE FROM users WHERE id = :id")->execute(['id' => $id]);

audit_log('DELETE_USER', 'USERS', 'Deleted the account of ' . $user['full_name'], [
    'entity' => ['user', $id, $user['full_name']],
    'changes' => [['Account', $user['full_name'] . (isset($user['username']) ? ' (' . $user['username'] . ')' : ''), 'Deleted']],
]);

flash_set('success', 'User deleted successfully.');
redirect('modules/admin/users/index.php');
