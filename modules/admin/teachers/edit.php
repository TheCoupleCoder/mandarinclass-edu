<?php
// Teacher editing was consolidated into the user editor. This page now just
// resolves the teacher → its user account and redirects there.
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

$pdo = (new Database())->connect();

$id  = (int)($_GET['id'] ?? 0);
$uid = 0;
if ($id > 0) {
    $q = $pdo->prepare("SELECT user_id FROM teachers WHERE id = :id LIMIT 1");
    $q->execute(['id' => $id]);
    $uid = (int)$q->fetchColumn();
}

redirect($uid > 0
    ? 'modules/admin/users/edit.php?id=' . $uid
    : 'modules/admin/teachers/index.php');
