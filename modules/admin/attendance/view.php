<?php
$pageTitle = 'Attendance Records';

require_once __DIR__ . '/../../../includes/header.php';

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$classId = (int)($_GET['class_id'] ?? 0);
$attendanceDate = $_GET['date'] ?? date('Y-m-d');

$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $classStmt = $pdo->prepare("
        SELECT c.*, b.branch_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE c.id = :class_id
          AND c.teacher_id = :teacher_id
        LIMIT 1
    ");
    $classStmt->execute([
        'class_id' => $classId,
        'teacher_id' => $teacher['id']
    ]);
} else {
    $classStmt = $pdo->prepare("
        SELECT c.*, b.branch_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE c.id = :class_id
        LIMIT 1
    ");
    $classStmt->execute(['class_id' => $classId]);
}

$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/attendance/index.php');
}

/**
 * Show all students enrolled in this class regardless of student status.
 * Attendance data is left joined, so students without attendance records
 * will still appear as NOT_MARKED.
 */
$stmt = $pdo->prepare("
    SELECT 
        s.id AS student_id,
        s.student_code,
        s.status AS student_status,
        u.full_name,
        u.email,
        a.status AS attendance_status,
        a.remarks,
        a.updated_at
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN attendance a
        ON a.student_id = s.id
       AND a.class_id = sc.class_id
       AND a.attendance_date = :attendance_date
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");

$stmt->execute([
    'class_id' => $classId,
    'attendance_date' => $attendanceDate
]);

$records = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Records</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">Back</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2><?php echo e($class['class_name']); ?></h2>
            <p>
                <strong>Branch:</strong> <?php echo e($class['branch_name']); ?><br>
                <strong>Date:</strong> <?php echo e($attendanceDate); ?><br>
                <strong>Schedule:</strong>
                <?php echo e($class['day_of_week']); ?>
                <?php echo e(substr($class['start_time'], 0, 5)); ?>
                -
                <?php echo e(substr($class['end_time'], 0, 5)); ?>
            </p>

            <form method="get" style="margin-bottom:20px;">
                <input type="hidden" name="class_id" value="<?php echo e($classId); ?>">
                <input type="date" name="date" value="<?php echo e($attendanceDate); ?>"
                       style="padding:10px;border:1px solid #ddd;border-radius:8px;">
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    View
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Student Code</th>
                        <th style="padding:12px;text-align:left;">Name</th>
                        <th style="padding:12px;text-align:left;">Student Status</th>
                        <th style="padding:12px;text-align:left;">Attendance Status</th>
                        <th style="padding:12px;text-align:left;">Remarks</th>
                        <th style="padding:12px;text-align:left;">Updated At</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="6" style="padding:14px;">No students enrolled in this class.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($record['student_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($record['full_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($record['student_status']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($record['attendance_status'] ?? 'NOT_MARKED'); ?>
                            </td>
                            <td style="padding:12px;"><?php echo e($record['remarks']); ?></td>
                            <td style="padding:12px;"><?php echo e($record['updated_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <a href="take.php?class_id=<?php echo e($classId); ?>&date=<?php echo e($attendanceDate); ?>"
               style="display:inline-block;margin-top:20px;background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                Take / Edit Attendance
            </a>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>