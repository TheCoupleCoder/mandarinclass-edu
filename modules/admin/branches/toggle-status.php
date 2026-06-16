<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('edit', 'module_branches');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/branches/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/branches/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT status FROM branches WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$branch = $stmt->fetch();

if (!$branch) {
    redirect('modules/admin/branches/index.php');
}

$newStatus = $branch['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$updateStmt = $pdo->prepare("
    UPDATE branches
    SET status = :status
    WHERE id = :id
");

$updateStmt->execute([
    'status' => $newStatus,
    'id' => $id
]);

audit_log('TOGGLE_BRANCH_STATUS', 'BRANCHES', 'Branch ID ' . $id . ' status changed to ' . $newStatus);

redirect('modules/admin/branches/index.php');
