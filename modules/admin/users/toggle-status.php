<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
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

$stmt = $pdo->prepare("SELECT status FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}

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

audit_log('TOGGLE_USER_STATUS', 'USERS', 'User ID ' . $id . ' status changed to ' . $newStatus);

redirect('modules/admin/users/index.php');
