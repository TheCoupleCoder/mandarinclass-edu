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
require_feature('module_attendance');
require_permission('view', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$classSessionId = (int)($_GET['class_session_id'] ?? 0);
$startDate      = $_GET['start_date'] ?? date('Y-m-01');
$endDate        = $_GET['end_date']   ?? date('Y-m-d');

$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $sessionStmt = $pdo->prepare("
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_name, c.class_code, b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id AND c.teacher_id = :teacher_id
        LIMIT 1
    ");
    $sessionStmt->execute([
        'class_session_id' => $classSessionId,
        'teacher_id'       => $teacher['id'],
    ]);
} else {
    $sessionStmt = $pdo->prepare("
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_name, c.class_code, b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id
        LIMIT 1
    ");
    $sessionStmt->execute(['class_session_id' => $classSessionId]);
}

$session = $sessionStmt->fetch();

if (!$session) {
    redirect('modules/admin/attendance/index.php');
}

// Clamp dates so end is never before start
if ($endDate < $startDate) {
    $endDate = $startDate;
}

$recordsStmt = $pdo->prepare("
    SELECT
        a.id          AS attendance_id,
        a.attendance_date,
        a.status,
        a.remarks,
        a.updated_at,
        s.student_code,
        u.full_name,
        s.status      AS student_status
    FROM attendance a
    INNER JOIN students s ON a.student_id = s.id
    INNER JOIN users   u ON s.user_id    = u.id
    WHERE a.class_session_id = :class_session_id
      AND a.attendance_date  BETWEEN :start_date AND :end_date
    ORDER BY a.attendance_date DESC, u.full_name ASC
");
$recordsStmt->execute([
    'class_session_id' => $classSessionId,
    'start_date'       => $startDate,
    'end_date'         => $endDate,
]);
$records = $recordsStmt->fetchAll();

$statusColors = [
    'PRESENT' => '#166534',
    'ABSENT'  => '#991b1b',
    'LATE'    => '#92400e',
    'MC'      => '#1e40af',
    'HOLIDAY' => '#4b5563',
];

$flashSuccess = isset($_GET['deleted']) ? 'Attendance record deleted.' : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Records</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">← Back to Board</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($session['class_name']); ?></h2>
                    <p class="muted-text">
                        <?php echo e($session['class_code']); ?>
                        &nbsp;·&nbsp; <?php echo e($session['branch_name']); ?>
                        &nbsp;·&nbsp; <?php echo e($session['day_of_week']); ?>
                        <?php echo e(substr($session['start_time'], 0, 5)); ?>–<?php echo e(substr($session['end_time'], 0, 5)); ?>
                    </p>
                </div>
                <a href="take.php?class_session_id=<?php echo e($classSessionId); ?>&date=<?php echo e($endDate); ?>" class="primary-btn">
                    Take / Edit Attendance
                </a>
            </div>

            <form method="get" class="filter-form">
                <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                <div>
                    <label>From</label>
                    <input type="date" name="start_date" value="<?php echo e($startDate); ?>" class="filter-input">
                </div>
                <div>
                    <label>To</label>
                    <input type="date" name="end_date" value="<?php echo e($endDate); ?>" class="filter-input">
                </div>
                <div class="self-end">
                    <button type="submit" class="btn-dark">View</button>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Status</th>
                        <th>Remarks</th>
                        <th>Updated At</th>
                        <?php if (can('delete', 'module_attendance')): ?>
                        <th>Action</th>
                        <?php endif; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td data-label="" colspan="<?php echo can('delete', 'module_attendance') ? 6 : 5; ?>">
                                No attendance records found for this period.
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <?php $color = $statusColors[$record['status']] ?? '#4b5563'; ?>
                        <tr>
                            <td data-label="Date"><?php echo e($record['attendance_date']); ?></td>
                            <td data-label="Student">
                                <?php echo e($record['full_name']); ?>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
                            <td data-label="Status">
                                <span style="color:<?php echo $color; ?>;font-weight:700;">
                                    <?php echo e($record['status']); ?>
                                </span>
                            </td>
                            <td data-label="Remarks"><?php echo e($record['remarks']); ?></td>
                            <td data-label="Updated At"><?php echo e($record['updated_at'] ? substr($record['updated_at'], 0, 16) : '—'); ?></td>
                            <?php if (can('delete', 'module_attendance')): ?>
                            <td data-label="">
                                <form method="post" action="delete.php" onsubmit="return confirm('Delete this attendance record?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="attendance_id"   value="<?php echo e($record['attendance_id']); ?>">
                                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                    <input type="hidden" name="start_date"      value="<?php echo e($startDate); ?>">
                                    <input type="hidden" name="end_date"        value="<?php echo e($endDate); ?>">
                                    <button type="submit" class="btn-link action-danger">Delete</button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <p class="muted-text" style="margin-top:14px;">
                Showing <?php echo count($records); ?> record<?php echo count($records) !== 1 ? 's' : ''; ?>
                from <?php echo e($startDate); ?> to <?php echo e($endDate); ?>.
            </p>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
