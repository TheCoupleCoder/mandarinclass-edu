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

$classSessionId = (int)($_GET['class_session_id'] ?? 0);
$attendanceDate = $_GET['date'] ?? date('Y-m-d');

$isTeacher = current_user_role() === ROLE_TEACHER;

function getSessionDateForSelectedWeek(string $selectedDate, string $dayOfWeek): string
{
    $dayMap = [
        'MONDAY' => 1,
        'TUESDAY' => 2,
        'WEDNESDAY' => 3,
        'THURSDAY' => 4,
        'FRIDAY' => 5,
        'SATURDAY' => 6,
        'SUNDAY' => 7
    ];

    $selectedTimestamp = strtotime($selectedDate);
    $selectedDayNumber = (int)date('N', $selectedTimestamp);

    $mondayTimestamp = strtotime('-' . ($selectedDayNumber - 1) . ' days', $selectedTimestamp);

    $targetOffset = $dayMap[$dayOfWeek] - 1;

    return date('Y-m-d', strtotime('+' . $targetOffset . ' days', $mondayTimestamp));
}

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $sessionStmt = $pdo->prepare("
        SELECT 
            cs.id AS class_session_id,
            cs.day_of_week,
            cs.start_time,
            cs.end_time,
            c.id AS class_id,
            c.class_name,
            c.class_code,
            b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id
          AND c.teacher_id = :teacher_id
        LIMIT 1
    ");

    $sessionStmt->execute([
        'class_session_id' => $classSessionId,
        'teacher_id' => $teacher['id']
    ]);
} else {
    $sessionStmt = $pdo->prepare("
        SELECT 
            cs.id AS class_session_id,
            cs.day_of_week,
            cs.start_time,
            cs.end_time,
            c.id AS class_id,
            c.class_name,
            c.class_code,
            b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id
        LIMIT 1
    ");

    $sessionStmt->execute([
        'class_session_id' => $classSessionId
    ]);
}

$session = $sessionStmt->fetch();

if (!$session) {
    redirect('modules/admin/attendance/index.php');
}

$attendanceDate = getSessionDateForSelectedWeek($attendanceDate, $session['day_of_week']);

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
       AND a.class_session_id = :class_session_id
       AND a.attendance_date = :attendance_date
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");

$stmt->execute([
    'class_id' => $session['class_id'],
    'class_session_id' => $classSessionId,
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
            <h2><?php echo e($session['class_name']); ?></h2>
            <p>
                <strong>Class Code:</strong> <?php echo e($session['class_code']); ?><br>
                <strong>Branch:</strong> <?php echo e($session['branch_name']); ?><br>
                <strong>Date:</strong> <?php echo e($attendanceDate); ?><br>
                <strong>Session:</strong>
                <?php echo e($session['day_of_week']); ?>
                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                -
                <?php echo e(substr($session['end_time'], 0, 5)); ?>
            </p>

            <form method="get" class="mb-20">
                <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                <input type="date" name="date" value="<?php echo e($attendanceDate); ?>"
                       class="filter-input">
                <button type="submit" class="btn-dark">
                    View
                </button>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student Code</th>
                        <th>Name</th>
                        <th>Student Status</th>
                        <th>Attendance Status</th>
                        <th>Remarks</th>
                        <th>Updated At</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="6">No students enrolled in this class.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <tr>
                            <td><?php echo e($record['student_code']); ?></td>
                            <td><?php echo e($record['full_name']); ?></td>
                            <td><?php echo e($record['student_status']); ?></td>
                            <td>
                                <?php echo e($record['attendance_status'] ?? 'NOT_MARKED'); ?>
                            </td>
                            <td><?php echo e($record['remarks']); ?></td>
                            <td><?php echo e($record['updated_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <a href="take.php?class_session_id=<?php echo e($classSessionId); ?>&date=<?php echo e($attendanceDate); ?>"
               class="primary-btn mt-20">
                Take / Edit Attendance
            </a>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>