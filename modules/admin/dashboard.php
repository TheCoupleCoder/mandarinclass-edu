<?php
$pageTitle = 'Admin Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$today = date('Y-m-d');
$todayDay = strtoupper(date('l'));

$totalStudentsStmt = $pdo->query("
    SELECT COUNT(*) AS total
    FROM students
    WHERE status = 'ACTIVE'
");
$totalStudents = $totalStudentsStmt->fetch()['total'] ?? 0;

$totalTeachersStmt = $pdo->query("
    SELECT COUNT(*) AS total
    FROM teachers
    WHERE status = 'ACTIVE'
");
$totalTeachers = $totalTeachersStmt->fetch()['total'] ?? 0;

$activeClassesStmt = $pdo->query("
    SELECT COUNT(*) AS total
    FROM classes
    WHERE status = 'ACTIVE'
");
$activeClasses = $activeClassesStmt->fetch()['total'] ?? 0;

$unpaidBillingStmt = $pdo->query("
    SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total
    FROM student_class_payments
    WHERE payment_status IN ('UNPAID', 'PARTIAL')
");
$unpaidBilling = $unpaidBillingStmt->fetch()['total'] ?? 0;

$todaySessionsStmt = $pdo->prepare("
    SELECT 
        cs.id AS class_session_id,
        cs.start_time,
        cs.end_time,
        c.class_name,
        c.class_code,
        b.branch_name,
        u.full_name AS teacher_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE cs.day_of_week = :today_day
      AND cs.status = 'ACTIVE'
      AND c.status = 'ACTIVE'
    GROUP BY 
        cs.id,
        cs.start_time,
        cs.end_time,
        c.class_name,
        c.class_code,
        b.branch_name,
        u.full_name
    ORDER BY cs.start_time ASC
    LIMIT 8
");
$todaySessionsStmt->execute([
    'today_day' => $todayDay
]);
$todaySessions = $todaySessionsStmt->fetchAll();

$recentPaymentsStmt = $pdo->query("
    SELECT 
        pt.payment_date,
        pt.amount,
        pt.payment_method,
        pt.reference_no,
        u.full_name AS student_name,
        s.student_code,
        c.class_name
    FROM payment_transactions pt
    INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON scp.class_id = c.id
    ORDER BY pt.payment_date DESC, pt.id DESC
    LIMIT 8
");
$recentPayments = $recentPaymentsStmt->fetchAll();

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Admin Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="dashboard-card stat-card">
                <span class="stat-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                    </svg>
                </span>
                <div>
                    <h3>Total Students</h3>
                    <div class="number"><?php echo e($totalStudents); ?></div>
                </div>
            </a>

            <a href="<?php echo BASE_URL; ?>/modules/admin/teachers/index.php" class="dashboard-card stat-card">
                <span class="stat-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M4.26 10.147a60.438 60.438 0 0 0-.491 6.347A48.62 48.62 0 0 1 12 20.904a48.62 48.62 0 0 1 8.232-4.41 60.46 60.46 0 0 0-.491-6.347m-15.482 0a50.636 50.636 0 0 0-2.658-.813A59.906 59.906 0 0 1 12 3.493a59.903 59.903 0 0 1 10.399 5.84c-.896.248-1.783.52-2.658.814m-15.482 0A50.717 50.717 0 0 1 12 13.489a50.702 50.702 0 0 1 7.74-3.342M6.75 15a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5Zm0 0v-3.675A55.378 55.378 0 0 1 12 8.443m-7.007 11.55A5.981 5.981 0 0 0 6.75 15.75v-1.5" />
                    </svg>
                </span>
                <div>
                    <h3>Total Teachers</h3>
                    <div class="number"><?php echo e($totalTeachers); ?></div>
                </div>
            </a>

            <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php" class="dashboard-card stat-card">
                <span class="stat-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
                    </svg>
                </span>
                <div>
                    <h3>Active Classes</h3>
                    <div class="number"><?php echo e($activeClasses); ?></div>
                </div>
            </a>

            <a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php" class="dashboard-card stat-card<?php echo $unpaidBilling > 0 ? ' stat-card-alert' : ''; ?>">
                <span class="stat-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375M21 4.5H3.75A1.125 1.125 0 0 0 2.625 5.625M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" />
                    </svg>
                </span>
                <div>
                    <h3>Unpaid Billing</h3>
                    <div class="number">RM<?php echo number_format((float)$unpaidBilling, 2); ?></div>
                </div>
            </a>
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
                    Go to Attendance
                </a>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Time</th>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Teacher</th>
                        <th>Students</th>
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($todaySessions)): ?>
                        <tr>
                            <td data-label="" colspan="6">No sessions scheduled today.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($todaySessions as $session): ?>
                        <tr>
                            <td data-label="Time">
                                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($session['end_time'], 0, 5)); ?>
                            </td>
                            <td data-label="Class">
                                <?php echo e($session['class_name']); ?><br>
                                <small><?php echo e($session['class_code']); ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($session['branch_name']); ?></td>
                            <td data-label="Teacher"><?php echo e($session['teacher_name'] ?? '-'); ?></td>
                            <td data-label="Students"><?php echo e($session['student_count']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">View Attendance</a>
                                </div>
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
                    <h2>Recent Payments</h2>
                    <p class="muted-text">Latest payment transactions recorded.</p>
                </div>

                <a href="<?php echo BASE_URL; ?>/modules/admin/billing/transactions.php" class="primary-btn">
                    View Transactions
                </a>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Class</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($recentPayments)): ?>
                        <tr>
                            <td data-label="" colspan="6">No recent payments found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($recentPayments as $payment): ?>
                        <tr>
                            <td data-label="Date"><?php echo e($payment['payment_date']); ?></td>
                            <td data-label="Student">
                                <?php echo e($payment['student_name']); ?><br>
                                <small><?php echo e($payment['student_code']); ?></small>
                            </td>
                            <td data-label="Class"><?php echo e($payment['class_name']); ?></td>
                            <td data-label="Amount">RM<?php echo number_format((float)$payment['amount'], 2); ?></td>
                            <td data-label="Method"><?php echo e($payment['payment_method']); ?></td>
                            <td data-label="Reference"><?php echo e($payment['reference_no']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>