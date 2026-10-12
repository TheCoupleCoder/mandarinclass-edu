<?php
/**
 * Teachers edit only ONLINE classes now (portal redesign) — in-person classes
 * are set up by the office and are view-only in My classes. This keeps old
 * edit.php?id= links working: online classes open the online class form,
 * anything else goes back to My classes with an explanation.
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_login();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_online_class_columns($pdo);

$classId = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT COALESCE(is_online, 0) FROM classes WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $classId]);
$isOnline = (int)$stmt->fetchColumn() === 1;

if ($isOnline) {
    redirect('modules/teacher/classes/online-form.php?id=' . $classId);
}
redirect('modules/teacher/classes/index.php?type=inperson&rd_msg=' . rawurlencode('In-person classes are set up by the office — ask an admin to change them.'));
