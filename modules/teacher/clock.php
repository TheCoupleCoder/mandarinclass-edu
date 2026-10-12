<?php
/**
 * AJAX endpoint: a teacher's own check-in / check-out for one class occurrence
 * (class_session_id + date). Returns JSON.
 *
 *   action=in   — check in now (or at ?time=HH:MM)
 *   action=out  — check out now (or at ?time=HH:MM)
 *   action=set  — save both times: check_in=HH:MM, check_out=HH:MM (either may be blank)
 *   action=covered  — another teacher covered this class: covered_by=<teacher id>
 *                     (the occurrence is handed over to them)
 *   action=taught   — undo "covered": back to normal (TAUGHT, times kept)
 *
 * Teachers act on their own record; an admin may pass teacher_id to correct a
 * teacher's record. A teacher checking in to an occurrence nobody holds yet is
 * signed up for it (same as marking attendance does); one held by another
 * teacher is refused. Corrections made after the class day are flagged
 * edited_late so the office can see them.
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
header('Content-Type: application/json');

function clock_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if (!$isTeacher && !is_admin_role()) {
    clock_fail(403, 'You do not have access to teaching records.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    clock_fail(405, 'Method not allowed.');
}
enforce_csrf_protection();
if (!$isTeacher) {
    require_permission('create', 'module_attendance');
}

require_once __DIR__ . '/../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_teacher_log_table($pdo);

$action         = $_POST['action'] ?? '';
$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
if ($classSessionId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
    clock_fail(422, 'Invalid request.');
}

$sStmt = $pdo->prepare("
    SELECT cs.id, cs.start_time, cs.end_time, c.branch_id, c.class_name
    FROM class_sessions cs INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :s LIMIT 1
");
$sStmt->execute(['s' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    clock_fail(404, 'Class not found.');
}
require_branch_access($session['branch_id']);

if ($isTeacher) {
    $teacherId = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
    if (!$teacherId) {
        clock_fail(403, 'Teacher profile not found.');
    }
    if (!teacher_can_teach_branch($pdo, $teacherId, (int)$session['branch_id'])) {
        clock_fail(403, 'You are not assigned to this class\'s branch.');
    }
} else {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $holder = get_session_teacher($pdo, $classSessionId, $date);
    if ($teacherId <= 0 && $holder) {
        $teacherId = (int)$holder['teacher_id'];
    }
    if ($teacherId <= 0) {
        clock_fail(422, 'Choose who taught this class first.');
    }
}

$today = app_today();
if ($date > $today && in_array($action, ['in', 'out', 'set'], true)) {
    clock_fail(409, 'You can\'t record times for a class that hasn\'t happened yet.');
}
$editedLate = $date < $today;

// Who holds the occurrence? A teacher may only record their own class.
$holder = get_session_teacher($pdo, $classSessionId, $date);
if ($isTeacher) {
    if ($holder && (int)$holder['teacher_id'] !== $teacherId && $action !== 'taught') {
        clock_fail(409, $holder['full_name'] . ' is teaching this class.');
    }
    if (!$holder && in_array($action, ['in', 'set'], true)) {
        set_session_teacher($pdo, $classSessionId, $date, $teacherId);
    }
}

$toDateTime = static function (string $hhmm) use ($date): ?string {
    $hhmm = trim($hhmm);
    if ($hhmm === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hhmm)) {
        clock_fail(422, 'Use a time like 19:55.');
    }
    return $date . ' ' . $hhmm . ':00';
};

$nowHm = date('H:i', app_now());
$current = teacher_clock_get($pdo, $classSessionId, $date, $teacherId);
$message = 'Saved.';

switch ($action) {
    case 'in':
        $at = $toDateTime($_POST['time'] ?? $nowHm);
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_in' => $at, 'status' => 'TAUGHT', 'covered_by' => null], $editedLate);
        $message = 'Checked in at ' . fmt_time12($at) . ' for ' . $session['class_name'] . '.';
        break;

    case 'out':
        if (!$current || !$current['check_in']) {
            clock_fail(409, 'Check in first.');
        }
        $at = $toDateTime($_POST['time'] ?? $nowHm);
        if ($at <= $current['check_in']) {
            clock_fail(422, 'Check-out must be after check-in.');
        }
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_out' => $at], $editedLate);
        $mins = minutes_between($current['check_in'], $at);
        $message = 'Checked out at ' . fmt_time12($at) . '. ' . fmt_hours($mins) . ' recorded for ' . $session['class_name'] . '.';
        break;

    case 'set':
        $in  = $toDateTime($_POST['check_in'] ?? '');
        $out = $toDateTime($_POST['check_out'] ?? '');
        if ($in && $out && $out <= $in) {
            clock_fail(422, 'Check-out must be after check-in.');
        }
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_in' => $in, 'check_out' => $out, 'status' => 'TAUGHT', 'covered_by' => null], $editedLate);
        $message = ($in && $out) ? fmt_hours(minutes_between($in, $out)) . ' recorded.' : 'Times saved.';
        if ($editedLate) {
            $message .= ' Marked "Edited" for the office.';
        }
        break;

    case 'covered':
        $coverId = (int)($_POST['covered_by'] ?? 0);
        if ($coverId <= 0 || $coverId === $teacherId) {
            clock_fail(422, 'Choose the teacher who covered.');
        }
        if (!teacher_can_teach_branch($pdo, $coverId, (int)$session['branch_id'])) {
            clock_fail(422, 'That teacher is not assigned to this branch.');
        }
        set_session_teacher($pdo, $classSessionId, $date, $coverId);
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['status' => 'COVERED', 'covered_by' => $coverId, 'check_in' => null, 'check_out' => null], $editedLate);
        $n = $pdo->prepare("SELECT u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :t");
        $n->execute(['t' => $coverId]);
        $message = 'Saved — ' . ($n->fetchColumn() ?: 'the other teacher') . ' is now down as teaching this class.';
        break;

    case 'taught':
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['status' => 'TAUGHT', 'covered_by' => null], $editedLate);
        if ($isTeacher) {
            set_session_teacher($pdo, $classSessionId, $date, $teacherId);
        }
        $message = 'Back to: you taught this class.';
        break;

    default:
        clock_fail(422, 'Unknown action.');
}

audit_log('TEACHER_CLOCK', 'ATTENDANCE', strtoupper($action) . ' · session ' . $classSessionId . ' · ' . $date . ' · teacher ' . $teacherId);

$after = teacher_clock_get($pdo, $classSessionId, $date, $teacherId);
echo json_encode([
    'ok'        => true,
    'message'   => $message,
    'check_in'  => $after['check_in'] ? substr($after['check_in'], 11, 5) : '',
    'check_out' => $after['check_out'] ? substr($after['check_out'], 11, 5) : '',
    'hours'     => fmt_hours(teacher_clock_minutes($after)),
]);
