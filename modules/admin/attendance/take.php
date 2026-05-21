<?php
$pageTitle = 'Take Attendance';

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

$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $attendanceDate = $_POST['attendance_date'];
    $statuses = $_POST['status'] ?? [];
    $remarks = $_POST['remarks'] ?? [];

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare("
            INSERT INTO attendance (
                class_id,
                student_id,
                attendance_date,
                status,
                remarks
            ) VALUES (
                :class_id,
                :student_id,
                :attendance_date,
                :status,
                :remarks
            )
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                remarks = VALUES(remarks),
                updated_at = CURRENT_TIMESTAMP
        ");

        foreach ($statuses as $studentId => $status) {
            $stmt->execute([
                'class_id' => $classId,
                'student_id' => (int)$studentId,
                'attendance_date' => $attendanceDate,
                'status' => $status,
                'remarks' => trim($remarks[$studentId] ?? '')
            ]);
        }

        $pdo->commit();
        $success = 'Attendance saved successfully.';
    } catch (PDOException $e) {
        $pdo->rollBack();
        die('Failed to save attendance.');
    }
}

/**
 * Show all students enrolled in this class regardless of student status.
 */
$studentStmt = $pdo->prepare("
    SELECT 
        s.id AS student_id,
        s.student_code,
        s.status AS student_status,
        u.full_name,
        u.email,
        a.status AS attendance_status,
        a.remarks AS attendance_remarks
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

$studentStmt->execute([
    'class_id' => $classId,
    'attendance_date' => $attendanceDate
]);

$students = $studentStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Take Attendance</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_id=<?php echo e($classId); ?>&date=<?php echo e($attendanceDate); ?>">
                Back to Attendance Records
            </a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2><?php echo e($class['class_name']); ?></h2>
            <p>
                <strong>Branch:</strong> <?php echo e($class['branch_name']); ?><br>
                <strong>Schedule:</strong>
                <?php echo e($class['day_of_week']); ?>
                <?php echo e(substr($class['start_time'], 0, 5)); ?>
                -
                <?php echo e(substr($class['end_time'], 0, 5)); ?>
            </p>

            <?php if ($success): ?>
                <div style="background:#e8fff0;color:#087f23;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <form method="get" style="margin-bottom:20px;">
                <input type="hidden" name="class_id" value="<?php echo e($classId); ?>">
                <label>Attendance Date</label>
                <input type="date" name="date" value="<?php echo e($attendanceDate); ?>"
                       style="padding:10px;border:1px solid #ddd;border-radius:8px;">
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    Load
                </button>
            </form>

            <form method="post">
                <input type="hidden" name="attendance_date" value="<?php echo e($attendanceDate); ?>">

                <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;">
                        <thead>
                        <tr style="background:#f4f7fb;">
                            <th style="padding:12px;text-align:left;">Student Code</th>
                            <th style="padding:12px;text-align:left;">Student Name</th>
                            <th style="padding:12px;text-align:left;">Student Status</th>
                            <th style="padding:12px;text-align:left;">Attendance Status</th>
                            <th style="padding:12px;text-align:left;">Remarks</th>
                        </tr>
                        </thead>

                        <tbody>
                        <?php if (empty($students)): ?>
                            <tr>
                                <td colspan="5" style="padding:14px;">
                                    No students enrolled in this class.
                                </td>
                            </tr>
                        <?php endif; ?>

                        <?php foreach ($students as $student): ?>
                            <?php $currentStatus = $student['attendance_status'] ?? 'PRESENT'; ?>

                            <tr style="border-bottom:1px solid #eee;">
                                <td style="padding:12px;"><?php echo e($student['student_code']); ?></td>
                                <td style="padding:12px;"><?php echo e($student['full_name']); ?></td>
                                <td style="padding:12px;"><?php echo e($student['student_status']); ?></td>
                                <td style="padding:12px;">
                                    <select name="status[<?php echo e($student['student_id']); ?>]"
                                            style="padding:8px;border:1px solid #ddd;border-radius:8px;">
                                        <?php foreach (['PRESENT', 'ABSENT', 'LATE', 'MC', 'HOLIDAY'] as $status): ?>
                                            <option value="<?php echo $status; ?>" <?php echo $currentStatus === $status ? 'selected' : ''; ?>>
                                                <?php echo $status; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td style="padding:12px;">
                                    <input
                                        name="remarks[<?php echo e($student['student_id']); ?>]"
                                        value="<?php echo e($student['attendance_remarks']); ?>"
                                        style="width:100%;padding:8px;border:1px solid #ddd;border-radius:8px;"
                                    >
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($students)): ?>
                    <button type="submit" style="margin-top:20px;background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                        Save Attendance
                    </button>
                <?php endif; ?>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>