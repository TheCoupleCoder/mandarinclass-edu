<?php
/**
 * AJAX endpoint: save the optional details on one student's attendance mark —
 * remark, arrival time, leave time. The mark itself (and its credit) is saved by
 * cell-save.php; this only annotates an existing mark, so it never touches
 * credits. Times are for the record only: a student arriving 8:30 for an 8:00
 * class is still one attended class. Returns JSON.
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_login();
header('Content-Type: application/json');

function detail_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    detail_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    detail_fail(405, 'Method not allowed.');
}
enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_attendance_time_columns($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$studentId      = (int)($_POST['student_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$remark         = trim((string)($_POST['remarks'] ?? ''));
$arrived        = trim((string)($_POST['arrived_time'] ?? ''));
$left           = trim((string)($_POST['left_time'] ?? ''));

if ($classSessionId <= 0 || $studentId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    detail_fail(422, 'Invalid request.');
}
foreach ([$arrived, $left] as $t) {
    if ($t !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) {
        detail_fail(422, 'Use a time like 20:30.');
    }
}
if ($arrived !== '' && $left !== '' && $left <= $arrived) {
    detail_fail(422, '"Left" must be after "Arrived".');
}
if (mb_strlen($remark) > 500) {
    detail_fail(422, 'Keep the remark under 500 characters.');
}

$sStmt = $pdo->prepare("SELECT c.branch_id FROM class_sessions cs JOIN classes c ON c.id = cs.class_id WHERE cs.id = :s LIMIT 1");
$sStmt->execute(['s' => $classSessionId]);
$branchId = $sStmt->fetchColumn();
if ($branchId === false) {
    detail_fail(404, 'Class session not found.');
}
require_branch_access($branchId);
if (current_user_role() === ROLE_TEACHER) {
    $tid = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
    if (!$tid || !teacher_can_teach_branch($pdo, $tid, (int)$branchId)) {
        detail_fail(403, 'You are not assigned to this class\'s branch.');
    }
}

$find = $pdo->prepare("
    SELECT a.id, a.class_id, a.remarks, a.arrived_time, a.left_time, u.full_name, s.student_code, c.class_name
    FROM attendance a
    LEFT JOIN students s ON s.id = a.student_id
    LEFT JOIN users u ON u.id = s.user_id
    LEFT JOIN classes c ON c.id = a.class_id
    WHERE a.class_session_id = :s AND a.student_id = :st AND DATE(a.attendance_date) = :d
    LIMIT 1
");
$find->execute(['s' => $classSessionId, 'st' => $studentId, 'd' => $date]);
$before = $find->fetch() ?: [];
$attId = (int)($before['id'] ?? 0);
if ($attId <= 0) {
    detail_fail(409, 'Mark the student first (Present, Late, …), then add the details.');
}

$pdo->prepare("
    UPDATE attendance SET remarks = :r, arrived_time = :a, left_time = :l, updated_at = CURRENT_TIMESTAMP
    WHERE id = :id
")->execute([
    'r'  => $remark,
    'a'  => $arrived !== '' ? $arrived . ':00' : null,
    'l'  => $left !== '' ? $left . ':00' : null,
    'id' => $attId,
]);

$hhmm = static fn($v) => substr((string)$v, 0, 5);
$changes = audit_changes($before, [
    'remarks'      => $remark,
    'arrived_time' => $arrived !== '' ? $arrived . ':00' : null,
    'left_time'    => $left !== '' ? $left . ':00' : null,
], [
    'remarks'      => 'Remark',
    'arrived_time' => ['Arrived', $hhmm],
    'left_time'    => ['Left', $hhmm],
]);
if ($changes) {
    $studentName = ($before['full_name'] ?? ('Student #' . $studentId)) . (!empty($before['student_code']) ? ' (' . $before['student_code'] . ')' : '');
    audit_log('SAVE_ATTENDANCE_DETAILS', 'ATTENDANCE',
        'Updated the attendance details of ' . $studentName . ' for ' . ($before['class_name'] ?? ('class #' . $before['class_id']))
            . ', ' . date('D j M Y', strtotime($date)),
        ['entity' => ['class', (int)$before['class_id']], 'branch' => (int)$branchId, 'changes' => $changes]
    );
}

echo json_encode(['ok' => true, 'message' => 'Details saved.']);
