<?php
require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_online_classes');
require_permission('create', 'module_online_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/student/online-classes/browse.php');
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

/** Bounce back to browse with a flash message. */
function bookingRedirect(string $type, string $message): void
{
    flash_set($type, $message);
    redirect('modules/student/online-classes/browse.php');
}

if ($classId <= 0) {
    bookingRedirect('error', 'Please choose a class to book.');
}

try {
    $pdo->beginTransaction();

    // Capacity check + insert. NOTE: the `classes` table is currently MyISAM,
    // so this transaction and FOR UPDATE are no-ops at the DB level — the
    // check-then-insert has a small theoretical race for the last seat. This
    // matches the rest of the app's concurrency posture; converting the core
    // tables to InnoDB would make this locking real with no code change.
    $classStmt = $pdo->prepare("
        SELECT id, capacity, status, is_online, class_name, class_code
        FROM classes
        WHERE id = :id
        FOR UPDATE
    ");
    $classStmt->execute(['id' => $classId]);
    $class = $classStmt->fetch();

    if (!$class || (int)$class['is_online'] !== 1 || $class['status'] !== 'ACTIVE') {
        $pdo->rollBack();
        bookingRedirect('error', 'That class is no longer available.');
    }

    // Already enrolled?
    $dupStmt = $pdo->prepare("
        SELECT 1 FROM student_classes WHERE class_id = :class_id AND student_id = :student_id LIMIT 1
    ");
    $dupStmt->execute(['class_id' => $classId, 'student_id' => $studentId]);
    if ($dupStmt->fetch()) {
        $pdo->rollBack();
        bookingRedirect('error', 'You have already booked this class.');
    }

    // Capacity check (seats used = current enrolment count).
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM student_classes WHERE class_id = :class_id");
    $countStmt->execute(['class_id' => $classId]);
    $enrolled = (int)$countStmt->fetchColumn();

    if ($class['capacity'] !== null && $enrolled >= (int)$class['capacity']) {
        $pdo->rollBack();
        bookingRedirect('error', 'That class is already full.');
    }

    // Schedule clash against the student's other classes (online + in-person).
    $conflict = class_schedule_conflict($pdo, $studentId, $classId);
    if ($conflict !== '') {
        $pdo->rollBack();
        bookingRedirect('error', 'Schedule conflict: ' . $conflict);
    }

    // Enrol + open an enrollment period (keeps attendance/billing in sync).
    $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)")
        ->execute(['s' => $studentId, 'c' => $classId]);
    open_enrollment_period($pdo, $studentId, $classId, app_today('Y-m-d H:i:s'));

    $pdo->commit();

    audit_log('BOOK_ONLINE_CLASS', 'ONLINE_CLASSES',
        'Booked the online class ' . $class['class_name'] . ' (' . $class['class_code'] . ')',
        [
            'entity'  => ['student', (int)$studentId],
            'changes' => [['Online class ' . $class['class_name'], 'Not booked', 'Booked (seat ' . ($enrolled + 1) . ($class['capacity'] !== null ? ' of ' . (int)$class['capacity'] : '') . ')']],
        ]);

    redirect('modules/student/online-classes/index.php');
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    bookingRedirect('error', 'Could not complete the booking. Please try again.');
}
