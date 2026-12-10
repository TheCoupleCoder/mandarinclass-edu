<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();
// Office staff only: the permission table alone must never open this page to
// teachers or students (teachers hold "delete classes" for their own online ones).
if (!is_admin_role()) {
    redirect('index.php');
}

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
    SELECT a.id, a.status, a.attendance_date, c.id AS class_id, c.branch_id, c.class_name,
           u.full_name, s.student_code
    FROM attendance a
    LEFT JOIN students s ON s.id = a.student_id
    LEFT JOIN users u    ON u.id = s.user_id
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

// Same as clearing the cell on the register: the credit this mark used
// (its ATTENDANCE deduction) goes back to the student with it.
$refundStmt = $pdo->prepare("
    SELECT COALESCE(SUM(-delta), 0) FROM credit_ledger
    WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE'
");
$refundStmt->execute(['sid' => $attendanceId]);
$refunded = (int)$refundStmt->fetchColumn();
try {
    $pdo->beginTransaction();
    $pdo->prepare("
        DELETE FROM credit_ledger
        WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE'
    ")->execute(['sid' => $attendanceId]);
    $pdo->prepare("DELETE FROM attendance WHERE id = :id")->execute(['id' => $attendanceId]);
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash_set('error', 'Could not delete that attendance mark. Please try again.');
    redirect('modules/admin/attendance/view.php?' . http_build_query([
        'class_session_id' => $classSessionId, 'start_date' => $startDate, 'end_date' => $endDate,
    ]));
}

$studentName = ($record['full_name'] ?? 'Student') . (!empty($record['student_code']) ? ' (' . $record['student_code'] . ')' : '');
$dayText     = date('D j M Y', strtotime((string)$record['attendance_date']));
audit_log('DELETE_ATTENDANCE', 'ATTENDANCE',
    'Deleted the attendance mark of ' . $studentName . ' for ' . $record['class_name'] . ', ' . $dayText,
    [
        'entity'  => ['class', (int)$record['class_id']],
        'branch'  => (int)$record['branch_id'],
        'changes' => array_values(array_filter([
            [$studentName . ', ' . date('j M', strtotime((string)$record['attendance_date'])), audit_words($record['status']), 'Deleted'],
            $refunded > 0 ? ['Credit given back', '—', (string)$refunded] : null,
        ])),
    ]);

flash_set('success', 'Attendance record deleted.' . ($refunded > 0 ? ' The ' . ($refunded === 1 ? 'credit it used was' : $refunded . ' credits it used were') . ' given back.' : ''));
$qs = http_build_query([
    'class_session_id' => $classSessionId,
    'start_date'       => $startDate,
    'end_date'         => $endDate,
]);
redirect('modules/admin/attendance/view.php?' . $qs);
