<?php
require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_feature('module_online_classes');
require_permission('edit', 'module_online_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/teacher/availability/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    render_error_page('Teacher profile not found.', 404);
}
$teacherId = $teacher['id'];

$action  = $_POST['action'] ?? '';
$classId = (int)($_POST['class_id'] ?? 0);

// Must be an online class at a branch this teacher is assigned to.
$classStmt = $pdo->prepare("
    SELECT id, status FROM classes
    WHERE id = :id AND branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id) AND is_online = 1
    LIMIT 1
");
$classStmt->execute(['id' => $classId, 'teacher_id' => $teacherId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/teacher/availability/index.php');
}

$newStatus = null;
if ($action === 'deactivate' && $class['status'] === 'ACTIVE') {
    $newStatus = 'INACTIVE';
} elseif ($action === 'activate' && $class['status'] === 'INACTIVE') {
    $newStatus = 'ACTIVE';
}

if ($newStatus !== null) {
    try {
        $pdo->prepare("UPDATE classes SET status = :status WHERE id = :id")
            ->execute(['status' => $newStatus, 'id' => $classId]);

        audit_log('TOGGLE_ONLINE_CLASS', 'ONLINE_CLASSES',
            'Teacher set online class ID ' . $classId . ' to ' . $newStatus);
    } catch (PDOException $e) {
        // leave as-is on failure
    }
}

redirect('modules/teacher/availability/index.php');
