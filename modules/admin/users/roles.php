<?php
/**
 * Add or take away a person's EXTRA role (permission redesign, phase 4).
 * Posted from the Roles card on users/edit.php. All rules live in
 * includes/access.php: access_add_user_role() / access_remove_user_role()
 * (switch on, Edit on User accounts, not yourself, not the owner, one role per
 * portal, no escalation, only branches you look after).
 */
require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('edit', 'module_users');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/users/index.php');
}
enforce_csrf_protection();

$pdo = (new Database())->connect();
access_bootstrap($pdo);

$userId = (int)($_POST['user_id'] ?? 0);
$stmt = $pdo->prepare("SELECT users.*, " . access_home_role_sql('users.id') . " AS home_role FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $userId]);
$target = $stmt->fetch();
if (!$target) {
    redirect('modules/admin/users/index.php');
}
// Branch admin: only people at their own branch, as on the edit page.
require_user_branch_access($pdo, $target);

$action = $_POST['action'] ?? '';
if ($action === 'add') {
    // An office role can cover one or several branches (tick boxes).
    $branchIds = array_map('intval', (array)($_POST['branch_ids'] ?? []));
    $errors = access_add_user_role($pdo, $target, (int)($_POST['role_id'] ?? 0), $branchIds);
    $ok = 'Role added. It applies the next time they open a page.';
} elseif ($action === 'remove') {
    $errors = access_remove_user_role($pdo, $target, (int)($_POST['user_role_id'] ?? 0));
    $ok = 'Role taken away.';
} else {
    $errors = ['Nothing to do.'];
}

if ($errors) {
    foreach ($errors as $err) {
        flash_set('error', $err);
    }
} else {
    flash_set('success', $ok);
}
redirect('modules/admin/users/edit.php?id=' . $userId . '#roles');
