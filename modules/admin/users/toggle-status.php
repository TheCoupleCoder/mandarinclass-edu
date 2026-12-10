<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('edit', 'module_users');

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
    redirect('modules/admin/users/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT id, status, full_name, " . access_home_role_sql('users.id') . " AS role FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}

// Branch admin: only the teachers and students of their own branch.
require_user_branch_access($pdo, $user);

$newStatus = $user['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$updateStmt = $pdo->prepare("
    UPDATE users
    SET status = :status
    WHERE id = :id
");

$updateStmt->execute([
    'status' => $newStatus,
    'id' => $id
]);

audit_log('TOGGLE_USER_STATUS', 'USERS', ($newStatus === 'ACTIVE' ? 'Turned on' : 'Turned off') . ' the account of ' . $user['full_name'], [
    'entity' => ['user', $id, $user['full_name']],
    'changes' => [['Account', audit_words($user['status']), audit_words($newStatus)]],
]);

redirect('modules/admin/users/index.php');
