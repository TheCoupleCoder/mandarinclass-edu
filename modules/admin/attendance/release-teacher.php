<?php
/**
 * AJAX endpoint: release a teacher's own claim on one session occurrence
 * (class_session_id + date) — clears the class_session_teacher_assignments
 * row so someone else can take it over cleanly. A teacher may only release
 * their OWN claim; an admin/super admin may release on behalf of any teacher
 * assigned to the class's branch. Historical attendance already marked for
 * that date is left untouched.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function release_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    release_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    release_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_teacher_log_table($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false) {
    release_fail(422, 'Invalid request.');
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
    release_fail(404, 'Class session not found.');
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
        release_fail(403, 'Teacher profile not found.');
    }
    if (!teacher_can_teach_branch($pdo, (int)$self['id'], $branchId)) {
        release_fail(403, 'You are not assigned to this class\'s branch.');
    }
    $teacherId = (int)$self['id'];
} else {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    if ($teacherId <= 0) {
        release_fail(422, 'Invalid request.');
    }
}

$released = clear_session_teacher($pdo, $classSessionId, $date, $teacherId);
if (!$released) {
    release_fail(409, 'You are not currently assigned to this session.');
}

audit_log(
    'RELEASE_SESSION_TEACHER',
    'ATTENDANCE',
    'Teacher ' . $teacherId . ' released class session ' . $classSessionId . ' on ' . $date
);

echo json_encode(['ok' => true]);
