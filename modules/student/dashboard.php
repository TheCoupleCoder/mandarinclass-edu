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
ensure_class_session_teacher_assignments_table($pdo);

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
    render_error_page('Student profile not found.', 404);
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
$outstandingCount   = 0;
if ($showBilling) {
    $outstandingStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS total, COUNT(*) AS n
        FROM student_class_payments
        WHERE student_id = :student_id
          AND payment_status IN ('UNPAID', 'PARTIAL')
    ");
    $outstandingStmt->execute(['student_id' => $studentId]);
    $outstandingRow     = $outstandingStmt->fetch();
    $outstandingPayment = $outstandingRow['total'] ?? 0;
    $outstandingCount   = (int)($outstandingRow['n'] ?? 0);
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
        cs.id AS class_session_id,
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

// "Not held" dates and scheduled makeups for the student's sessions, so the
// Next Class card agrees with the attendance register: a cancelled occurrence
// is skipped, and an upcoming makeup competes as a candidate. 8-week horizon.
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);

$sessionsById = [];
foreach ($weeklySessions as $s) {
    $sessionsById[(int)$s['class_session_id']] = $s;
}

$cancelledDates = []; // [class_session_id][Y-m-d] => true
$makeups        = []; // upcoming replacement rows for these sessions
if ($sessionsById) {
    $ids     = array_keys($sessionsById);
    $ph      = implode(',', array_fill(0, count($ids), '?'));
    $horizon = date('Y-m-d', strtotime('+56 days'));

    $cxStmt = $pdo->prepare("
        SELECT class_session_id, session_date
        FROM class_session_cancellations
        WHERE session_date BETWEEN ? AND ? AND class_session_id IN ($ph)
    ");
    $cxStmt->execute(array_merge([$today, $horizon], $ids));
    foreach ($cxStmt->fetchAll() as $c) {
        $cancelledDates[(int)$c['class_session_id']][$c['session_date']] = true;
    }

    $repStmt = $pdo->prepare("
        SELECT original_class_session_id, original_date, replacement_date, start_time, end_time
        FROM class_session_replacements
        WHERE replacement_date >= ? AND original_class_session_id IN ($ph)
    ");
    $repStmt->execute(array_merge([$today], $ids));
    $makeups = $repStmt->fetchAll();
}

// Who's actually confirmed to teach each occurrence over the same horizon — a
// takeover may differ from the class's default teacher_name fetched above.
$occTeachers = [];
if ($sessionsById) {
    $occTeachers = get_session_teachers_for_range($pdo, array_keys($sessionsById), $today, $horizon);
}

// Reflect this week's reality on the weekly board too: a makeup within the
// next 7 days appears as a card on its weekday, and $makeupByOriginal lets a
// cancelled occurrence's card point at its scheduled makeup.
$makeupByOriginal = []; // [sid|original_date] => makeup row
$weekCutoff = date('Y-m-d', strtotime('+6 days'));
foreach ($makeups as $r) {
    $sid = (int)$r['original_class_session_id'];
    $makeupByOriginal[$sid . '|' . $r['original_date']] = $r;

    $s = $sessionsById[$sid] ?? null;
    if (!$s || $r['replacement_date'] > $weekCutoff) {
        continue; // board only shows the rolling week
    }
    $s['is_makeup']   = true;
    $s['makeup_date'] = $r['replacement_date'];
    $s['start_time']  = $r['start_time'];
    $s['end_time']    = $r['end_time'];
    $mDay = $weekDays[(int)date('N', strtotime($r['replacement_date'])) - 1];
    $s['day_of_week'] = $mDay;
    $sessionsByDay[$mDay][] = $s;
}

// Work out the single next class to surface at the top of the dashboard.
$dayNum = ['MONDAY'=>1,'TUESDAY'=>2,'WEDNESDAY'=>3,'THURSDAY'=>4,'FRIDAY'=>5,'SATURDAY'=>6,'SUNDAY'=>7];
$nowTs       = time();
$nextClass   = null;
$nextBestTs  = null;
$nextStartTs = null;
$nextInProgress    = false;
$nextIsReplacement = false;

foreach ($weeklySessions as $s) {
    if (!isset($dayNum[$s['day_of_week']])) {
        continue;
    }
    $sid    = (int)$s['class_session_id'];
    $delta  = ($dayNum[$s['day_of_week']] - (int)date('N') + 7) % 7;
    $dayStr = date('Y-m-d', strtotime("+{$delta} day"));

    // Walk forward week by week past occurrences that already ended or are
    // marked "not held" (a session can be cancelled several weeks running).
    $start = $end = null;
    for ($i = 0; $i < 8; $i++) {
        $start = strtotime($dayStr . ' ' . $s['start_time']);
        $end   = strtotime($dayStr . ' ' . $s['end_time']);
        if (empty($cancelledDates[$sid][$dayStr]) && $nowTs <= $end) {
            break;
        }
        $dayStr = date('Y-m-d', strtotime($dayStr . ' +7 day'));
    }
    $inProg = ($nowTs >= $start && $nowTs <= $end);

    if (!empty($occTeachers[$sid . '|' . $dayStr])) {
        $s['teacher_name'] = session_teacher_names($occTeachers[$sid . '|' . $dayStr]);
    }

    $effective = $inProg ? $nowTs : $start;
    if ($nextBestTs === null || $effective < $nextBestTs) {
        $nextBestTs        = $effective;
        $nextClass         = $s;
        $nextStartTs       = $start;
        $nextInProgress    = $inProg;
        $nextIsReplacement = false;
    }
}

// Scheduled makeup classes compete too — a replacement earlier than every
// regular occurrence becomes the next class, shown with the makeup's times.
foreach ($makeups as $r) {
    $s = $sessionsById[(int)$r['original_class_session_id']] ?? null;
    if (!$s) {
        continue;
    }
    $start = strtotime($r['replacement_date'] . ' ' . $r['start_time']);
    $end   = strtotime($r['replacement_date'] . ' ' . $r['end_time']);
    if ($nowTs > $end) {
        continue; // today's makeup already finished
    }
    $inProg    = ($nowTs >= $start);
    $effective = $inProg ? $nowTs : $start;
    if ($nextBestTs === null || $effective < $nextBestTs) {
        $s['start_time']   = $r['start_time']; // card shows the makeup's times
        $s['end_time']     = $r['end_time'];
        $occKey = (int)$r['original_class_session_id'] . '|' . $r['replacement_date'];
        if (!empty($occTeachers[$occKey])) {
            $s['teacher_name'] = session_teacher_names($occTeachers[$occKey]);
        }
        $nextBestTs        = $effective;
        $nextClass         = $s;
        $nextStartTs       = $start;
        $nextInProgress    = $inProg;
        $nextIsReplacement = true;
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
$creditOwed       = ['owed' => 0.0, 'unpriced' => 0, 'price_by_bucket' => [], 'owed_by_bucket' => []];
$classesOwing     = 0; // total negative credits across all levels, as a positive count
$creditsRemaining = 0; // total positive credits across all levels
if ($showCredits && $creditBalances) {
    $creditOwed = credit_owed_from_balances($pdo, $creditBalances);
    foreach ($creditBalances as $cb) {
        $bal = (int)$cb['balance'];
        if ($bal < 0) {
            $classesOwing += -$bal;
        } elseif ($bal > 0) {
            $creditsRemaining += $bal;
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
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Welcome, <?php echo e($student['full_name']); ?></h2>
            <p class="muted-text">
                Student Code: <strong><?php echo e($student['student_code']); ?></strong>
                |
                Status: <?php echo status_pill($student['status']); ?>
                |
                Enrollment Date: <strong><?php echo friendly_date($student['enrollment_date']); ?></strong>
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
                    <?php if ($nextIsReplacement): ?>
                        <div><span style="display:inline-block;background:#ede9fe;color:#7c3aed;font-size:11px;font-weight:800;
                                          text-transform:uppercase;letter-spacing:.4px;border-radius:999px;padding:2px 10px;margin:2px 0 6px;"
                                   title="A makeup session for a class that was marked not held.">Replacement class</span></div>
                    <?php endif; ?>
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
                        Across <?php echo $outstandingCount; ?> unpaid invoice<?php echo $outstandingCount !== 1 ? 's' : ''; ?>.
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

            <?php if ($showCredits): ?>
            <div class="dashboard-card">
                <h3>Credits Remaining</h3>
                <div class="number"><?php echo (int)$creditsRemaining; ?></div>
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
                        <?php
                        $accentColor = $cardColors[$s['class_id'] % count($cardColors)];
                        $isMakeup    = !empty($s['is_makeup']);

                        // Is this session's upcoming occurrence (within the rolling week)
                        // marked "not held"? If so, does it have a makeup scheduled?
                        $occCancelled = false;
                        $occDate      = null;
                        $occMakeup    = null;
                        if (!$isMakeup) {
                            $occSid       = (int)$s['class_session_id'];
                            $occDelta     = (($dayNum[$s['day_of_week']] ?? 0) - (int)date('N') + 7) % 7;
                            $occDate      = date('Y-m-d', strtotime("+{$occDelta} day"));
                            $occCancelled = !empty($cancelledDates[$occSid][$occDate]);
                            $occMakeup    = $occCancelled ? ($makeupByOriginal[$occSid . '|' . $occDate] ?? null) : null;
                        } else {
                            $accentColor = '#7c3aed';
                        }
                        // Who's actually confirmed to teach this occurrence — a takeover
                        // may differ from the class's default teacher_name.
                        $occLookupDate = $isMakeup ? $s['makeup_date'] : $occDate;
                        $occTeacherName = $occLookupDate
                            ? (session_teacher_names($occTeachers[$s['class_session_id'] . '|' . $occLookupDate] ?? []) ?: null)
                            : null;
                        ?>
                        <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;<?php echo $occCancelled ? 'opacity:.78;' : ''; ?>">
                            <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                            <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                            <?php if ($isMakeup): ?>
                                <div style="margin:4px 0;">
                                    <span style="display:inline-block;background:#ede9fe;color:#7c3aed;font-size:10px;font-weight:800;
                                                 text-transform:uppercase;letter-spacing:.4px;border-radius:999px;padding:2px 8px;"
                                          title="A makeup session for a class that was marked not held.">
                                        Replacement · <?php echo e(date('j M', strtotime($s['makeup_date']))); ?>
                                    </span>
                                </div>
                            <?php elseif ($occCancelled): ?>
                                <div style="margin:4px 0;">
                                    <span style="display:inline-block;background:#ececec;color:#666;font-size:10px;font-weight:800;
                                                 text-transform:uppercase;letter-spacing:.4px;border-radius:999px;padding:2px 8px;">
                                        Not held · <?php echo e(date('j M', strtotime($occDate))); ?>
                                    </span>
                                </div>
                                <?php if ($occMakeup): ?>
                                    <div style="font-size:11px;color:#7c3aed;font-weight:700;margin:0 0 4px;">
                                        Makeup: <?php echo e(date('D, j M', strtotime($occMakeup['replacement_date']))); ?>
                                        <?php echo e(substr($occMakeup['start_time'], 0, 5)); ?>–<?php echo e(substr($occMakeup['end_time'], 0, 5)); ?>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
                            <div class="kanban-card-footer">
                                <span class="kanban-card-time">
                                    <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                </span>
                                <span class="kanban-card-students">
                                    <?php echo e($occTeacherName ?? $s['teacher_name'] ?? '—'); ?>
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
            <p class="muted-text">Each class you attend uses one credit. Unused credits carry forward and can be used at any branch.</p>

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
                        <th>Status</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($creditBalances)): ?>
                        <tr>
                            <td data-label="" colspan="3">No credits yet.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($creditBalances as $cb): ?>
                        <?php
                        $bal   = (int)$cb['balance'];
                        $bkey  = (int)$cb['level_id'];
                        $owing = -$bal; // positive when in debt
                        $rowOwed = $creditOwed['owed_by_bucket'][$bkey] ?? null;
                        ?>
                        <tr>
                            <td data-label="Programme"><?php echo e($cb['programme_name']); ?></td>
                            <td data-label="Level"><?php echo e($cb['level_name']); ?></td>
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
            <p class="muted-text">
                Unpaid or partially paid class fees.
                <?php if ($outstandingCount > count($outstandingPayments)): ?>
                    Showing <?php echo count($outstandingPayments); ?> of <?php echo $outstandingCount; ?> —
                    see <a href="<?php echo BASE_URL; ?>/modules/student/payments/index.php">Payment History</a> for the rest.
                <?php endif; ?>
            </p>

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
                                <?php echo friendly_period($payment['billing_period_start'], $payment['billing_period_end']); ?>
                            </td>

                            <td data-label="Due">RM<?php echo number_format((float)$payment['amount_due'], 2); ?></td>

                            <td data-label="Paid">RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></td>

                            <td data-label="Balance">RM<?php echo number_format($balance, 2); ?></td>

                            <td data-label="Status"><?php echo status_pill($payment['payment_status']); ?></td>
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
                            <td data-label="Date"><?php echo friendly_date($attendance['attendance_date']); ?></td>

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