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

ensure_online_class_columns($pdo); // make sure is_online / meeting_link exist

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

$showBilling    = is_feature_enabled('module_billing');
$showAttendance = is_feature_enabled('module_attendance');

$outstandingPayment = 0;
if ($showBilling) {
    $outstandingStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total
        FROM student_class_payments
        WHERE student_id = :student_id
          AND payment_status IN ('UNPAID', 'PARTIAL')
    ");
    $outstandingStmt->execute(['student_id' => $studentId]);
    $outstandingPayment = $outstandingStmt->fetch()['total'] ?? 0;
}

$attendanceSummary = ['PRESENT' => 0, 'ABSENT' => 0, 'LATE' => 0, 'MC' => 0, 'HOLIDAY' => 0];
if ($showAttendance) {
    $attendanceSummaryStmt = $pdo->prepare("
        SELECT status, COUNT(*) AS total
        FROM attendance
        WHERE student_id = :student_id
        GROUP BY status
    ");
    $attendanceSummaryStmt->execute(['student_id' => $studentId]);
    foreach ($attendanceSummaryStmt->fetchAll() as $row) {
        if (isset($attendanceSummary[$row['status']])) {
            $attendanceSummary[$row['status']] = $row['total'];
        }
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
        c.is_online,
        c.meeting_link,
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

// Work out the single next class to surface at the top of the dashboard.
$dayNum = ['MONDAY'=>1,'TUESDAY'=>2,'WEDNESDAY'=>3,'THURSDAY'=>4,'FRIDAY'=>5,'SATURDAY'=>6,'SUNDAY'=>7];
$nowTs       = time();
$nextClass   = null;
$nextBestTs  = null;
$nextStartTs = null;
$nextInProgress = false;

foreach ($weeklySessions as $s) {
    if (!isset($dayNum[$s['day_of_week']])) {
        continue;
    }
    $delta = ($dayNum[$s['day_of_week']] - (int)date('N') + 7) % 7;
    $dayStr = date('Y-m-d', strtotime("+{$delta} day"));
    $start  = strtotime($dayStr . ' ' . $s['start_time']);
    $end    = strtotime($dayStr . ' ' . $s['end_time']);
    $inProg = ($nowTs >= $start && $nowTs <= $end);

    // If today's slot already finished, the next occurrence is next week.
    if ($delta === 0 && $nowTs > $end) {
        $start  = strtotime('+7 day', $start);
        $inProg = false;
    }

    $effective = $inProg ? $nowTs : $start;
    if ($nextBestTs === null || $effective < $nextBestTs) {
        $nextBestTs     = $effective;
        $nextClass      = $s;
        $nextStartTs    = $start;
        $nextInProgress = $inProg;
    }
}

$outstandingPayments = [];
if ($showBilling) {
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
    $paymentsStmt->execute(['student_id' => $studentId]);
    $outstandingPayments = $paymentsStmt->fetchAll();
}

// Class credits (package subsystem). Read-only: balance = SUM(delta) per
// branch+level. May be negative when sessions were attended beyond what was paid.
$showCredits    = is_feature_enabled('module_packages');
$creditBalances = $showCredits ? credit_balances_for_student($pdo, (int)$studentId) : [];

// Value any negative balances as money owed, using the same basis as the admin
// Student Credits page (shared helper → the two views can never disagree).
$creditOwed   = ['owed' => 0.0, 'unpriced' => 0, 'price_by_bucket' => [], 'owed_by_bucket' => []];
$classesOwing = 0; // total negative credits across all levels, as a positive count
if ($showCredits && $creditBalances) {
    $creditOwed = credit_owed_from_balances($pdo, $creditBalances);
    foreach ($creditBalances as $cb) {
        if ((int)$cb['balance'] < 0) {
            $classesOwing += -(int)$cb['balance'];
        }
    }
}
$hasNegativeCredit = $classesOwing > 0;

$recentAttendance = [];
if ($showAttendance) {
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
    $recentAttendanceStmt->execute(['student_id' => $studentId]);
    $recentAttendance = $recentAttendanceStmt->fetchAll();
}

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

        <?php if ($showCredits && $hasNegativeCredit): ?>
        <div class="content-card" style="border-left:6px solid #b00020; background:#fff5f5;">
            <h2 style="color:#b00020; margin-top:0;">⚠ You have classes to pay for</h2>
            <p style="margin:0 0 .5rem;">
                You've attended <strong><?php echo (int)$classesOwing; ?></strong>
                class<?php echo $classesOwing === 1 ? '' : 'es'; ?> beyond your paid credits.
            </p>
            <?php if ((float)$creditOwed['owed'] > 0): ?>
            <p style="margin:0 0 .5rem;">
                Estimated amount to top up:
                <strong style="color:#b00020;">≈ RM<?php echo number_format((float)$creditOwed['owed'], 2); ?></strong>
                <span class="muted-text">— your next invoice will confirm the exact amount.</span>
            </p>
            <?php else: ?>
            <p class="muted-text" style="margin:0 0 .5rem;">
                The office will confirm the amount on your next invoice.
            </p>
            <?php endif; ?>
            <?php if ($showBilling): ?>
            <a href="<?php echo BASE_URL; ?>/modules/student/payments/index.php" class="btn-big">View Payments</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="highlight-grid">
            <div class="highlight-card">
                <h3>Your Next Class</h3>
                <?php if ($nextClass): ?>
                    <div class="hl-main"><?php echo e($nextClass['class_name']); ?></div>
                    <div class="hl-sub">
                        <?php if ($nextInProgress): ?>
                            <strong>Happening now</strong>
                            (<?php echo e(substr($nextClass['start_time'], 0, 5)); ?>–<?php echo e(substr($nextClass['end_time'], 0, 5)); ?>)
                        <?php else: ?>
                            <?php echo e(date('l, j M', $nextStartTs)); ?> at <?php echo e(date('g:i A', $nextStartTs)); ?>
                        <?php endif; ?>
                        <?php if (!empty($nextClass['teacher_name'])): ?>
                            · <?php echo e($nextClass['teacher_name']); ?>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($nextClass['is_online'])): ?>
                        <?php if (!empty($nextClass['meeting_link'])): ?>
                            <a href="<?php echo e($nextClass['meeting_link']); ?>" target="_blank" rel="noopener" class="btn-big join">Join Online Class</a>
                        <?php else: ?>
                            <span class="muted-text">Online · join link coming soon</span>
                        <?php endif; ?>
                    <?php else: ?>
                        <div class="hl-sub" style="margin:0;">📍 <?php echo e($nextClass['branch_name']); ?></div>
                    <?php endif; ?>
                <?php else: ?>
                    <div class="hl-main">—</div>
                    <div class="hl-sub">No upcoming classes scheduled.</div>
                    <a href="<?php echo BASE_URL; ?>/modules/student/classes/index.php" class="btn-big">My Classes</a>
                <?php endif; ?>
            </div>

            <?php if ($showBilling): ?>
            <div class="highlight-card">
                <h3>Amount Due</h3>
                <div class="hl-main">RM<?php echo number_format((float)$outstandingPayment, 2); ?></div>
                <div class="hl-sub">
                    <?php if ((float)$outstandingPayment > 0): ?>
                        Across <?php echo count($outstandingPayments); ?> unpaid invoice<?php echo count($outstandingPayments) !== 1 ? 's' : ''; ?>.
                    <?php else: ?>
                        You're all paid up. Thank you!
                    <?php endif; ?>
                </div>
                <a href="<?php echo BASE_URL; ?>/modules/student/payments/index.php" class="btn-big">View Payments</a>
            </div>
            <?php endif; ?>
        </div>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>My Classes</h3>
                <div class="number"><?php echo e($totalClasses); ?></div>
            </div>

            <?php if ($showBilling): ?>
            <div class="dashboard-card">
                <h3>Outstanding Payment</h3>
                <div class="number">RM<?php echo number_format((float)$outstandingPayment, 2); ?></div>
            </div>
            <?php endif; ?>

            <?php if ($showAttendance): ?>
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
            <?php endif; ?>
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

        <?php if ($showCredits): ?>
        <div class="content-card">
            <h2>My Class Credits</h2>
            <p class="muted-text">Each class you attend uses one credit. Unused credits carry forward.</p>

            <?php if ($hasNegativeCredit): ?>
                <p class="muted-text" style="color:#b00020;">
                    <strong>Some balances are negative</strong> — you've attended more sessions than
                    you've paid for. Please top up; the office will confirm the exact amount on your
                    next invoice.
                </p>
            <?php endif; ?>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Programme</th>
                        <th>Level</th>
                        <th>Branch</th>
                        <th>Status</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($creditBalances)): ?>
                        <tr>
                            <td data-label="" colspan="4">No credits yet.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($creditBalances as $cb): ?>
                        <?php
                        $bal   = (int)$cb['balance'];
                        $bkey  = (int)$cb['branch_id'] . '-' . (int)$cb['level_id'];
                        $owing = -$bal; // positive when in debt
                        $rowOwed = $creditOwed['owed_by_bucket'][$bkey] ?? null;
                        ?>
                        <tr>
                            <td data-label="Programme"><?php echo e($cb['programme_name']); ?></td>
                            <td data-label="Level"><?php echo e($cb['level_name']); ?></td>
                            <td data-label="Branch"><?php echo e($cb['branch_name']); ?></td>
                            <td data-label="Status">
                                <?php if ($bal < 0): ?>
                                    <strong style="color:#b00020;">🔴 <?php echo $owing; ?> class<?php echo $owing === 1 ? '' : 'es'; ?> owing</strong>
                                    <?php if ($rowOwed !== null): ?>
                                        <span class="muted-text">(≈ RM<?php echo number_format((float)$rowOwed, 2); ?>)</span>
                                    <?php endif; ?>
                                <?php elseif ($bal > 0): ?>
                                    ✅ <?php echo $bal; ?> class<?php echo $bal === 1 ? '' : 'es'; ?> left
                                <?php else: ?>
                                    <span class="muted-text">0 left</span>
                                <?php endif; ?>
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
        <?php endif; ?>

        <?php if ($showAttendance): ?>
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
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>