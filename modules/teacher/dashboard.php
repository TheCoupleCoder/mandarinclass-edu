<?php
$pageTitle = 'Teacher Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$today = date('Y-m-d');
$todayDay = strtoupper(date('l'));

$teacherStmt = $pdo->prepare("
    SELECT 
        t.id AS teacher_id,
        t.employee_code,
        t.specialization,
        u.full_name,
        u.email
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.user_id = :user_id
    LIMIT 1
");

$teacherStmt->execute([
    'user_id' => $_SESSION['user_id']
]);

$teacher = $teacherStmt->fetch();

if (!$teacher) {
    die('Teacher profile not found.');
}

$teacherId = $teacher['teacher_id'];

$totalClassesStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM classes
    WHERE teacher_id = :teacher_id
      AND status = 'ACTIVE'
");

$totalClassesStmt->execute([
    'teacher_id' => $teacherId
]);

$totalClasses = $totalClassesStmt->fetch()['total'] ?? 0;

$totalStudentsStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT sc.student_id) AS total
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    WHERE c.teacher_id = :teacher_id
      AND c.status = 'ACTIVE'
");

$totalStudentsStmt->execute([
    'teacher_id' => $teacherId
]);

$totalStudents = $totalStudentsStmt->fetch()['total'] ?? 0;

$todaySessionsStmt = $pdo->prepare("
    SELECT 
        cs.id AS class_session_id,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        b.branch_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE c.teacher_id = :teacher_id
      AND cs.day_of_week = :today_day
      AND c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
    GROUP BY 
        cs.id,
        cs.start_time,
        cs.end_time,
        c.id,
        c.class_name,
        c.class_code,
        b.branch_name
    ORDER BY cs.start_time ASC
");

$todaySessionsStmt->execute([
    'teacher_id' => $teacherId,
    'today_day' => $todayDay
]);

$todaySessions = $todaySessionsStmt->fetchAll();

$pendingAttendanceStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE c.teacher_id = :teacher_id
      AND cs.day_of_week = :today_day
      AND c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
      AND NOT EXISTS (
          SELECT 1
          FROM attendance a
          WHERE a.class_session_id = cs.id
            AND a.attendance_date = :today
      )
");

$pendingAttendanceStmt->execute([
    'teacher_id' => $teacherId,
    'today_day' => $todayDay,
    'today' => $today
]);

$pendingAttendance = $pendingAttendanceStmt->fetch()['total'] ?? 0;

$upcomingSessionsStmt = $pdo->prepare("
    SELECT 
        cs.id AS class_session_id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.class_name,
        c.class_code,
        b.branch_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE c.teacher_id = :teacher_id
      AND c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
    GROUP BY 
        cs.id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.class_name,
        c.class_code,
        b.branch_name
    ORDER BY 
        FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
        cs.start_time
    LIMIT 10
");

$upcomingSessionsStmt->execute([
    'teacher_id' => $teacherId
]);

$upcomingSessions = $upcomingSessionsStmt->fetchAll();

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Teacher'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Welcome, <?php echo e($teacher['full_name']); ?></h2>
            <p class="muted-text">
                Employee Code: <strong><?php echo e($teacher['employee_code']); ?></strong>
                <?php if (!empty($teacher['specialization'])): ?>
                    | Specialization: <strong><?php echo e($teacher['specialization']); ?></strong>
                <?php endif; ?>
            </p>
        </div>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>My Classes</h3>
                <div class="number"><?php echo e($totalClasses); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>My Students</h3>
                <div class="number"><?php echo e($totalStudents); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Today’s Sessions</h3>
                <div class="number"><?php echo count($todaySessions); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Pending Attendance</h3>
                <div class="number"><?php echo e($pendingAttendance); ?></div>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Today’s Sessions</h2>
                    <p class="muted-text">
                        <?php echo e($today); ?>, <?php echo e($todayDay); ?>
                    </p>
                </div>

                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" class="primary-btn">
                    Attendance Board
                </a>
            </div>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Time</th>
                        <th style="padding:12px;text-align:left;">Class</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Students</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($todaySessions)): ?>
                        <tr>
                            <td colspan="5" style="padding:14px;">No sessions scheduled today.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($todaySessions as $session): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;">
                                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($session['end_time'], 0, 5)); ?>
                            </td>

                            <td style="padding:12px;">
                                <?php echo e($session['class_name']); ?><br>
                                <small><?php echo e($session['class_code']); ?></small>
                            </td>

                            <td style="padding:12px;"><?php echo e($session['branch_name']); ?></td>

                            <td style="padding:12px;"><?php echo e($session['student_count']); ?></td>

                            <td style="padding:12px;">
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/take.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    Take Attendance
                                </a>
                                |
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    View
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>My Weekly Sessions</h2>
                    <p class="muted-text">All active weekly sessions assigned to you.</p>
                </div>
                <a href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php" class="primary-btn">Manage My Classes</a>
            </div>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Day</th>
                        <th style="padding:12px;text-align:left;">Time</th>
                        <th style="padding:12px;text-align:left;">Class</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Students</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($upcomingSessions)): ?>
                        <tr>
                            <td colspan="5" style="padding:14px;">No active sessions assigned.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($upcomingSessions as $session): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($session['day_of_week']); ?></td>

                            <td style="padding:12px;">
                                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($session['end_time'], 0, 5)); ?>
                            </td>

                            <td style="padding:12px;">
                                <?php echo e($session['class_name']); ?><br>
                                <small><?php echo e($session['class_code']); ?></small>
                            </td>

                            <td style="padding:12px;"><?php echo e($session['branch_name']); ?></td>

                            <td style="padding:12px;"><?php echo e($session['student_count']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>