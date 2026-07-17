<?php
/**
 * AJAX endpoint: assign or promote a student's level, from either the
 * attendance register (class_session_id given) or a student's profile page
 * (class_session_id omitted). A level is GLOBAL to the student — not tied to
 * a branch — so this never writes a branch; class_session_id here is only
 * used to resolve which branch to check a teacher's access against (their
 * credit balance, reported back for the register's live badge, is global
 * too — see credit_balance()). Any teacher assigned to a branch the student
 * attends may do this; an admin/super admin may always do it. Delegates the
 * write (end old ACTIVE row, insert new one) to assign_student_level(),
 * which also serves as the promotion history.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function level_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    level_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    level_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_student_levels_schema($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$studentId      = (int)($_POST['student_id'] ?? 0);
$levelId        = (int)($_POST['level_id'] ?? 0);
$note           = trim($_POST['note'] ?? '');

if ($studentId <= 0 || $levelId <= 0) {
    level_fail(422, 'Invalid request.');
}

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE id = :id LIMIT 1");
$studentStmt->execute(['id' => $studentId]);
if (!$studentStmt->fetchColumn()) {
    level_fail(404, 'Student not found.');
}

// Resolve the branch this request is happening in the context of — used only
// for the teacher permission check and (when known) the credit balance
// reported back for the register's live badge. Not stored anywhere.
$branchId = 0;
if ($classSessionId > 0) {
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
        level_fail(404, 'Class session not found.');
    }
    $branchId = (int)$session['branch_id'];
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self) {
        level_fail(403, 'Teacher profile not found.');
    }
    $teacherId = (int)$self['id'];

    if ($classSessionId > 0) {
        if (!teacher_can_teach_branch($pdo, $teacherId, $branchId)) {
            level_fail(403, 'You are not assigned to this class\'s branch.');
        }
    } else {
        // No specific session in context (profile page) — allow if this
        // teacher shares ANY branch with the student, same check used to let
        // a teacher view that student's profile in the first place.
        $overlapStmt = $pdo->prepare("
            SELECT 1 FROM student_branches sb
            INNER JOIN teacher_branches tb ON sb.branch_id = tb.branch_id
            WHERE sb.student_id = :sid AND tb.teacher_id = :tid
            LIMIT 1
        ");
        $overlapStmt->execute(['sid' => $studentId, 'tid' => $teacherId]);
        if (!$overlapStmt->fetchColumn()) {
            level_fail(403, 'You are not assigned to a branch this student attends.');
        }
    }
}

$levelStmt = $pdo->prepare("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.id = :id AND l.status = 'ACTIVE'
    LIMIT 1
");
$levelStmt->execute(['id' => $levelId]);
$level = $levelStmt->fetch();
if (!$level) {
    level_fail(404, 'That level was not found.');
}

assign_student_level($pdo, $studentId, $levelId, $_SESSION['user_id'] ?? null, $note);

audit_log(
    'PROMOTE_STUDENT_LEVEL',
    'ATTENDANCE',
    'Set student ' . $studentId . ' to level ' . $levelId . ' (' . $level['level_name'] . ')'
);

echo json_encode([
    'ok'             => true,
    'level_id'       => (int)$level['id'],
    'level_name'     => $level['level_name'],
    'programme_name' => $level['programme_name'],
    'credit_balance' => credit_balance($pdo, $studentId, $levelId),
]);
