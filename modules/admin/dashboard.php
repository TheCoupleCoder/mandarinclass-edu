<?php
/**
 * Admin "Today" (portal redesign) — one "To do" list of everything waiting for
 * the office, each with a count and the button that deals with it, plus the
 * headline totals, today's classes and the latest payments.
 *
 * Everything is branch-scoped for a branch admin, exactly as before.
 */
$pageTitle = 'Today';

require_once __DIR__ . '/../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}

require_once __DIR__ . '/../../config/database.php';
$pdo = (new Database())->connect();

ensure_online_class_columns($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_bookings_table($pdo);

$isSuperAdmin   = current_user_role() === ROLE_SUPER_ADMIN;
$showStudents   = $isSuperAdmin || (is_feature_enabled('module_students') && can('view', 'module_students'));
$showAttendance = $isSuperAdmin || (is_feature_enabled('module_attendance') && can('view', 'module_attendance'));
$showBilling    = $isSuperAdmin || (is_feature_enabled('module_billing') && can('view', 'module_billing'));

$today   = app_today();
$nowTs   = app_now();
$nowTime = date('H:i:s', $nowTs);
$scopeBranchIds = is_branch_scoped() ? current_branch_ids() : null;
// One branch: filter in SQL. Several: fetch all, narrowed with $scopeBranchIds.
$scopeBranchId  = is_branch_scoped() ? (count($scopeBranchIds) === 1 ? $scopeBranchIds[0] : (count($scopeBranchIds) ? null : 0)) : null;

$scopedStudentIds = null; // null = every student
if (is_branch_scoped()) {
    $p = [];
    $q = $pdo->prepare("SELECT s.id FROM students s WHERE 1 = 1" . branch_scope_student_sql('s.id', $p));
    $q->execute($p);
    $scopedStudentIds = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}

/* ---------- To do ---------- */
$todo = [];

if ($showStudents) {
    $p = [];
    $q = $pdo->prepare("SELECT COUNT(*) AS n, MIN(paid_at) AS oldest FROM enrolment_submissions WHERE status IN ('PAID', 'AMEND')" . branch_scope_sql('branch_id', $p));
    $q->execute($p);
    $r = $q->fetch();
    $todo['reg'] = ['n' => (int)$r['n'], 'oldest' => $r['oldest']];
}
if ($showBilling) {
    ensure_payment_proofs_table($pdo);
    $p = [];
    $q = $pdo->prepare("SELECT COUNT(*) FROM payment_proofs pp WHERE pp.status = 'PENDING'" . branch_scope_student_sql('pp.student_id', $p));
    $q->execute($p);
    $todo['proof'] = (int)$q->fetchColumn();
}

$gaps = [];
$branchTeachers = [];
if ($showAttendance) {
    foreach (teaching_occurrences($pdo, $today, date('Y-m-d', strtotime($today . ' +6 days')), $scopeBranchIds) as $o) {
        if ($o['teacher_id'] !== null) {
            continue;
        }
        if ($o['date'] === $today && $o['end_time'] <= $nowTime) {
            continue;
        }
        $gaps[] = $o;
    }
    $gapCounts = occurrence_student_counts($pdo, $gaps);
    foreach ($gaps as &$g) {
        $g['students'] = $gapCounts[$g['class_session_id'] . '|' . $g['date']] ?? 0;
        $bid = (int)$g['branch_id'];
        if (!isset($branchTeachers[$bid])) {
            $branchTeachers[$bid] = teachers_for_branch($pdo, $bid);
        }
    }
    unset($g);

    $missing = get_missing_attendance($pdo, date('Y-m-d', strtotime($today . ' -6 days')), $today, $scopeBranchId);
    $missingSessions = [];
    foreach ($missing as $m) {
        if ($scopeBranchIds !== null && !in_array((int)$m['branch_id'], $scopeBranchIds, true)) {
            continue;
        }
        $missingSessions[$m['class_session_id'] . '|' . $m['session_date']] = true;
    }
    $todo['unmarked'] = count($missingSessions);
}

if ($showStudents) {
    $owed = credit_owed_by_student($pdo);
    if ($scopedStudentIds !== null) {
        $owed = array_intersect_key($owed, array_flip($scopedStudentIds));
    }
    $todo['owe'] = ['n' => count($owed), 'rm' => array_sum(array_column($owed, 'owed'))];

    ensure_deposits_schema($pdo);
    $p = [];
    $q = $pdo->prepare("
        SELECT d.id, d.amount, u.full_name, s.id AS student_id
        FROM student_deposits d
        JOIN students s ON s.id = d.student_id JOIN users u ON u.id = s.user_id
        WHERE d.status = 'HELD' AND s.status <> 'ACTIVE'" . branch_scope_student_sql('s.id', $p) . "
        ORDER BY u.full_name
    ");
    $q->execute($p);
    $todo['deposits'] = $q->fetchAll();
}

$todoTotal = (int)(($todo['reg']['n'] ?? 0) > 0) + (int)(($todo['proof'] ?? 0) > 0) + (int)(count($gaps) > 0)
    + (int)(($todo['unmarked'] ?? 0) > 0) + (int)(($todo['owe']['n'] ?? 0) > 0) + (int)(!empty($todo['deposits']));

/* ---------- Totals ---------- */
$p = [];
$q = $pdo->prepare("SELECT COUNT(*) FROM students s WHERE s.status = 'ACTIVE'" . branch_scope_student_sql('s.id', $p));
$q->execute($p);
$totalStudents = (int)$q->fetchColumn();

$p = [];
$q = $pdo->prepare("SELECT COUNT(*) FROM classes c WHERE c.status = 'ACTIVE'" . branch_scope_sql('c.branch_id', $p));
$q->execute($p);
$activeClasses = (int)$q->fetchColumn();

$collectedMonth = 0.0;
$unpaidBilling = 0.0;
if ($showBilling) {
    $p = [];
    $q = $pdo->prepare("
        SELECT COALESCE(SUM(pt.amount), 0) FROM payment_transactions pt
        JOIN student_class_payments scp ON scp.id = pt.student_class_payment_id
        WHERE pt.payment_date >= :ms AND pt.payment_date < DATE_ADD(:me, INTERVAL 1 DAY)" . branch_scope_student_sql('scp.student_id', $p));
    $q->execute(array_merge($p, ['ms' => date('Y-m-01', $nowTs), 'me' => $today]));
    $collectedMonth = (float)$q->fetchColumn();

    $p = [];
    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_due - amount_paid), 0) FROM student_class_payments scp
        WHERE scp.payment_status IN ('UNPAID', 'PARTIAL')" . branch_scope_student_sql('scp.student_id', $p));
    $q->execute($p);
    $unpaidBilling = (float)$q->fetchColumn();
}

/* ---------- Today's classes ---------- */
$todayOcc = $showAttendance ? teaching_occurrences($pdo, $today, $today, $scopeBranchIds) : [];
$todayCounts = occurrence_student_counts($pdo, $todayOcc);
$todayMarked = [];
if ($todayOcc) {
    $q = $pdo->prepare("SELECT class_session_id, COUNT(*) n FROM attendance WHERE DATE(attendance_date) = :d GROUP BY class_session_id");
    $q->execute(['d' => $today]);
    foreach ($q->fetchAll() as $r) {
        $todayMarked[(int)$r['class_session_id']] = (int)$r['n'];
    }
}

/* ---------- Latest payments ---------- */
$recentPayments = [];
if ($showBilling) {
    ensure_package_billing_columns($pdo);
    $p = [];
    $q = $pdo->prepare("
        SELECT pt.payment_date, pt.amount, pt.payment_method, u.full_name AS student_name,
               scp.package_id, scp.item_label, " . billing_item_columns() . "
        FROM payment_transactions pt
        INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
        INNER JOIN students s ON scp.student_id = s.id
        INNER JOIN users u ON s.user_id = u.id
        " . billing_item_joins() . "
        WHERE 1 = 1" . branch_scope_student_sql('scp.student_id', $p) . "
        ORDER BY pt.payment_date DESC, pt.id DESC
        LIMIT 5
    ");
    $q->execute($p);
    $recentPayments = $q->fetchAll();
}

$methodLabel = static fn(?string $m): string => ucwords(strtolower(str_replace('_', ' ', (string)$m)));
$rm = static fn(float $v): string => 'RM ' . number_format($v, 2);
$hour = (int)date('G', $nowTs);
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = trim(explode(' ', (string)($_SESSION['full_name'] ?? ''))[0] ?? '');

// Branch admins get the simplified Home: big task buttons + only what needs them.
$simpleHome = current_user_role() === ROLE_BRANCH_ADMIN;

// The "assign a teacher" list, shared by both versions of the page.
$renderGapPanel = static function () use ($gaps, $today, $branchTeachers): void {
    $n = count($gaps);
    foreach (array_slice($gaps, 0, 12) as $g):
        $days = (int)round((strtotime($g['date']) - strtotime($today)) / 86400);
        $when = $days === 0 ? 'Today' : ($days === 1 ? 'Tomorrow' : 'In ' . $days . ' days');
    ?>
        <div class="rd-sub-row js-gap" data-session="<?php echo (int)$g['class_session_id']; ?>" data-date="<?php echo e($g['date']); ?>">
            <div class="rd-grow" style="flex:1 1 240px;">
                <div style="font-weight:600;color:var(--text-main);"><?php echo e($g['class_name']); ?> <span class="rd-tag <?php echo $days <= 1 ? 'rd-tag-bad' : 'rd-tag-neutral'; ?>"><?php echo $when; ?></span></div>
                <div class="rd-muted rd-small"><?php echo e(date('D j M', strtotime($g['date']))); ?> · <?php echo e(fmt_time12($g['start_time'])); ?> – <?php echo e(fmt_time12($g['end_time'])); ?> · <?php echo e(!empty($g['is_online']) ? 'Online' : $g['branch_name']); ?> · <?php echo e(n_students((int)$g['students'])); ?></div>
            </div>
            <div class="rd-row js-gap-ctl">
                <label class="rd-sr" for="gs<?php echo (int)$g['class_session_id'] . $g['date']; ?>">Teacher</label>
                <select id="gs<?php echo (int)$g['class_session_id'] . $g['date']; ?>" class="rd-input js-gap-sel" style="width:auto;min-width:170px;">
                    <option value="">Choose teacher…</option>
                    <?php foreach ($branchTeachers[(int)$g['branch_id']] ?? [] as $t): ?><option value="<?php echo (int)$t['id']; ?>"><?php echo e($t['full_name']); ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="rd-btn rd-btn-primary js-gap-go" disabled>Assign</button>
            </div>
        </div>
    <?php endforeach;
    if ($n > 12): ?><div class="rd-sub-row"><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">See all <?php echo $n; ?> on the Classes &amp; attendance board →</a></div><?php endif;
};

require_once __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-content">
<?php if ($simpleHome):
    $u = BASE_URL . '/modules/admin/';
    $nGaps = count($gaps);
    $nToday = count($todayOcc);
    $needs = [];  // [title, detail, button label, href|null (null = gap panel), tone]
    $clear = [];
    if (isset($todo['reg'])) {
        $n = $todo['reg']['n'];
        if ($n) { $needs[] = [$n === 1 ? '1 online registration to review' : $n . ' online registrations to review', 'paid on the website', 'Review', $u . 'enrolments/index.php']; } else { $clear[] = 'registrations'; }
    }
    if (isset($todo['proof'])) {
        $n = $todo['proof'];
        if ($n) { $needs[] = [$n === 1 ? '1 payment receipt to check' : $n . ' payment receipts to check', 'uploaded by students', 'Check', $u . 'billing/index.php?tab=check']; } else { $clear[] = 'receipts'; }
    }
    if ($showAttendance) {
        if ($nGaps) { $needs[] = [$nGaps === 1 ? '1 class has no teacher' : $nGaps . ' classes have no teacher', 'next 7 days', 'Assign', null]; } else { $clear[] = 'teachers'; }
        $n = $todo['unmarked'] ?? 0;
        if ($n) { $needs[] = [$n === 1 ? '1 class with attendance not finished' : $n . ' classes with attendance not finished', 'last 7 days', 'See which', $u . 'reports/attendance-report.php#missing-attendance']; } else { $clear[] = 'attendance'; }
    }
    if (isset($todo['owe'])) {
        $n = $todo['owe']['n'];
        if ($n) { $needs[] = [($n === 1 ? '1 student owes ' : $n . ' students owe ') . $rm($todo['owe']['rm']), 'came to more classes than paid', 'See who', $u . 'students/index.php?quick=owes']; } else { $clear[] = 'credits'; }
    }
    if ($showBilling && !empty($todo['deposits'])) {
        $n = count($todo['deposits']);
        $needs[] = [$n === 1 ? '1 deposit to return' : $n . ' deposits to return', 'student no longer active', 'Return', $u . 'billing/return-deposit.php'];
    }
    // Only to-dos whose page their role can open (roles & permissions).
    $needs = array_values(array_filter($needs, fn($nd) => $nd[3] === null || can_open($nd[3])));
    $clearText = $clear ? ucfirst(implode(', ', array_slice($clear, 0, -1)) . (count($clear) > 1 ? ' and ' : '') . end($clear)) . (count($clear) > 1 ? ' are' : ' is') . ' all up to date.' : '';
    $branchLabel = current_branch_name() ?? 'Your branch';
?>
    <div class="topbar">
        <h1><?php echo e($greeting . ($firstName !== '' ? ', ' . $firstName : '')); ?></h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile">Welcome, <?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>

    <div class="page-content rd-stack ba-home">
        <?php flash_render(); ?>
        <div class="rd-muted"><?php echo e(date('l, j F', $nowTs)); ?> · <?php echo e($branchLabel); ?></div>

        <?php if ($showStudents): ?>
        <form class="ba-search" method="get" action="<?php echo $u; ?>students/index.php" role="search">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
            <label class="rd-sr" for="baFind">Find a student</label>
            <input id="baFind" type="search" name="search" placeholder="Find a student — name, code or phone" autocomplete="off">
            <button type="submit" class="rd-btn rd-btn-primary">Find</button>
        </form>
        <?php endif; ?>

        <div class="ba-tasks">
            <?php if ($showBilling && can('create', 'module_billing')): ?>
            <a class="ba-task ba-task-main" href="<?php echo $u; ?>billing/sell-package.php">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/></svg>
                <span><b>Take payment</b><small>Package or credits</small></span>
            </a>
            <?php endif; ?>
            <?php if ($showStudents && can('create', 'module_students')): ?>
            <a class="ba-task" href="<?php echo $u; ?>students/new.php">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6M19 8v6M16 11h6"/></svg>
                <span><b>New student</b><small>Walk-in, one form</small></span>
            </a>
            <?php endif; ?>
            <?php if ($showAttendance): ?>
            <a class="ba-task" href="<?php echo $u; ?>attendance/index.php">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="4" y="4" width="16" height="17" rx="2"/><path d="M8 2v4M16 2v4M8 13l3 3 5-6"/></svg>
                <span><b>Attendance</b><small><?php echo $nToday ? ($nToday === 1 ? '1 class today' : $nToday . ' classes today') : 'No classes today'; ?></small></span>
            </a>
            <a class="ba-task" href="<?php echo $u; ?>attendance/index.php?need=1<?php echo $nGaps ? '&amp;date=' . e(min(array_column($gaps, 'date'))) : ''; ?>">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
                <span><b>Assign teachers</b><small class="<?php echo $nGaps ? 'ba-warn' : ''; ?>"><?php echo $nGaps ? ($nGaps === 1 ? '1 class needs one' : $nGaps . ' classes need one') : 'Every class covered'; ?></small></span>
            </a>
            <?php endif; ?>
            <?php if ($showBilling): ?>
            <a class="ba-task" href="<?php echo $u; ?>billing/index.php?tab=receipts">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6"/></svg>
                <span><b>Print receipt</b><small>Official receipt</small></span>
            </a>
            <?php endif; ?>
        </div>

        <section class="rd-card ba-needs" aria-labelledby="needsT">
            <h2 class="rd-h2" id="needsT">Needs you <?php if ($needs): ?><span class="ba-pill"><?php echo count($needs); ?></span><?php endif; ?></h2>
            <?php if (!$needs): ?>
                <div class="ba-ok">✓ Nothing waiting — everything is up to date.</div>
            <?php endif; ?>
            <?php foreach ($needs as $nd): ?>
                <div class="ba-need">
                    <span class="ba-need-t"><b><?php echo e($nd[0]); ?></b> <span class="rd-muted">· <?php echo e($nd[1]); ?></span></span>
                    <?php if ($nd[3] === null): ?>
                        <button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="gapPanel" aria-expanded="false">Assign</button>
                        <div class="rd-sub-panel" id="gapPanel" hidden><?php $renderGapPanel(); ?></div>
                    <?php else: ?>
                        <a class="rd-btn rd-btn-ghost" href="<?php echo e($nd[3]); ?>"><?php echo e($nd[2]); ?></a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($needs && $clearText !== ''): ?><div class="ba-ok">✓ <?php echo e($clearText); ?></div><?php endif; ?>
        </section>

        <div class="ba-chips">
            <a href="<?php echo $u; ?>students/index.php"><?php echo number_format($totalStudents); ?> active students</a>
            <?php if ($showBilling): ?>
                <a href="<?php echo $u; ?>billing/index.php?tab=receipts">Collected in <?php echo e(date('F', $nowTs)); ?> <b><?php echo e($rm($collectedMonth)); ?></b></a>
                <a href="<?php echo $u; ?>billing/index.php?tab=unpaid">Unpaid <b class="<?php echo $unpaidBilling > 0 ? 'ba-warn' : ''; ?>"><?php echo e($rm($unpaidBilling)); ?></b></a>
            <?php endif; ?>
        </div>
    </div>
<?php else: ?>
    <div class="topbar">
        <h1><?php echo e($greeting . ($firstName !== '' ? ', ' . $firstName : '')); ?></h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile">Welcome, <?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>

    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-muted"><?php echo e(date('l, j F', $nowTs)); ?> · <?php echo e(is_branch_scoped() ? (current_branch_name() ?? 'Your branch') : 'All branches'); ?></div>
            <div class="rd-row">
                <?php if ($showBilling && can('create', 'module_billing')): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php">Take payment</a><?php endif; ?>
                <?php if ($showStudents && can('create', 'module_students')): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/students/new.php">+ New student</a><?php endif; ?>
            </div>
        </div>

        <section class="rd-card" aria-labelledby="todoT">
            <div class="rd-row rd-between" style="align-items:baseline;">
                <h2 class="rd-h2" id="todoT">To do</h2>
                <span class="rd-muted"><?php echo $todoTotal === 0 ? 'Nothing waiting — all clear' : $todoTotal . ' thing' . ($todoTotal > 1 ? 's' : '') . ' need you today'; ?></span>
            </div>

            <?php if (isset($todo['reg'])): $n = $todo['reg']['n']; ?>
            <div class="rd-todo">
                <div class="rd-count <?php echo $n ? 'rd-count-warn' : 'rd-count-ok'; ?>"><?php echo $n ?: '✓'; ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo $n ? 'Online registrations waiting for review' : 'No registrations waiting'; ?></div>
                    <div class="rd-muted"><?php echo $n ? 'Paid and uploaded a receipt.' . ($todo['reg']['oldest'] ? ' Oldest: ' . e(format_datetime_smart($todo['reg']['oldest'])) . '.' : '') : 'New ones from the website appear here.'; ?></div></div>
                <?php if ($n): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/enrolments/index.php">Review</a><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (isset($todo['proof'])): $n = $todo['proof']; ?>
            <div class="rd-todo">
                <div class="rd-count <?php echo $n ? 'rd-count-warn' : 'rd-count-ok'; ?>"><?php echo $n ?: '✓'; ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo $n ? 'Payment receipts to check' : 'No receipts to check'; ?></div>
                    <div class="rd-muted">Students upload proof of a bank transfer from their portal.</div></div>
                <?php if ($n): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php?tab=check">Check</a><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($showAttendance): $n = count($gaps); ?>
            <div class="rd-todo">
                <div class="rd-count <?php echo $n ? 'rd-count-warn' : 'rd-count-ok'; ?>"><?php echo $n ?: '✓'; ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo $n ? ($n === 1 ? '1 class needs a teacher' : $n . ' classes need a teacher') : 'Every class this week has a teacher'; ?></div>
                    <div class="rd-muted">Next 7 days. Teachers can sign up themselves; assign one here if it's getting close.</div></div>
                <?php if ($n): ?><button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="gapPanel" aria-expanded="false">Assign</button><?php endif; ?>
                <?php if ($n): ?>
                <div class="rd-sub-panel" id="gapPanel" hidden>
                    <?php $renderGapPanel(); ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="rd-todo">
                <?php $n = $todo['unmarked'] ?? 0; ?>
                <div class="rd-count <?php echo $n ? 'rd-count-bad' : 'rd-count-ok'; ?>"><?php echo $n ?: '✓'; ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo $n ? 'Classes with attendance not finished' : 'All attendance is up to date'; ?></div>
                    <div class="rd-muted">Last 7 days. Students aren't charged credits until they're marked.</div></div>
                <?php if ($n): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/reports/attendance-report.php#missing-attendance">See which</a><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (isset($todo['owe'])): $n = $todo['owe']['n']; ?>
            <div class="rd-todo">
                <div class="rd-count <?php echo $n ? 'rd-count-bad' : 'rd-count-ok'; ?>"><?php echo $n ?: '✓'; ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo $n ? 'Students owe classes · ' . e($rm($todo['owe']['rm'])) : 'No student owes classes'; ?></div>
                    <div class="rd-muted">Attended more classes than they paid for (credits below zero).</div></div>
                <?php if ($n): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/students/index.php?quick=owes">See who</a><?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (!empty($todo['deposits']) && can_open('modules/admin/billing/return-deposit.php')): $d = $todo['deposits']; ?>
            <div class="rd-todo">
                <div class="rd-count rd-count-info"><?php echo count($d); ?></div>
                <div class="rd-grow"><div class="rd-title"><?php echo count($d) === 1 ? 'Deposit to return' : 'Deposits to return'; ?></div>
                    <div class="rd-muted"><?php echo count($d) === 1 ? e($d[0]['full_name']) . ' is no longer active. ' . e($rm((float)$d[0]['amount'])) . ' deposit still held.' : 'Students who are no longer active still have a deposit held.'; ?></div></div>
                <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/billing/return-deposit.php">Return deposit</a>
            </div>
            <?php endif; ?>
        </section>

        <div class="rd-tiles">
            <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="rd-tile"><div class="rd-muted">Active students</div><div class="rd-tile-v"><?php echo number_format($totalStudents); ?></div></a>
            <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php" class="rd-tile"><div class="rd-muted">Active classes</div><div class="rd-tile-v"><?php echo number_format($activeClasses); ?></div></a>
            <?php if ($showBilling): ?>
                <a href="<?php echo BASE_URL; ?>/modules/admin/billing/transactions.php" class="rd-tile"><div class="rd-muted">Collected in <?php echo e(date('F', $nowTs)); ?></div><div class="rd-tile-v"><?php echo e($rm($collectedMonth)); ?></div></a>
                <a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php?tab=unpaid" class="rd-tile <?php echo $unpaidBilling > 0 ? 'rd-tile-warn' : ''; ?>"><div class="rd-muted">Unpaid</div><div class="rd-tile-v"><?php echo e($rm($unpaidBilling)); ?></div></a>
            <?php endif; ?>
        </div>

        <?php if ($showAttendance): ?>
        <section class="rd-card" aria-labelledby="todayT">
            <div class="rd-row rd-between" style="align-items:baseline;">
                <h2 class="rd-h2" id="todayT">Today's classes</h2>
                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" style="font-size:14px;">Attendance board →</a>
            </div>
            <div class="rd-table-wrap" style="margin-top:10px;">
                <table class="rd-table" style="min-width:640px;">
                    <thead><tr><th>Time</th><th>Class</th><th>Where</th><th>Teacher</th><th>Attendance</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$todayOcc): ?><tr><td colspan="6" class="rd-muted">No classes today.</td></tr><?php endif; ?>
                    <?php foreach ($todayOcc as $o):
                        $booked = $todayCounts[$o['class_session_id'] . '|' . $today] ?? 0;
                        $mk = $todayMarked[(int)$o['class_session_id']] ?? 0;
                        $att = $booked === 0 ? ['No students', 'rd-tag-neutral'] : ($mk >= $booked ? ['Done · ' . $mk . '/' . $booked, 'rd-tag-ok'] : ($mk > 0 ? [$mk . ' of ' . $booked . ' marked', 'rd-tag-warn'] : ['Not yet', 'rd-tag-neutral']));
                    ?>
                        <tr>
                            <td style="font-weight:600;white-space:nowrap;"><?php echo e(fmt_time12($o['start_time'])); ?></td>
                            <td><?php echo e($o['class_name']); ?></td>
                            <td><?php echo e(!empty($o['is_online']) ? 'Online' : $o['branch_name']); ?></td>
                            <td><?php echo $o['teacher_name'] ? e($o['teacher_name']) : '<span class="rd-tag rd-tag-warn">No teacher</span>'; ?></td>
                            <td><span class="rd-tag <?php echo $att[1]; ?>"><?php echo e($att[0]); ?></span></td>
                            <td class="rd-r"><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo (int)$o['class_session_id']; ?>&date=<?php echo e($today); ?>">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($showBilling): ?>
        <section class="rd-card" aria-labelledby="payT">
            <div class="rd-row rd-between" style="align-items:baseline;">
                <h2 class="rd-h2" id="payT">Latest payments</h2>
                <a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php?tab=receipts" style="font-size:14px;">All payments →</a>
            </div>
            <div class="rd-table-wrap" style="margin-top:10px;">
                <table class="rd-table" style="min-width:600px;">
                    <thead><tr><th>Date</th><th>Student</th><th>For</th><th>Method</th><th class="rd-r">Amount</th></tr></thead>
                    <tbody>
                    <?php if (!$recentPayments): ?><tr><td colspan="5" class="rd-muted">No payments yet.</td></tr><?php endif; ?>
                    <?php foreach ($recentPayments as $pmt): ?>
                        <tr>
                            <td style="white-space:nowrap;"><?php echo e(date('j M', strtotime($pmt['payment_date']))); ?></td>
                            <td><?php echo e($pmt['student_name']); ?></td>
                            <td><?php echo e(billing_item_label($pmt)); ?></td>
                            <td><?php echo e($methodLabel($pmt['payment_method'])); ?></td>
                            <td class="rd-r" style="font-weight:600;"><?php echo e($rm((float)$pmt['amount'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($isSuperAdmin): ?>
        <section class="rd-card" aria-labelledby="loginAsT">
            <h2 class="rd-h2" id="loginAsT">Login as a user</h2>
            <div class="rd-sub">Sign in as any account to see exactly what they see, for support. Return to your own account from the bar at the bottom of the screen.</div>
            <?php if (isset($_GET['imp_error'])): ?><div class="alert-error" style="margin-top:10px;"><?php echo e($_GET['imp_error']); ?></div><?php endif; ?>
            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php" class="rd-row" style="margin-top:12px;max-width:640px;">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="action" value="start">
                <label class="rd-sr" for="impU">Username or email</label>
                <input id="impU" type="text" name="username" required placeholder="Username or email" class="rd-input" style="flex:1 1 180px;">
                <label class="rd-sr" for="impP">Your password</label>
                <input id="impP" type="password" name="confirm_password" required placeholder="Your password" autocomplete="off" class="rd-input" style="flex:1 1 160px;">
                <button type="submit" class="rd-btn rd-btn-primary">Login as</button>
            </form>
        </section>
        <?php endif; ?>
    </div>
<?php endif; ?>

<script>
(function () {
    var SET = '<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php';
    document.querySelectorAll('.js-toggle').forEach(function (b) {
        b.addEventListener('click', function () {
            var el = document.getElementById(b.getAttribute('data-target'));
            el.hidden = !el.hidden;
            b.setAttribute('aria-expanded', el.hidden ? 'false' : 'true');
            b.textContent = el.hidden ? 'Assign' : 'Hide';
        });
    });
    document.querySelectorAll('.js-gap').forEach(function (row) {
        var sel = row.querySelector('.js-gap-sel'), go = row.querySelector('.js-gap-go');
        sel.addEventListener('change', function () { go.disabled = !sel.value; });
        go.addEventListener('click', function () {
            go.disabled = true;
            rdPost(SET, { class_session_id: row.getAttribute('data-session'), date: row.getAttribute('data-date'), teacher_id: sel.value })
                .then(function (r) {
                    if (!r.ok) { go.disabled = false; rdToast(r.error || 'Could not assign.'); return; }
                    row.querySelector('.js-gap-ctl').innerHTML = '<span class="rd-tag rd-tag-ok">✓ ' + r.teacher_name + ' is teaching</span>';
                    rdToast(r.teacher_name + ' will teach this class. They’ll see it on their dashboard.');
                });
        });
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
