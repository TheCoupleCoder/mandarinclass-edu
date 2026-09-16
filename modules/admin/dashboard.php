<?php
$pageTitle = 'Admin Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — ensures is_online/subject/capacity exist
ensure_class_session_teacher_assignments_table($pdo);

$today = date('Y-m-d');
$todayDay = strtoupper(date('l'));

$isSuperAdmin    = current_user_role() === ROLE_SUPER_ADMIN;
$showStudents    = $isSuperAdmin || is_feature_enabled('module_students');
$showAttendance  = $isSuperAdmin || is_feature_enabled('module_attendance');
$showBilling     = $isSuperAdmin || is_feature_enabled('module_billing');

// Every figure and list on this dashboard is branch-scoped for a branch admin:
// the stat cards, today's and this week's boards, and recent payments. Head
// office (SUPER_ADMIN / ADMIN) sees the whole school, exactly as before.
$totalStudents = 0;
if ($showStudents) {
    $p = [];
    $st = $pdo->prepare("
        SELECT COUNT(*) AS total
        FROM students s
        WHERE s.status = 'ACTIVE'
        " . branch_scope_student_sql('s.id', $p) . "
    ");
    $st->execute($p);
    $totalStudents = $st->fetch()['total'] ?? 0;
}

$p = [];
$teacherScope = is_branch_scoped()
    ? " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE 1 = 1"
        . branch_scope_sql('branch_id', $p) . ") "
    : '';
$totalTeachersStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM teachers t
    WHERE t.status = 'ACTIVE'
    $teacherScope
");
$totalTeachersStmt->execute($p);
$totalTeachers = $totalTeachersStmt->fetch()['total'] ?? 0;

$p = [];
$activeClassesStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM classes c
    WHERE c.status = 'ACTIVE'
    " . branch_scope_sql('c.branch_id', $p) . "
");
$activeClassesStmt->execute($p);
$activeClasses = $activeClassesStmt->fetch()['total'] ?? 0;

$unpaidBilling = 0;
if ($showBilling) {
    $p = [];
    $st = $pdo->prepare("
        SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total
        FROM student_class_payments scp
        WHERE scp.payment_status IN ('UNPAID', 'PARTIAL')
        " . branch_scope_student_sql('scp.student_id', $p) . "
    ");
    $st->execute($p);
    $unpaidBilling = $st->fetch()['total'] ?? 0;
}

$todayParams = [];
$todaySessionsStmt = $pdo->prepare("
    SELECT
        cs.id AS class_session_id,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        c.branch_id,
        b.branch_name,
        u.full_name AS teacher_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE cs.day_of_week = :today_day
      AND cs.status = 'ACTIVE'
      AND c.status = 'ACTIVE'
      " . branch_scope_sql('c.branch_id', $todayParams) . "
    ORDER BY cs.start_time ASC
    LIMIT 8
");
$todaySessionsStmt->execute(['today_day' => $todayDay] + $todayParams);
$todaySessions = $todaySessionsStmt->fetchAll();

// Per-date "actually coming" counts (roster adjusted by that date's booking
// overrides) rather than a static count of everyone ever enrolled in the class.
$todayCounts = get_session_date_student_counts($pdo, array_map(fn($s) => [
    'class_session_id' => (int)$s['class_session_id'],
    'class_id'          => (int)$s['class_id'],
    'date'              => $today,
], $todaySessions));
foreach ($todaySessions as &$s) {
    $s['student_count'] = $todayCounts[$s['class_session_id'] . '|' . $today] ?? 0;
}
unset($s);

// Who's actually confirmed to teach each session shown today (a takeover may
// differ from the class's default teacher) — batched into one query.
$todayOccTeachers = get_session_teachers_for_range(
    $pdo,
    array_column($todaySessions, 'class_session_id'),
    $today,
    $today
);

// For the "Assign teacher" popup's search list — client-side filtered by branch.
$assignableTeachers = $showAttendance ? active_teachers_with_branches($pdo) : [];

// All active class sessions scheduled this week, grouped by weekday.
$weekDays = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$weekParams = [];
$weekSessionsStmt = $pdo->prepare("
    SELECT
        cs.id AS class_session_id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        c.is_online,
        c.branch_id,
        b.branch_name,
        u.full_name AS teacher_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE cs.status = 'ACTIVE'
      AND c.status = 'ACTIVE'
      " . branch_scope_sql('c.branch_id', $weekParams) . "
    ORDER BY cs.start_time ASC
");
$weekSessionsStmt->execute($weekParams);
$weekRows = $weekSessionsStmt->fetchAll();

// Each row's real calendar date within the current week, then batched
// per-date "actually coming" counts (see todayCounts above for why).
foreach ($weekRows as &$weekRow) {
    $weekRow['session_date'] = getSessionDateForSelectedWeek($today, $weekRow['day_of_week']);
}
unset($weekRow);

$weekCounts = get_session_date_student_counts($pdo, array_map(fn($s) => [
    'class_session_id' => (int)$s['class_session_id'],
    'class_id'          => (int)$s['class_id'],
    'date'              => $s['session_date'],
], $weekRows));
foreach ($weekRows as &$weekRow) {
    $weekRow['student_count'] = $weekCounts[$weekRow['class_session_id'] . '|' . $weekRow['session_date']] ?? 0;
}
unset($weekRow);

// Grouped by branch first, then by weekday within each branch — branches are
// kept in a separate row of their own so classes from different branches never
// mix in the same kanban board.
$weekByBranch = [];
foreach ($weekRows as $weekRow) {
    $bid = (int)$weekRow['branch_id'];
    if (!isset($weekByBranch[$bid])) {
        $weekByBranch[$bid] = [
            'branch_name' => $weekRow['branch_name'],
            'days'        => array_fill_keys($weekDays, []),
            'count'       => 0,
        ];
    }
    if (isset($weekByBranch[$bid]['days'][$weekRow['day_of_week']])) {
        $weekByBranch[$bid]['days'][$weekRow['day_of_week']][] = $weekRow;
        $weekByBranch[$bid]['count']++;
    }
}
uasort($weekByBranch, fn($a, $b) => strcasecmp($a['branch_name'], $b['branch_name']));

$weekSessionCount = count($weekRows);
$cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];

// Same takeover lookup, batched across every occurrence date in the current week.
$weekStart = getSessionDateForSelectedWeek($today, 'MONDAY');
$weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));
$weekOccTeachers = get_session_teachers_for_range(
    $pdo,
    array_column($weekRows, 'class_session_id'),
    $weekStart,
    $weekEnd
);

$recentPayments = [];
if ($showBilling) {
    ensure_package_billing_columns($pdo); // DDL — package/fee columns, needed by billing_item_*()

    // LEFT JOIN (via billing_item_joins()) — an INNER JOIN on classes would
    // silently drop every package sale, one-time fee, and deposit
    // charge/return, since those transactions have class_id = NULL. Same bug
    // class as the transaction report.
    $recentParams = [];
    $recentPaymentsStmt = $pdo->prepare("
        SELECT
            pt.payment_date,
            pt.amount,
            pt.payment_method,
            pt.reference_no,
            u.full_name AS student_name,
            s.student_code,
            scp.package_id,
            scp.item_label,
            " . billing_item_columns() . "
        FROM payment_transactions pt
        INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
        INNER JOIN students s ON scp.student_id = s.id
        INNER JOIN users u ON s.user_id = u.id
        " . billing_item_joins() . "
        WHERE 1 = 1
        " . branch_scope_student_sql('scp.student_id', $recentParams) . "
        ORDER BY pt.payment_date DESC, pt.id DESC
        LIMIT 8
    ");
    $recentPaymentsStmt->execute($recentParams);
    $recentPayments = $recentPaymentsStmt->fetchAll();
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Admin Dashboard</h1>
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

        <style>
            /* Branch tabs for "This Week's Classes" — segmented pill control, one board shown at a time. */
            .branch-tabs {
                display: flex; gap: 4px; flex-wrap: wrap;
                background: var(--card-bg, #fffaf5);
                border: 1px solid var(--border-light, #e8ddd3);
                border-radius: 14px;
                padding: 5px;
                margin-bottom: 18px;
            }
            .branch-tab {
                display: inline-flex; align-items: center; gap: 8px;
                background: transparent; border: none; border-radius: 10px;
                padding: 9px 16px; cursor: pointer; white-space: nowrap;
                font-family: 'Inter', Arial, sans-serif; font-size: 13.5px; font-weight: 600;
                color: var(--text-muted, #6d584a);
                transition: background .18s ease, color .18s ease, box-shadow .18s ease;
            }
            .branch-tab:hover { background: rgba(139, 69, 30, .08); color: var(--primary-dark, #6e3415); }
            .branch-tab.active {
                background: linear-gradient(180deg, #9c5226 0%, var(--primary-dark) 100%);
                color: #fff;
                box-shadow: 0 3px 10px rgba(139, 69, 30, .3);
            }
            .branch-tab-count {
                font-family: 'Inter', Arial, sans-serif;
                font-size: 11px; font-weight: 700; min-width: 20px; text-align: center;
                background: rgba(139, 69, 30, .12); color: var(--primary-dark, #6e3415);
                padding: 2px 8px; border-radius: 999px;
            }
            .branch-tab.active .branch-tab-count { background: rgba(255, 255, 255, .25); color: #fff; }
            .branch-tab-panel { display: none; }
            .branch-tab-panel.active { display: block; animation: branchTabFade .18s ease; }
            @keyframes branchTabFade {
                from { opacity: 0; transform: translateY(3px); }
                to   { opacity: 1; transform: none; }
            }
        </style>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>This Week's Classes</h2>
                    <p class="muted-text">All active classes scheduled this week, grouped by branch and day.</p>
                </div>

                <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php" class="primary-btn">
                    Manage Classes
                </a>
            </div>

            <?php if ($weekSessionCount === 0): ?>
                <div class="kanban-empty">No active classes scheduled this week.</div>
            <?php else: ?>
                <div class="branch-tabs" role="tablist">
                    <?php $branchTabIndex = 0; ?>
                    <?php foreach ($weekByBranch as $branchData): ?>
                    <button type="button" role="tab" class="branch-tab<?php echo $branchTabIndex === 0 ? ' active' : ''; ?>" data-branch-tab="<?php echo $branchTabIndex; ?>">
                        <?php echo e($branchData['branch_name']); ?>
                        <span class="branch-tab-count"><?php echo $branchData['count']; ?></span>
                    </button>
                    <?php $branchTabIndex++; ?>
                    <?php endforeach; ?>
                </div>

                <div class="branch-tab-panels">
                    <?php $branchTabIndex = 0; ?>
                    <?php foreach ($weekByBranch as $branchData): ?>
                    <div class="branch-tab-panel<?php echo $branchTabIndex === 0 ? ' active' : ''; ?>" data-branch-panel="<?php echo $branchTabIndex; ?>">
                        <?php $activeWeekDays = array_filter($branchData['days'], fn($s) => !empty($s)); ?>
                        <div class="kanban-board">
                            <?php foreach ($activeWeekDays as $weekDay => $sessions): ?>
                            <div class="kanban-col">
                                <div class="kanban-col-header">
                                    <span class="kanban-col-title"><?php echo ucfirst(strtolower($weekDay)); ?></span>
                                    <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                                </div>

                                <?php foreach ($sessions as $s): ?>
                                <?php
                                    $accentColor = $cardColors[$s['class_id'] % count($cardColors)];
                                    $occDate = getSessionDateForSelectedWeek($today, $weekDay);
                                    $occTeacherName = $weekOccTeachers[$s['class_session_id'] . '|' . $occDate]['full_name'] ?? null;
                                ?>
                                <?php $weekTeacherLabel = $occTeacherName ?? ($s['teacher_name'] ?? ''); ?>
                                <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                                    <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                                    <div class="kanban-card-code">
                                        <?php echo e($s['class_code']); ?><?php echo !empty($s['is_online']) ? ' · Online' : ''; ?>
                                    </div>
                                    <div class="kanban-card-meta" data-teacher-key="<?php echo (int)$s['class_session_id']; ?>|<?php echo e($occDate); ?>">
                                        <?php if ($occTeacherName): ?>
                                            <?php echo e($occTeacherName); ?>
                                        <?php elseif (!empty($s['teacher_name'])): ?>
                                            <?php echo e($s['teacher_name']); ?> <small class="muted-text">(default)</small>
                                        <?php else: ?>
                                            <span class="muted-text">Unassigned</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="kanban-card-footer">
                                        <span class="kanban-card-time">
                                            <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                        </span>
                                        <span class="kanban-card-students">
                                            <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                                        </span>
                                    </div>
                                    <button type="button" class="assign-teacher-btn take-over-btn"
                                            data-session-id="<?php echo (int)$s['class_session_id']; ?>"
                                            data-date="<?php echo e($occDate); ?>"
                                            data-class-name="<?php echo e($s['class_name']); ?>"
                                            data-class-code="<?php echo e($s['class_code']); ?>"
                                            data-branch-id="<?php echo (int)$s['branch_id']; ?>"
                                            data-branch-name="<?php echo e($s['branch_name']); ?>"
                                            data-time="<?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>"
                                            data-current-teacher="<?php echo e($weekTeacherLabel); ?>">
                                        Assign
                                    </button>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php $branchTabIndex++; ?>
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
                        <?php $occTeacherName = $todayOccTeachers[$session['class_session_id'] . '|' . $today]['full_name'] ?? null; ?>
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
                            <td data-label="Teacher" data-teacher-key="<?php echo (int)$session['class_session_id']; ?>|<?php echo e($today); ?>">
                                <?php if ($occTeacherName): ?>
                                    <?php echo e($occTeacherName); ?>
                                <?php elseif (!empty($session['teacher_name'])): ?>
                                    <?php echo e($session['teacher_name']); ?> <small class="muted-text">(default)</small>
                                <?php else: ?>
                                    <span class="muted-text">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Students"><?php echo e($session['student_count']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">View Attendance</a>
                                    |
                                    <button type="button" class="btn-link assign-teacher-btn"
                                            data-session-id="<?php echo (int)$session['class_session_id']; ?>"
                                            data-date="<?php echo e($today); ?>"
                                            data-class-name="<?php echo e($session['class_name']); ?>"
                                            data-class-code="<?php echo e($session['class_code']); ?>"
                                            data-branch-id="<?php echo (int)$session['branch_id']; ?>"
                                            data-branch-name="<?php echo e($session['branch_name']); ?>"
                                            data-time="<?php echo e(substr($session['start_time'], 0, 5)); ?> – <?php echo e(substr($session['end_time'], 0, 5)); ?>"
                                            data-current-teacher="<?php echo e($occTeacherName ?? ($session['teacher_name'] ?? '')); ?>">
                                        Assign
                                    </button>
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
                        <th>Billed Item</th>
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
                            <td data-label="Date" style="white-space:nowrap;"><?php echo e(format_datetime_smart($payment['payment_date'])); ?></td>
                            <td data-label="Student">
                                <?php echo e($payment['student_name']); ?><br>
                                <small><?php echo e($payment['student_code']); ?></small>
                            </td>
                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($payment)); ?>
                                <?php if (empty($payment['package_id']) && !empty($payment['class_code'])): ?>
                                    <br><small><?php echo e($payment['class_code']); ?></small>
                                <?php endif; ?>
                            </td>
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

<?php if ($showAttendance): ?>
<div id="assignTeacherOverlay" class="assign-modal-overlay" hidden>
    <div class="assign-modal" role="dialog" aria-modal="true" aria-labelledby="assignModalTitle">
        <div class="assign-modal-header">
            <h3 id="assignModalTitle">Assign Teacher</h3>
            <button type="button" class="assign-modal-close" id="assignModalClose" aria-label="Close">&times;</button>
        </div>
        <div class="assign-modal-body">
            <div class="assign-modal-class-info">
                <div class="assign-modal-class-name" id="assignClassName"></div>
                <div class="assign-modal-class-meta" id="assignClassMeta"></div>
                <div class="assign-modal-current" id="assignCurrentTeacher"></div>
            </div>
            <input type="text" id="assignTeacherSearch" class="filter-input" placeholder="Search teacher by name…" autocomplete="off">
            <div id="assignTeacherResults" class="assign-teacher-results"></div>
            <div id="assignModalStatus" class="muted-text" style="min-height:18px;margin-top:8px;"></div>
        </div>
    </div>
</div>

<style>
    .assign-modal-overlay {
        position: fixed; inset: 0; background: rgba(20,12,6,.5);
        display: flex; align-items: center; justify-content: center;
        z-index: 1000; padding: 16px;
    }
    .assign-modal-overlay[hidden] { display: none; }
    .assign-modal {
        background: var(--bg-card, #fff); border-radius: 14px; width: 100%; max-width: 420px;
        max-height: 85vh; display: flex; flex-direction: column;
        box-shadow: 0 12px 40px rgba(0,0,0,.25);
    }
    .assign-modal-header {
        display: flex; align-items: center; justify-content: space-between;
        padding: 16px 18px; border-bottom: 1px solid var(--border-light, #eee);
    }
    .assign-modal-header h3 { margin: 0; font-size: 16px; }
    .assign-modal-close {
        background: none; border: none; font-size: 22px; line-height: 1; cursor: pointer;
        color: var(--text-muted, #888); padding: 0 4px;
    }
    .assign-modal-body { padding: 16px 18px; overflow-y: auto; }
    .assign-modal-class-info { margin-bottom: 12px; }
    .assign-modal-class-name { font-weight: 700; font-size: 15px; }
    .assign-modal-class-meta { font-size: 13px; color: var(--text-muted, #888); margin-top: 2px; }
    .assign-modal-current { font-size: 13px; margin-top: 6px; }
    .assign-teacher-results {
        margin-top: 8px; max-height: 240px; overflow-y: auto;
        border: 1px solid var(--border-light, #eee); border-radius: 8px;
    }
    .assign-teacher-option {
        display: flex; align-items: center; justify-content: space-between; gap: 8px;
        width: 100%; text-align: left; background: none; border: none; cursor: pointer;
        padding: 10px 12px; font-size: 14px; border-bottom: 1px solid var(--border-light, #f0f0f0);
    }
    .assign-teacher-option:last-child { border-bottom: none; }
    .assign-teacher-option:hover { background: #fdf3ea; }
    .assign-teacher-option.is-current { font-weight: 700; color: #8b451e; }
    .assign-teacher-empty { padding: 14px 12px; font-size: 13px; color: var(--text-muted, #888); }

    /* Assign button — same look as the teacher-portal "Take Over" button. */
    .take-over-btn {
        display:inline-flex; align-items:center; gap:6px;
        background:linear-gradient(180deg, #37a373 0%, #1f7a52 100%);
        color:#fff; border:none;
        padding:10px 20px; border-radius:10px; font-weight:700; font-size:13px;
        letter-spacing:.2px; cursor:pointer; white-space:nowrap;
        box-shadow:0 3px 10px rgba(31,122,82,.32);
        transition:all .18s ease;
    }
    .take-over-btn:hover {
        background:linear-gradient(180deg, #2c8b63 0%, #14563a 100%);
        transform:translateY(-1px);
        box-shadow:0 5px 14px rgba(20,86,58,.4);
    }
    .take-over-btn:active { transform:translateY(0); box-shadow:0 2px 6px rgba(20,86,58,.35); }
    .take-over-btn:disabled { opacity:.6; cursor:default; transform:none; box-shadow:none; }
    .kanban-card .take-over-btn { width:100%; justify-content:center; margin-top:10px; }
</style>

<script>
(function () {
    var tabs = document.querySelectorAll('.branch-tabs .branch-tab');
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('active'); });
            document.querySelectorAll('.branch-tab-panels .branch-tab-panel').forEach(function (p) { p.classList.remove('active'); });
            tab.classList.add('active');
            var panel = document.querySelector('.branch-tab-panels .branch-tab-panel[data-branch-panel="' + tab.getAttribute('data-branch-tab') + '"]');
            if (panel) { panel.classList.add('active'); }
        });
    });
})();
</script>

<script>
(function () {
    var ALL_TEACHERS = <?php echo json_encode(array_map(function ($t) {
        $branchIds = array_values(array_filter(array_map('intval', explode(',', (string)($t['branch_ids'] ?? '')))));
        return ['id' => (int)$t['id'], 'name' => $t['full_name'], 'branchIds' => $branchIds];
    }, $assignableTeachers)); ?>;
    var CSRF_TOKEN = <?php echo json_encode(csrf_token()); ?>;
    var BASE_URL_JS = <?php echo json_encode(BASE_URL); ?>;

    var overlay      = document.getElementById('assignTeacherOverlay');
    var closeBtn     = document.getElementById('assignModalClose');
    var searchInput  = document.getElementById('assignTeacherSearch');
    var resultsEl    = document.getElementById('assignTeacherResults');
    var statusEl     = document.getElementById('assignModalStatus');
    var classNameEl  = document.getElementById('assignClassName');
    var classMetaEl  = document.getElementById('assignClassMeta');
    var currentEl    = document.getElementById('assignCurrentTeacher');

    var activeBtn = null;
    var candidateTeachers = [];

    function renderResults(filter) {
        var q = (filter || '').trim().toLowerCase();
        var matches = candidateTeachers.filter(function (t) {
            return q === '' || t.name.toLowerCase().indexOf(q) !== -1;
        });
        resultsEl.innerHTML = '';
        if (matches.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'assign-teacher-empty';
            empty.textContent = 'No teachers found.';
            resultsEl.appendChild(empty);
            return;
        }
        matches.forEach(function (t) {
            var opt = document.createElement('button');
            opt.type = 'button';
            opt.className = 'assign-teacher-option' + (activeBtn && activeBtn.dataset.currentTeacher === t.name ? ' is-current' : '');
            opt.textContent = t.name;
            opt.addEventListener('click', function () { assignTeacher(t.id, t.name); });
            resultsEl.appendChild(opt);
        });
    }

    function openModal(btn) {
        activeBtn = btn;
        var branchId = parseInt(btn.dataset.branchId, 10);
        candidateTeachers = ALL_TEACHERS.filter(function (t) { return t.branchIds.indexOf(branchId) !== -1; });
        var fallbackNotice = '';
        if (candidateTeachers.length === 0) {
            candidateTeachers = ALL_TEACHERS;
            fallbackNotice = ' — no teachers assigned to this branch, showing all active teachers.';
        }

        classNameEl.textContent = btn.dataset.className + ' (' + btn.dataset.classCode + ')';
        classMetaEl.textContent = btn.dataset.branchName + ' · ' + btn.dataset.time + ' · ' + btn.dataset.date + fallbackNotice;
        currentEl.textContent = 'Currently: ' + (btn.dataset.currentTeacher || 'Unassigned');
        statusEl.textContent = '';
        searchInput.value = '';
        renderResults('');

        overlay.hidden = false;
        setTimeout(function () { searchInput.focus(); }, 0);
    }

    function closeModal() {
        overlay.hidden = true;
        activeBtn = null;
    }

    function assignTeacher(teacherId, teacherName) {
        if (!activeBtn) { return; }
        statusEl.textContent = 'Saving…';
        var body = new FormData();
        body.append('csrf_token', CSRF_TOKEN);
        body.append('class_session_id', activeBtn.dataset.sessionId);
        body.append('date', activeBtn.dataset.date);
        body.append('teacher_id', teacherId);

        fetch(BASE_URL_JS + '/modules/admin/attendance/set-teacher.php', {
            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
        })
            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
            .then(function (d) {
                if (d && d.ok) {
                    var name = d.teacher_name || teacherName;
                    var key  = activeBtn.dataset.sessionId + '|' + activeBtn.dataset.date;
                    document.querySelectorAll('[data-teacher-key="' + key + '"]').forEach(function (el) {
                        el.textContent = name;
                    });
                    document.querySelectorAll(
                        '.assign-teacher-btn[data-session-id="' + activeBtn.dataset.sessionId + '"][data-date="' + activeBtn.dataset.date + '"]'
                    ).forEach(function (b) { b.dataset.currentTeacher = name; });
                    statusEl.textContent = 'Saved.';
                    setTimeout(closeModal, 500);
                } else {
                    statusEl.textContent = (d && d.error) || 'Could not save.';
                }
            })
            .catch(function () {
                statusEl.textContent = 'Network error.';
            });
    }

    document.querySelectorAll('.assign-teacher-btn').forEach(function (btn) {
        btn.addEventListener('click', function () { openModal(btn); });
    });

    searchInput.addEventListener('input', function () { renderResults(searchInput.value); });
    closeBtn.addEventListener('click', closeModal);
    overlay.addEventListener('click', function (e) { if (e.target === overlay) { closeModal(); } });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && !overlay.hidden) { closeModal(); }
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>