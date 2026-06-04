<?php
$pageTitle = 'Manage Class Students';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$classId = (int)($_GET['id'] ?? 0);

$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id
    LIMIT 1
");
$classStmt->execute(['id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

ensure_enrollment_history_table($pdo); // DDL — outside any transaction

$error   = '';
$success = '';

/**
 * Returns a clash description if enrolling $studentId into $classId would
 * overlap one of the student's other active class sessions, else ''.
 */
function classScheduleConflict(PDO $pdo, int $studentId, int $classId): string
{
    $targetStmt = $pdo->prepare("
        SELECT day_of_week, start_time, end_time
        FROM class_sessions
        WHERE class_id = :class_id AND status = 'ACTIVE'
    ");
    $targetStmt->execute(['class_id' => $classId]);
    $targetSessions = $targetStmt->fetchAll();

    if (empty($targetSessions)) {
        return '';
    }

    $otherStmt = $pdo->prepare("
        SELECT c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM student_classes sc
        INNER JOIN classes c        ON sc.class_id = c.id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE sc.student_id = :student_id
          AND sc.class_id  <> :class_id
          AND c.status  = 'ACTIVE'
          AND cs.status = 'ACTIVE'
    ");
    $otherStmt->execute(['student_id' => $studentId, 'class_id' => $classId]);
    $otherSessions = $otherStmt->fetchAll();

    foreach ($targetSessions as $t) {
        foreach ($otherSessions as $o) {
            if ($t['day_of_week'] === $o['day_of_week']
                && $t['start_time'] < $o['end_time']
                && $t['end_time']  > $o['start_time']) {
                return 'Clashes with ' . $o['class_name'] . ' on ' . $o['day_of_week'] .
                       ' (' . substr($o['start_time'], 0, 5) . '-' . substr($o['end_time'], 0, 5) . ')';
            }
        }
    }

    return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action    = $_POST['action'] ?? '';
    $studentId = (int)($_POST['student_id'] ?? 0);

    if ($studentId <= 0) {
        $error = 'Please select a valid student.';
    } elseif ($action === 'add') {
        // Must exist and not already be enrolled
        $exists = $pdo->prepare("
            SELECT 1 FROM student_classes WHERE student_id = :s AND class_id = :c LIMIT 1
        ");
        $exists->execute(['s' => $studentId, 'c' => $classId]);

        if ($exists->fetch()) {
            $error = 'That student is already enrolled in this class.';
        } else {
            $conflict = classScheduleConflict($pdo, $studentId, $classId);

            if ($conflict !== '') {
                $error = 'Schedule conflict: ' . $conflict;
            } else {
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)")
                        ->execute(['s' => $studentId, 'c' => $classId]);
                    open_enrollment_period($pdo, $studentId, $classId, date('Y-m-d'));
                    $pdo->commit();

                    audit_log('ENROLL_STUDENT', 'CLASSES', 'Enrolled student ID ' . $studentId . ' into class ID ' . $classId);
                    $success = 'Student enrolled successfully.';
                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $error = 'Failed to enroll student. Please try again.';
                }
            }
        }
    } elseif ($action === 'remove') {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM student_classes WHERE student_id = :s AND class_id = :c")
                ->execute(['s' => $studentId, 'c' => $classId]);
            close_enrollment_period($pdo, $studentId, $classId, date('Y-m-d'));
            $pdo->commit();

            audit_log('UNENROLL_STUDENT', 'CLASSES', 'Removed student ID ' . $studentId . ' from class ID ' . $classId);
            $success = 'Student removed from class. Their enrollment period has been closed.';
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to remove student. Please try again.';
        }
    }
}

// Currently enrolled students (with the open period start date)
$enrolledStmt = $pdo->prepare("
    SELECT
        s.id,
        s.student_code,
        u.full_name,
        u.email,
        (SELECT h.start_date
         FROM student_enrollment_history h
         WHERE h.student_id = s.id AND h.class_id = :class_id_sub AND h.end_date IS NULL
         ORDER BY h.start_date DESC LIMIT 1) AS joined_date
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u    ON s.user_id = u.id
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");
$enrolledStmt->execute([
    'class_id'     => $classId,
    'class_id_sub' => $classId,
]);
$enrolled = $enrolledStmt->fetchAll();

// Active students not currently enrolled in this class
$availableStmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.status = 'ACTIVE'
      AND s.id NOT IN (SELECT student_id FROM student_classes WHERE class_id = :class_id)
    ORDER BY u.full_name ASC
");
$availableStmt->execute(['class_id' => $classId]);
$available = $availableStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Manage Class Students</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">← Back to Classes</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($class['class_name']); ?></h2>
                    <p class="muted-text">
                        <?php echo e($class['class_code']); ?>
                        &nbsp;·&nbsp; <?php echo e($class['branch_name']); ?>
                        &nbsp;·&nbsp; <?php echo count($enrolled); ?> enrolled
                    </p>
                </div>
                <a href="edit.php?id=<?php echo e($class['id']); ?>" class="btn-dark">Edit Class</a>
            </div>

            <h3>Add a Student</h3>
            <?php if (empty($available)): ?>
                <p class="muted-text">All active students are already enrolled in this class.</p>
            <?php else: ?>
                <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="add">
                    <div style="flex:1;min-width:260px;">
                        <label>Student</label>
                        <select name="student_id" required class="filter-input js-searchable" style="width:100%;">
                            <option value="">-- Select a student --</option>
                            <?php foreach ($available as $a): ?>
                                <option value="<?php echo e($a['id']); ?>">
                                    <?php echo e($a['full_name']); ?> (<?php echo e($a['student_code']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="primary-btn">+ Enroll Student</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>Enrolled Students (<?php echo count($enrolled); ?>)</h2>

            <?php if (empty($enrolled)): ?>
                <p class="muted-text">No students are enrolled in this class yet.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Enrolled Since</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrolled as $student): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                                <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                                <td data-label="Email"><?php echo e($student['email']); ?></td>
                                <td data-label="Enrolled Since"><?php echo e($student['joined_date'] ?: '—'); ?></td>
                                <td data-label="">
                                    <div class="table-actions">
                                        <a href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo e($student['id']); ?>">View</a>
                                        <form method="post" style="display:contents;" onsubmit="return confirm('Remove this student from the class? Their enrollment period will be closed.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                            <input type="hidden" name="action" value="remove">
                                            <input type="hidden" name="student_id" value="<?php echo e($student['id']); ?>">
                                            <button type="submit" class="btn-link action-danger">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
