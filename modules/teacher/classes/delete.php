<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('delete', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/teacher/classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/teacher/classes/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    redirect('modules/teacher/classes/index.php');
}
$teacherId = $teacher['id'];

// A teacher may only delete their own online class (in-person classes are the office's).
$classStmt = $pdo->prepare("
    SELECT id, class_name, class_code, branch_id
    FROM classes
    WHERE id = :id AND teacher_id = :teacher_id AND is_online = 1
    LIMIT 1
");
$classStmt->execute(['id' => $id, 'teacher_id' => $teacherId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/teacher/classes/index.php');
}

$hasStudents = $pdo->prepare("SELECT student_id FROM student_classes WHERE class_id = :id LIMIT 1");
$hasStudents->execute(['id' => $id]);

if ($hasStudents->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — students are enrolled. Remove all enrollments first.');
    redirect('modules/teacher/classes/index.php');
}

$hasPayments = $pdo->prepare("SELECT id FROM student_class_payments WHERE class_id = :id LIMIT 1");
$hasPayments->execute(['id' => $id]);

if ($hasPayments->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — billing records exist for this class.');
    redirect('modules/teacher/classes/index.php');
}

$hasAttendance = $pdo->prepare("SELECT id FROM attendance WHERE class_id = :id LIMIT 1");
$hasAttendance->execute(['id' => $id]);

if ($hasAttendance->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — attendance records exist for this class.');
    redirect('modules/teacher/classes/index.php');
}

// Teachers' recorded hours hang off the class's weekly sessions; deleting
// the class would make them vanish from the hours report and pay.
require_once __DIR__ . '/../../../includes/teaching.php';
ensure_teacher_clock_table($pdo);
$hasHours = $pdo->prepare("SELECT 1 FROM teacher_session_clock tc JOIN class_sessions cs ON cs.id = tc.class_session_id WHERE cs.class_id = :id LIMIT 1");
$hasHours->execute(['id' => $id]);

if ($hasHours->fetch()) {
    flash_set('error', 'Cannot delete "' . $class['class_name'] . '" — teachers have recorded hours for this class. Close it instead.');
    redirect('modules/teacher/classes/index.php');
}

ensure_enrollment_history_table($pdo);
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_bookings_table($pdo);

try {
    $pdo->beginTransaction();
    // Teacher sign-ups and student seat bookings for its dates go with it.
    $pdo->prepare("DELETE FROM class_session_teacher_assignments WHERE class_session_id IN (SELECT id FROM class_sessions WHERE class_id = :id)")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_session_bookings WHERE class_session_id IN (SELECT id FROM class_sessions WHERE class_id = :id)")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_sessions                WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM student_enrollment_history    WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_session_cancellations   WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM class_session_replacements    WHERE class_id = :id")->execute(['id' => $id]);
    $pdo->prepare("DELETE FROM classes                       WHERE id = :id")      ->execute(['id' => $id]);
    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete class. Please try again.');
    redirect('modules/teacher/classes/index.php');
}

audit_log('DELETE_CLASS', 'CLASSES', 'Deleted the online class ' . $class['class_name'] . ' (' . $class['class_code'] . ')', [
    'entity' => ['class', $id, $class['class_name'] . ' (' . $class['class_code'] . ')'],
    'branch' => (int)$class['branch_id'],
]);

flash_set('success', 'Class deleted successfully.');
redirect('modules/teacher/classes/index.php');
