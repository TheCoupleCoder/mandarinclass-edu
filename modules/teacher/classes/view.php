<?php
$pageTitle = 'View Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    die('Teacher profile not found.');
}

$teacherId = $teacher['id'];

$classId = (int)($_GET['id'] ?? 0);

// Verify this class belongs to the teacher
$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name, b.branch_code
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id AND c.teacher_id = :teacher_id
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
        <h1>View Class</h1>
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
                        <span style="padding:2px 10px;border-radius:20px;font-size:12px;font-weight:600;
                            <?php echo $class['status'] === 'ACTIVE' ? 'background:#d1fae5;color:#065f46;' : 'background:#fee2e2;color:#991b1b;'; ?>">
                            <?php echo e($class['status']); ?>
                        </span>
                    </p>
                </div>
                <a href="edit.php?id=<?php echo e($class['id']); ?>" class="primary-btn">Edit Class</a>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-top:16px;">
                <div>
                    <p><strong>Fee Type:</strong> <?php echo e($class['fee_type']); ?></p>
                    <p><strong>Fee Amount:</strong> RM<?php echo number_format((float)$class['fee_amount'], 2); ?></p>
                </div>
                <div>
                    <p><strong>Total Students:</strong> <?php echo count($students); ?></p>
                    <p><strong>Total Sessions:</strong> <?php echo count($sessions); ?></p>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Weekly Sessions</h2>
            <?php if (empty($sessions)): ?>
                <p class="muted-text">No sessions configured.</p>
            <?php else: ?>
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Day</th>
                        <th style="padding:12px;text-align:left;">Start Time</th>
                        <th style="padding:12px;text-align:left;">End Time</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sessions as $session): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($session['day_of_week']); ?></td>
                            <td style="padding:12px;"><?php echo e(substr($session['start_time'], 0, 5)); ?></td>
                            <td style="padding:12px;"><?php echo e(substr($session['end_time'], 0, 5)); ?></td>
                            <td style="padding:12px;"><?php echo e($session['status']); ?></td>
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
                <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;">
                        <thead>
                        <tr style="background:#f4f7fb;">
                            <th style="padding:12px;text-align:left;">Code</th>
                            <th style="padding:12px;text-align:left;">Name</th>
                            <th style="padding:12px;text-align:left;">Email</th>
                            <th style="padding:12px;text-align:left;">Mobile</th>
                            <th style="padding:12px;text-align:left;">Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($students as $student): ?>
                            <tr style="border-bottom:1px solid #eee;">
                                <td style="padding:12px;"><?php echo e($student['student_code']); ?></td>
                                <td style="padding:12px;"><?php echo e($student['full_name']); ?></td>
                                <td style="padding:12px;"><?php echo e($student['email']); ?></td>
                                <td style="padding:12px;"><?php echo e($student['mobile_number']); ?></td>
                                <td style="padding:12px;">
                                    <span style="padding:2px 10px;border-radius:20px;font-size:12px;font-weight:600;
                                        <?php echo $student['student_status'] === 'ACTIVE' ? 'background:#d1fae5;color:#065f46;' : 'background:#fee2e2;color:#991b1b;'; ?>">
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

        <a href="index.php">← Back to My Classes</a>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
