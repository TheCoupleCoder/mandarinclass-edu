<?php
/**
 * AJAX endpoint: add a teacher to one session occurrence (class_session_id +
 * date). Co-teaching: a class date may have several teachers, up to the limit
 * on Settings → Teaching rules (max_teachers_per_class(); online classes: 1).
 * A teacher may only add themself; an admin/super admin may add any teacher
 * eligible for the class's branch. Neither may go over the limit — someone
 * must be released first (release-teacher.php). Attendance already recorded
 * with no teacher picks up this one; rows that already name a teacher keep it.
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
    SELECT c.branch_id, c.class_name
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
// New permission rules (once Attendance is switched over): office staff need
// the "Assign other teachers" tick. Teachers can only ever add themselves.
if (!$isTeacher && !access_tick('attendance.assign_others')) {
    teacher_fail(403, 'You can\'t change who teaches a class.');
}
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
} else {
    if (!teacher_can_teach_branch($pdo, $teacherId, $branchId)) {
        teacher_fail(422, "That teacher is not assigned to this class's branch.");
    }
}

$current = get_session_teachers($pdo, $classSessionId, $date);
if (!session_has_teacher($current, $teacherId)) {
    $limit = session_teacher_limit($pdo, $classSessionId);
    if (count($current) >= $limit) {
        teacher_fail(409, $limit === 1
            ? session_teacher_names($current) . ' is already teaching this class.'
            : 'This class already has ' . $limit . ' teachers (' . session_teacher_names($current) . '). Remove one first.');
    }
    add_session_teacher($pdo, $classSessionId, $date, $teacherId);

    $pdo->prepare("
        UPDATE attendance SET teacher_id = :tid
        WHERE class_session_id = :sid AND attendance_date = :d AND teacher_id IS NULL
    ")->execute(['tid' => $teacherId, 'sid' => $classSessionId, 'd' => $date]);

}

$teachers = get_session_teachers($pdo, $classSessionId, $date);
$nameStmt = $pdo->prepare("SELECT u.full_name FROM teachers t INNER JOIN users u ON t.user_id = u.id WHERE t.id = :id LIMIT 1");
$nameStmt->execute(['id' => $teacherId]);
$teacherName = $nameStmt->fetchColumn() ?: '';

if (!session_has_teacher($current, $teacherId)) {
    $whoText = $isTeacher ? 'Signed up to teach' : 'Added ' . ($teacherName ?: 'teacher #' . $teacherId) . ' as teacher of';
    audit_log(
        'SET_SESSION_TEACHER',
        'ATTENDANCE',
        $whoText . ' ' . $session['class_name'] . ', ' . date('D j M Y', strtotime($date)),
        [
            'entity'  => ['teacher', $teacherId],
            'branch'  => $branchId,
            'changes' => [['Teachers on ' . date('j M Y', strtotime($date)), session_teacher_names($current) ?: 'Nobody', session_teacher_names($teachers) ?: 'Nobody']],
        ]
    );
}

echo json_encode([
    'ok'            => true,
    'teacher_id'    => $teacherId,
    'teacher_name'  => $teacherName,
    'teachers'      => $teachers,
    'teacher_names' => session_teacher_names($teachers),
    'room'          => max(0, session_teacher_limit($pdo, $classSessionId) - count($teachers)),
]);
