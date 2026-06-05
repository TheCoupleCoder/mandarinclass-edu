<?php
$pageTitle = 'Student Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$today = date('Y-m-d');

$studentStmt = $pdo->prepare("
    SELECT 
        s.id AS student_id,
        s.student_code,
        s.enrollment_date,
        s.status,
        u.full_name,
        u.email,
        u.mobile_number
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.user_id = :user_id
    LIMIT 1
");

$studentStmt->execute([
    'user_id' => $_SESSION['user_id']
]);

$student = $studentStmt->fetch();

if (!$student) {
    die('Student profile not found.');
}

$studentId = $student['student_id'];

$totalClassesStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    WHERE sc.student_id = :student_id
      AND c.status = 'ACTIVE'
");

$totalClassesStmt->execute([
    'student_id' => $studentId
]);

$totalClasses = $totalClassesStmt->fetch()['total'] ?? 0;

$outstandingStmt = $pdo->prepare("
    SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total
    FROM student_class_payments
    WHERE student_id = :student_id
      AND payment_status IN ('UNPAID', 'PARTIAL')
");

$outstandingStmt->execute([
    'student_id' => $studentId
]);

$outstandingPayment = $outstandingStmt->fetch()['total'] ?? 0;

$attendanceSummaryStmt = $pdo->prepare("
    SELECT 
        status,
        COUNT(*) AS total
    FROM attendance
    WHERE student_id = :student_id
    GROUP BY status
");

$attendanceSummaryStmt->execute([
    'student_id' => $studentId
]);

$attendanceSummaryRaw = $attendanceSummaryStmt->fetchAll();

$attendanceSummary = [
    'PRESENT' => 0,
    'ABSENT' => 0,
    'LATE' => 0,
    'MC' => 0,
    'HOLIDAY' => 0
];

foreach ($attendanceSummaryRaw as $row) {
    if (isset($attendanceSummary[$row['status']])) {
        $attendanceSummary[$row['status']] = $row['total'];
    }
}

$weeklySessionsStmt = $pdo->prepare("
    SELECT
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        b.branch_name,
        u.full_name AS teacher_name
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    INNER JOIN class_sessions cs ON c.id = cs.class_id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE sc.student_id = :student_id
      AND c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
    ORDER BY
        FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
        cs.start_time
");

$weeklySessionsStmt->execute([
    'student_id' => $studentId
]);

$weeklySessions = $weeklySessionsStmt->fetchAll();

$weekDays = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
$sessionsByDay = array_fill_keys($weekDays, []);
foreach ($weeklySessions as $s) {
    $sessionsByDay[$s['day_of_week']][] = $s;
}

$paymentsStmt = $pdo->prepare("
    SELECT 
        scp.*,
        c.class_name,
        c.class_code,
        b.branch_name
    FROM student_class_payments scp
    INNER JOIN classes c ON scp.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE scp.student_id = :student_id
      AND scp.payment_status IN ('UNPAID', 'PARTIAL')
    ORDER BY scp.due_date ASC, scp.billing_period_start DESC
    LIMIT 8
");

$paymentsStmt->execute([
    'student_id' => $studentId
]);

$outstandingPayments = $paymentsStmt->fetchAll();

$recentAttendanceStmt = $pdo->prepare("
    SELECT 
        a.attendance_date,
        a.status,
        a.remarks,
        c.class_name,
        c.class_code,
        cs.day_of_week,
        cs.start_time,
        cs.end_time
    FROM attendance a
    INNER JOIN classes c ON a.class_id = c.id
    LEFT JOIN class_sessions cs ON a.class_session_id = cs.id
    WHERE a.student_id = :student_id
    ORDER BY a.attendance_date DESC, a.id DESC
    LIMIT 10
");

$recentAttendanceStmt->execute([
    'student_id' => $studentId
]);

$recentAttendance = $recentAttendanceStmt->fetchAll();

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Student'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Welcome, <?php echo e($student['full_name']); ?></h2>
            <p class="muted-text">
                Student Code: <strong><?php echo e($student['student_code']); ?></strong>
                |
                Status: <strong><?php echo e($student['status']); ?></strong>
                |
                Enrollment Date: <strong><?php echo e($student['enrollment_date']); ?></strong>
            </p>
        </div>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>My Classes</h3>
                <div class="number"><?php echo e($totalClasses); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Outstanding Payment</h3>
                <div class="number">RM<?php echo number_format((float)$outstandingPayment, 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Present</h3>
                <div class="number"><?php echo e($attendanceSummary['PRESENT']); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Absent / Late</h3>
                <div class="number">
                    <?php echo e((int)$attendanceSummary['ABSENT'] + (int)$attendanceSummary['LATE']); ?>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>My Weekly Sessions</h2>
            <p class="muted-text">Your active class schedule.</p>

            <?php if (empty($weeklySessions)): ?>
                <div class="kanban-empty">No active sessions found.</div>
            <?php else: ?>
                <?php
                $cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];
                $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s));
                ?>
                <div class="kanban-board">
                    <?php foreach ($activeDays as $day => $sessions): ?>
                    <div class="kanban-col">
                        <div class="kanban-col-header">
                            <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                            <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                        </div>

                        <?php foreach ($sessions as $s): ?>
                        <?php $accentColor = $cardColors[$s['class_id'] % count($cardColors)]; ?>
                        <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                            <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                            <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
                            <div class="kanban-card-footer">
                                <span class="kanban-card-time">
                                    <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                </span>
                                <span class="kanban-card-students">
                                    <?php echo e($s['teacher_name'] ?? '—'); ?>
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>Outstanding Payments</h2>
            <p class="muted-text">Unpaid or partially paid class fees.</p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Period</th>
                        <th>Due</th>
                        <th>Paid</th>
                        <th>Balance</th>
                        <th>Status</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($outstandingPayments)): ?>
                        <tr>
                            <td data-label="" colspan="7">No outstanding payments.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($outstandingPayments as $payment): ?>
                        <?php $balance = (float)$payment['amount_due'] - (float)$payment['amount_paid']; ?>

                        <tr>
                            <td data-label="Class">
                                <?php echo e($payment['class_name']); ?><br>
                                <small><?php echo e($payment['class_code']); ?></small>
                            </td>

                            <td data-label="Branch"><?php echo e($payment['branch_name']); ?></td>

                            <td data-label="Period">
                                <?php echo e($payment['billing_period_start']); ?>
                                to
                                <?php echo e($payment['billing_period_end']); ?>
                            </td>

                            <td data-label="Due">RM<?php echo number_format((float)$payment['amount_due'], 2); ?></td>

                            <td data-label="Paid">RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></td>

                            <td data-label="Balance">RM<?php echo number_format($balance, 2); ?></td>

                            <td data-label="Status"><?php echo e($payment['payment_status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="content-card">
            <h2>Recent Attendance</h2>
            <p class="muted-text">Your latest attendance records.</p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Class</th>
                        <th>Session</th>
                        <th>Status</th>
                        <th>Remarks</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($recentAttendance)): ?>
                        <tr>
                            <td data-label="" colspan="5">No attendance records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($recentAttendance as $attendance): ?>
                        <tr>
                            <td data-label="Date"><?php echo e($attendance['attendance_date']); ?></td>

                            <td data-label="Class">
                                <?php echo e($attendance['class_name']); ?><br>
                                <small><?php echo e($attendance['class_code']); ?></small>
                            </td>

                            <td data-label="Session">
                                <?php echo e($attendance['day_of_week']); ?>
                                <?php echo e(substr($attendance['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($attendance['end_time'], 0, 5)); ?>
                            </td>

                            <td data-label="Status"><?php echo e($attendance['status']); ?></td>

                            <td data-label="Remarks"><?php echo e($attendance['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>