<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_attendance');
require_permission('delete', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/attendance/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$attendanceId     = (int)($_POST['attendance_id']      ?? 0);
$classSessionId   = (int)($_POST['class_session_id']   ?? 0);
$startDate        = $_POST['start_date'] ?? '';
$endDate          = $_POST['end_date']   ?? '';

if ($attendanceId <= 0 || $classSessionId <= 0) {
    redirect('modules/admin/attendance/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("
    SELECT a.id, c.branch_id
    FROM attendance a
    INNER JOIN class_sessions cs ON a.class_session_id = cs.id
    INNER JOIN classes c         ON cs.class_id        = c.id
    WHERE a.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $attendanceId]);
$record = $stmt->fetch();

if (!$record) {
    redirect('modules/admin/attendance/index.php');
}

// Branch admin: this mark belongs to a class at another branch.
require_branch_access($record['branch_id']);

$pdo->prepare("DELETE FROM attendance WHERE id = :id")->execute(['id' => $attendanceId]);

audit_log('DELETE_ATTENDANCE', 'ATTENDANCE', 'Deleted attendance record ID ' . $attendanceId);

flash_set('success', 'Attendance record deleted.');
$qs = http_build_query([
    'class_session_id' => $classSessionId,
    'start_date'       => $startDate,
    'end_date'         => $endDate,
]);
redirect('modules/admin/attendance/view.php?' . $qs);
