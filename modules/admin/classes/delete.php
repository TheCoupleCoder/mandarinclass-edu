<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_classes');
require_permission('delete', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/classes/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$classStmt = $pdo->prepare("SELECT id, class_name, class_code, branch_id FROM classes WHERE id = :id LIMIT 1");
$classStmt->execute(['id' => $id]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

require_branch_access($class['branch_id']);

$hasStudents = $pdo->prepare("SELECT student_id FROM student_classes WHERE class_id = :id LIMIT 1");
$hasStudents->execute(['id' => $id]);

if ($hasStudents->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — students are enrolled. Remove all enrollments first.');
    redirect('modules/admin/classes/index.php');
}

$hasPayments = $pdo->prepare("SELECT id FROM student_class_payments WHERE class_id = :id LIMIT 1");
$hasPayments->execute(['id' => $id]);

if ($hasPayments->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — billing records exist for this class.');
    redirect('modules/admin/classes/index.php');
}

$hasAttendance = $pdo->prepare("SELECT id FROM attendance WHERE class_id = :id LIMIT 1");
$hasAttendance->execute(['id' => $id]);

if ($hasAttendance->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — attendance records exist for this class.');
    redirect('modules/admin/classes/index.php');
}

ensure_enrollment_history_table($pdo);
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);

try {
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM class_sessions WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM student_enrollment_history WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_session_cancellations WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_session_replacements WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM classes WHERE id = :id")->execute(['id' => $id]);
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete class. Please try again.');
    redirect('modules/admin/classes/index.php');
}

audit_log('DELETE_CLASS', 'CLASSES', 'Deleted class ID ' . $id . ' (' . $class['class_code'] . ' ' . $class['class_name'] . ')');

flash_set('success', 'Class deleted successfully.');
redirect('modules/admin/classes/index.php');
