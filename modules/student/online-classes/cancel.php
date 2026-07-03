<?php
require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_online_classes');
require_permission('edit', 'module_online_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/student/online-classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

$classId = (int)($_POST['class_id'] ?? 0);

// Confirm this is an online class the student is actually enrolled in.
$checkStmt = $pdo->prepare("
    SELECT 1
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    WHERE sc.student_id = :student_id AND sc.class_id = :class_id AND c.is_online = 1
    LIMIT 1
");
$checkStmt->execute(['student_id' => $studentId, 'class_id' => $classId]);

if ($checkStmt->fetch()) {
    try {
        $pdo->beginTransaction();

        $pdo->prepare("DELETE FROM student_classes WHERE student_id = :s AND class_id = :c")
            ->execute(['s' => $studentId, 'c' => $classId]);
        close_enrollment_period($pdo, $studentId, $classId, app_today('Y-m-d H:i:s'));

        $pdo->commit();

        audit_log('CANCEL_ONLINE_BOOKING', 'ONLINE_CLASSES',
            'Student ID ' . $studentId . ' cancelled online class ID ' . $classId);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

redirect('modules/student/online-classes/index.php');
