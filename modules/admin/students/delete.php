<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}

require_feature('module_students');
require_permission('delete', 'module_students');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/students/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/students/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$studentStmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.id = :id
    LIMIT 1
");
$studentStmt->execute(['id' => $id]);
$student = $studentStmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

// Branch admin: only students based at their own branch.
require_student_branch_access($pdo, $id);

// The confirm page requires typing the exact student code before this form can
// submit — re-checked here server-side so the endpoint can't be triggered by a
// crafted request that skips that page.
$confirmCode = trim($_POST['confirm_code'] ?? '');
if ($confirmCode !== $student['student_code']) {
    flash_set('error', 'Deletion not confirmed — the typed code did not match. Nothing was deleted.');
    redirect('modules/admin/students/delete-confirm.php?id=' . $id);
}

$hasBilling = $pdo->prepare("SELECT id FROM student_class_payments WHERE student_id = :id LIMIT 1");
$hasBilling->execute(['id' => $id]);

if ($hasBilling->fetch()) {
    flash_set('error', 'Cannot delete "' . $student['full_name'] . '" — billing records exist. Delete the billing records first.');
    redirect('modules/admin/students/index.php');
}

ensure_enrollment_history_table($pdo);

// Read before the rows go: the log entry keeps the branch and class names.
$auditInfo = $pdo->prepare("
    SELECT (SELECT MIN(sb.branch_id) FROM student_branches sb WHERE sb.student_id = :a) AS branch_id,
           (SELECT GROUP_CONCAT(b.branch_name ORDER BY b.branch_name SEPARATOR ', ') FROM student_branches sb JOIN branches b ON b.id = sb.branch_id WHERE sb.student_id = :b) AS branches,
           (SELECT GROUP_CONCAT(c.class_name ORDER BY c.class_name SEPARATOR ', ') FROM student_classes sc JOIN classes c ON c.id = sc.class_id WHERE sc.student_id = :c) AS classes
");
$auditInfo->execute(['a' => $id, 'b' => $id, 'c' => $id]);
$auditInfo = $auditInfo->fetch() ?: [];

try {
    $pdo->beginTransaction();

    $pdo->prepare("DELETE FROM attendance                 WHERE student_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM student_classes            WHERE student_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM student_branches           WHERE student_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM student_enrollment_history WHERE student_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM students                   WHERE id = :id")        ->execute(['id' => $id]);

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete student. Please try again.');
    redirect('modules/admin/students/index.php');
}

audit_log('DELETE_STUDENT', 'STUDENTS',
    'Deleted student ' . $student['full_name'] . ' (' . $student['student_code'] . ')'
    . (!empty($auditInfo['branches']) ? ' of ' . $auditInfo['branches'] : '')
    . (!empty($auditInfo['classes']) ? ', was in ' . $auditInfo['classes'] : '')
    . ' — with their attendance and class history',
    ['entity' => ['student', $id, $student['full_name'] . ' (' . $student['student_code'] . ')'],
     'branch' => !empty($auditInfo['branch_id']) ? (int)$auditInfo['branch_id'] : null]);

flash_set('success', 'Student deleted successfully.');
redirect('modules/admin/students/index.php');
