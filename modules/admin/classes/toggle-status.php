<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_classes');
require_permission('edit', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/classes/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT c.status, c.branch_id, c.class_name, c.class_code, b.branch_name FROM classes c LEFT JOIN branches b ON b.id = c.branch_id WHERE c.id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$class = $stmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

require_branch_access($class['branch_id']);

$newStatus = $class['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$updateStmt = $pdo->prepare("
    UPDATE classes
    SET status = :status
    WHERE id = :id
");

$updateStmt->execute([
    'status' => $newStatus,
    'id' => $id
]);

audit_log('TOGGLE_CLASS_STATUS', 'CLASSES',
    ($newStatus === 'ACTIVE' ? 'Re-activated' : 'Deactivated') . ' class ' . $class['class_name'] . ' (' . $class['class_code'] . ')'
    . (!empty($class['branch_name']) ? ' at ' . $class['branch_name'] : ''),
    ['entity' => ['class', $id, $class['class_name'] . ' (' . $class['class_code'] . ')'], 'branch' => (int)$class['branch_id'],
     'changes' => [['Status', audit_words($class['status']), audit_words($newStatus)]]]);
flash_set('success', $newStatus === 'ACTIVE' ? 'Class is active again.' : 'Class deactivated. Students keep their history.');

// Back to the Classes page the action came from (keeps the selected class and
// filters). Only a plain index.php query string is accepted — never a URL.
$returnTo = (string)($_POST['return_to'] ?? '');
if (preg_match('/^index\.php(\?[A-Za-z0-9_=&%.+\-]*)?$/', $returnTo)) {
    redirect('modules/admin/classes/' . $returnTo);
}
redirect('modules/admin/classes/index.php');
