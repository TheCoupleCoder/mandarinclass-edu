<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_packages');
require_permission('delete', 'module_packages');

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

$stmt = $pdo->prepare("SELECT id, label FROM packages WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$package = $stmt->fetch();

if (!$package) {
    redirect('modules/admin/packages/index.php');
}

// Phase 2 note: once credit purchases reference a package, guard the delete here
// (block when student credit grants exist) — mirroring the classes delete guards.

$pdo->prepare("DELETE FROM packages WHERE id = :id")->execute(['id' => $id]);

audit_log('DELETE_PACKAGE', 'PACKAGES', 'Deleted package ID ' . $id . ' (' . $package['label'] . ')');

flash_set('success', 'Package deleted successfully.');
redirect('modules/admin/packages/index.php');
