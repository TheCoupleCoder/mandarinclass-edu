<?php
/**
 * AJAX endpoint: assign (or reassign) the teacher who taught one session
 * occurrence (class_session_id + date). Any teacher may only assign themself,
 * and only a "Take Over" of an UNCLAIMED occurrence (or their own) — once
 * another teacher already has it, it's locked to them until they release it
 * (release-teacher.php). An admin/super admin may still reassign to any
 * teacher eligible for the class's branch regardless of who currently holds
 * it. Existing attendance rows for the occurrence pick up the new teacher_id
 * on their next save (save_attendance_cell() re-stamps it every write).
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function teacher_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    teacher_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    teacher_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_teacher_log_table($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$teacherId      = (int)($_POST['teacher_id'] ?? 0);

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false || $teacherId <= 0) {
    teacher_fail(422, 'Invalid request.');
}

$sStmt = $pdo->prepare("
    SELECT c.branch_id
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :sid
    LIMIT 1
");
$sStmt->execute(['sid' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    teacher_fail(404, 'Class session not found.');
}
$branchId = (int)$session['branch_id'];

// Branch admin: this occurrence belongs to a class at another branch.
require_branch_access($branchId);

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self) {
        teacher_fail(403, 'Teacher profile not found.');
    }
    if (!teacher_can_teach_branch($pdo, (int)$self['id'], $branchId)) {
        teacher_fail(403, 'You are not assigned to this class\'s branch.');
    }
    if ($teacherId !== (int)$self['id']) {
        teacher_fail(403, 'Teachers may only assign themselves.');
    }

    $existing = get_session_teacher($pdo, $classSessionId, $date);
    if ($existing && (int)$existing['teacher_id'] !== (int)$self['id']) {
        teacher_fail(409, 'This session has already been taken over by ' . $existing['full_name'] . '.');
    }
} else {
    if (!teacher_can_teach_branch($pdo, $teacherId, $branchId)) {
        teacher_fail(422, 'That teacher is not assigned to this class\'s branch.');
    }
}

set_session_teacher($pdo, $classSessionId, $date, $teacherId);

// Reassignment should apply retroactively to attendance already recorded for this
// occurrence (the denormalized cache) — matches save_attendance_cell()'s own
// re-stamp-on-every-write behavior for future saves.
$pdo->prepare("
    UPDATE attendance SET teacher_id = :tid
    WHERE class_session_id = :sid AND attendance_date = :d
")->execute(['tid' => $teacherId, 'sid' => $classSessionId, 'd' => $date]);

audit_log(
    'SET_SESSION_TEACHER',
    'ATTENDANCE',
    'Assigned teacher ' . $teacherId . ' to class session ' . $classSessionId . ' on ' . $date
);

$nameStmt = $pdo->prepare("SELECT u.full_name FROM teachers t INNER JOIN users u ON t.user_id = u.id WHERE t.id = :id LIMIT 1");
$nameStmt->execute(['id' => $teacherId]);

echo json_encode(['ok' => true, 'teacher_id' => $teacherId, 'teacher_name' => $nameStmt->fetchColumn() ?: '']);
