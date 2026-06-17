<?php
$pageTitle = 'Admin Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — ensures is_online/subject/capacity exist

$today = date('Y-m-d');
$todayDay = strtoupper(date('l'));

$isSuperAdmin    = current_user_role() === ROLE_SUPER_ADMIN;
$showStudents    = $isSuperAdmin || is_feature_enabled('module_students');
$showAttendance  = $isSuperAdmin || is_feature_enabled('module_attendance');
$showBilling     = $isSuperAdmin || is_feature_enabled('module_billing');

$totalStudents = 0;
if ($showStudents) {
    $totalStudentsStmt = $pdo->query("
        SELECT COUNT(*) AS total
        FROM students
        WHERE status = 'ACTIVE'
    ");
    $totalStudents = $totalStudentsStmt->fetch()['total'] ?? 0;
}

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

$unpaidBilling = 0;
if ($showBilling) {
    $unpaidBillingStmt = $pdo->query("
        SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total
        FROM student_class_payments
        WHERE payment_status IN ('UNPAID', 'PARTIAL')
    ");
    $unpaidBilling = $unpaidBillingStmt->fetch()['total'] ?? 0;
}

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

// All active class sessions scheduled this week, grouped by weekday.
$weekDays = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$weekSessionsStmt = $pdo->query("
    SELECT
        cs.id AS class_session_id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        c.is_online,
        b.branch_name,
        u.full_name AS teacher_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE cs.status = 'ACTIVE'
      AND c.status = 'ACTIVE'
    GROUP BY
        cs.id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id,
        c.class_name,
        c.class_code,
        c.is_online,
        b.branch_name,
        u.full_name
    ORDER BY cs.start_time ASC
");
$weekRows = $weekSessionsStmt->fetchAll();

$weekSessions = array_fill_keys($weekDays, []);
foreach ($weekRows as $weekRow) {
    if (isset($weekSessions[$weekRow['day_of_week']])) {
        $weekSessions[$weekRow['day_of_week']][] = $weekRow;
    }
}
$weekSessionCount = count($weekRows);
$cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];

$recentPayments = [];
if ($showBilling) {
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
}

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
            <?php if ($showStudents): ?>
            <div class="dashboard-card">
                <h3>Total Students</h3>
                <div class="number"><?php echo e($totalStudents); ?></div>
            </div>
            <?php endif; ?>

            <div class="dashboard-card">
                <h3>Total Teachers</h3>
                <div class="number"><?php echo e($totalTeachers); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Active Classes</h3>
                <div class="number"><?php echo e($activeClasses); ?></div>
            </div>

            <?php if ($showBilling): ?>
            <div class="dashboard-card">
                <h3>Unpaid Billing</h3>
                <div class="number">RM<?php echo number_format((float)$unpaidBilling, 2); ?></div>
            </div>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>This Week's Classes</h2>
                    <p class="muted-text">All active classes scheduled this week, grouped by day.</p>
                </div>

                <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php" class="primary-btn">
                    Manage Classes
                </a>
            </div>

            <?php if ($weekSessionCount === 0): ?>
                <div class="kanban-empty">No active classes scheduled this week.</div>
            <?php else: ?>
                <?php $activeWeekDays = array_filter($weekSessions, fn($s) => !empty($s)); ?>
                <div class="kanban-board">
                    <?php foreach ($activeWeekDays as $weekDay => $sessions): ?>
                    <div class="kanban-col">
                        <div class="kanban-col-header">
                            <span class="kanban-col-title"><?php echo ucfirst(strtolower($weekDay)); ?></span>
                            <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                        </div>

                        <?php foreach ($sessions as $s): ?>
                        <?php $accentColor = $cardColors[$s['class_id'] % count($cardColors)]; ?>
                        <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                            <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                            <div class="kanban-card-code">
                                <?php echo e($s['class_code']); ?><?php echo !empty($s['is_online']) ? ' · Online' : ''; ?>
                            </div>
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
                            <div class="kanban-card-meta">
                                <?php echo e($s['teacher_name'] ?? '—'); ?>
                            </div>
                            <div class="kanban-card-footer">
                                <span class="kanban-card-time">
                                    <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                </span>
                                <span class="kanban-card-students">
                                    <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
        <div class="content-card">
            <h2>Login as User</h2>
            <p class="muted-text">
                Enter a username (or email) to sign in as that account for support. You can switch
                between accounts and return to your own from the bar at the bottom of the screen.
            </p>
            <?php if (isset($_GET['imp_error'])): ?>
                <div class="alert-error"><?php echo e($_GET['imp_error']); ?></div>
            <?php endif; ?>
            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php"
                  style="display:flex;gap:8px;flex-wrap:wrap;max-width:560px;">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="action" value="start">
                <input type="text" name="username" required placeholder="Username or email" class="form-control" style="flex:1;min-width:180px;">
                <input type="password" name="confirm_password" required placeholder="Your password" autocomplete="off" class="form-control" style="flex:1;min-width:160px;">
                <button type="submit" class="primary-btn">Login as</button>
            </form>
        </div>
        <?php endif; ?>

        <?php if ($showAttendance): ?>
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
        <?php endif; ?>

        <?php if ($showBilling): ?>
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
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>