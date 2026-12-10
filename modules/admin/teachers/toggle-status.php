<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('edit', 'module_teachers');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/teachers/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/teachers/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT t.status, t.employee_code, u.full_name, (SELECT MIN(tb.branch_id) FROM teacher_branches tb WHERE tb.teacher_id = t.id) AS branch_id FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$teacher = $stmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

// Branch admin: only teachers assigned to their own branch.
require_teacher_branch_access($pdo, $id);

$newStatus = $teacher['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

$updateStmt = $pdo->prepare("
    UPDATE teachers
    SET status = :status
    WHERE id = :id
");

$updateStmt->execute([
    'status' => $newStatus,
    'id' => $id
]);

audit_log('TOGGLE_TEACHER_STATUS', 'TEACHERS',
    ($newStatus === 'ACTIVE' ? 'Re-activated' : 'Deactivated') . ' teacher ' . $teacher['full_name'] . ' (' . $teacher['employee_code'] . ')',
    ['entity' => ['teacher', $id, $teacher['full_name'] . ' (' . $teacher['employee_code'] . ')'],
     'branch' => $teacher['branch_id'] !== null ? (int)$teacher['branch_id'] : null,
     'changes' => [['Status', audit_words($teacher['status']), audit_words($newStatus)]]]);

redirect('modules/admin/teachers/index.php');
