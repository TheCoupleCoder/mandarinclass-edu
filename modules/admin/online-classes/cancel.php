<?php
require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_online_classes');
require_permission('edit', 'module_online_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/online-classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$action  = $_POST['action'] ?? '';
$classId = (int)($_POST['class_id'] ?? 0);

$classStmt = $pdo->prepare("SELECT c.id, c.status, c.branch_id, c.class_name, c.class_code, b.branch_name FROM classes c LEFT JOIN branches b ON b.id = c.branch_id WHERE c.id = :id AND c.is_online = 1 LIMIT 1");
$classStmt->execute(['id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/online-classes/index.php');
}

// Branch admin: only online classes run by their own branch.
require_branch_access($class['branch_id']);

$newStatus = null;
if ($action === 'deactivate' && $class['status'] === 'ACTIVE') {
    $newStatus = 'INACTIVE';
} elseif ($action === 'activate' && $class['status'] === 'INACTIVE') {
    $newStatus = 'ACTIVE';
}

if ($newStatus !== null) {
    try {
        $pdo->prepare("UPDATE classes SET status = :status WHERE id = :id")
            ->execute(['status' => $newStatus, 'id' => $classId]);

        audit_log('ADMIN_TOGGLE_ONLINE_CLASS', 'ONLINE_CLASSES',
            ($newStatus === 'ACTIVE' ? 'Re-activated' : 'Deactivated') . ' online class ' . $class['class_name'] . ' (' . $class['class_code'] . ')'
            . (!empty($class['branch_name']) ? ' run by ' . $class['branch_name'] : ''),
            ['entity' => ['class', $classId, $class['class_name'] . ' (' . $class['class_code'] . ')'], 'branch' => (int)$class['branch_id'],
             'changes' => [['Status', audit_words($class['status']), audit_words($newStatus)]]]);
    } catch (PDOException $e) {
        // leave as-is on failure
    }
}

redirect('modules/admin/online-classes/index.php');
