<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}

require_feature('module_teachers');
require_permission('delete', 'module_teachers');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/teachers/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/teachers/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("
    SELECT t.id, t.employee_code, u.full_name,
           (SELECT MIN(tb.branch_id) FROM teacher_branches tb WHERE tb.teacher_id = t.id) AS branch_id,
           (SELECT GROUP_CONCAT(b.branch_name ORDER BY b.branch_name SEPARATOR ', ') FROM teacher_branches tb JOIN branches b ON b.id = tb.branch_id WHERE tb.teacher_id = t.id) AS branch_names
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.id = :id
    LIMIT 1
");
$teacherStmt->execute(['id' => $id]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

// Branch admin: only teachers assigned to their own branch.
require_teacher_branch_access($pdo, $id);


try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM teacher_branches WHERE teacher_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM teachers WHERE id = :id")->execute(['id' => $id]);
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete teacher profile. Please try again.');
    redirect('modules/admin/teachers/index.php');
}

audit_log('DELETE_TEACHER', 'TEACHERS',
    'Deleted the teacher profile of ' . $teacher['full_name'] . ' (' . $teacher['employee_code'] . ')'
    . (!empty($teacher['branch_names']) ? ', who taught at ' . $teacher['branch_names'] : '')
    . '. Their login account was kept.',
    ['entity' => ['teacher', $id, $teacher['full_name'] . ' (' . $teacher['employee_code'] . ')'],
     'branch' => $teacher['branch_id'] !== null ? (int)$teacher['branch_id'] : null]);

flash_set('success', 'Teacher profile deleted successfully.');
redirect('modules/admin/teachers/index.php');
