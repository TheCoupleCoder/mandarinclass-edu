<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('edit', 'module_packages');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/packages/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    redirect('modules/admin/packages/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT status FROM packages WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$package = $stmt->fetch();

if (!$package) {
    redirect('modules/admin/packages/index.php');
}

$newStatus = $package['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$pdo->prepare("UPDATE packages SET status = :status WHERE id = :id")
    ->execute(['status' => $newStatus, 'id' => $id]);

audit_log('TOGGLE_PACKAGE_STATUS', 'PACKAGES', ($newStatus === 'ACTIVE' ? 'Turned on' : 'Turned off') . ' a package', [
    'entity' => ['package', $id],
    'changes' => [['Status', audit_words($package['status']), audit_words($newStatus)]],
]);

flash_set('success', 'Package status updated.');
redirect('modules/admin/packages/index.php');
