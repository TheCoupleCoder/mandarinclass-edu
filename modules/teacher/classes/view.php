<?php
$pageTitle = 'View Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('view', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    render_error_page('Teacher profile not found.', 404);
}

$teacherId = $teacher['id'];

$classId = (int)($_GET['id'] ?? 0);

// Verify this class belongs to the teacher
$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name, b.branch_code, u.full_name AS default_teacher_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT  JOIN teachers dt ON c.teacher_id = dt.id
    LEFT  JOIN users u ON dt.user_id = u.id
    WHERE c.id = :id AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
    LIMIT 1
");
$classStmt->execute(['id' => $classId, 'teacher_id' => $teacherId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/teacher/classes/index.php');
}

$sessionsStmt = $pdo->prepare("
    SELECT * FROM class_sessions
    WHERE class_id = :class_id
    ORDER BY FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
");
$sessionsStmt->execute(['class_id' => $classId]);
$sessions = $sessionsStmt->fetchAll();

$studentsStmt = $pdo->prepare("
    SELECT
        s.id,
        s.student_code,
        s.status AS student_status,
        u.full_name,
        u.email,
        u.mobile_number
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");
$studentsStmt->execute(['class_id' => $classId]);
$students = $studentsStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'My Classes', 'href' => BASE_URL . '/modules/teacher/classes/index.php'],
                ['label' => $class['class_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>View Class</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($class['class_name']); ?></h2>
                    <p class="muted-text">
                        Code: <strong><?php echo e($class['class_code']); ?></strong>
                        &nbsp;|&nbsp; Branch: <strong><?php echo e($class['branch_name']); ?></strong>
                        &nbsp;|&nbsp; Status:
                        <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                            <?php echo e($class['status']); ?>
                        </span>
                    </p>
                </div>
                <a href="edit.php?id=<?php echo e($class['id']); ?>" class="primary-btn">Edit Class</a>
            </div>

            <div class="info-grid">
                <div>
                    <p><strong>Default Teacher:</strong>
                        <?php echo !empty($class['default_teacher_name'])
                            ? e($class['default_teacher_name'])
                            : '<span class="muted-text">Not set</span>'; ?>
                    </p>
                    <p><strong>Fee Type:</strong> <?php echo e(fee_type_label($class['fee_type'])); ?></p>
                    <p><strong>Fee Amount:</strong> RM<?php echo number_format((float)$class['fee_amount'], 2); ?></p>
                    <p><strong>Period:</strong> <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?></p>
                </div>
                <div>
                    <p><strong>Total Students:</strong> <?php echo count($students); ?></p>
                    <p><strong>Total Sessions:</strong> <?php echo count($sessions); ?></p>
                </div>
            </div>
            <p class="muted-text" style="margin-top:6px;">
                Any teacher assigned to this branch can still take over — or the default teacher can release — a
                specific session from the attendance screen, per date.
            </p>
        </div>

        <div class="content-card">
            <h2>Weekly Sessions</h2>
            <?php if (empty($sessions)): ?>
                <p class="muted-text">No sessions configured.</p>
            <?php else: ?>
                <table>
                    <thead>
                    <tr>
                        <th>Day</th>
                        <th>Start Time</th>
                        <th>End Time</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sessions as $session): ?>
                        <tr>
                            <td data-label="Day"><?php echo e($session['day_of_week']); ?></td>
                            <td data-label="Start Time"><?php echo e(substr($session['start_time'], 0, 5)); ?></td>
                            <td data-label="End Time"><?php echo e(substr($session['end_time'], 0, 5)); ?></td>
                            <td data-label="Status"><?php echo e($session['status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>Enrolled Students (<?php echo count($students); ?>)</h2>
            <?php if (empty($students)): ?>
                <p class="muted-text">No students enrolled in this class.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Mobile</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($students as $student): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                                <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                                <td data-label="Email"><?php echo e($student['email']); ?></td>
                                <td data-label="Mobile"><?php echo e($student['mobile_number']); ?></td>
                                <td data-label="Status">
                                    <span class="<?php echo $student['student_status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                                        <?php echo e($student['student_status']); ?>
                                    </span>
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
