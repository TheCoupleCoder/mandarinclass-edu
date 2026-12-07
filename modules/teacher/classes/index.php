<?php
/**
 * My classes (portal redesign) — the teacher's own classes, in-person and online
 * together (this replaces the separate "My Availability" page).
 *
 *   Default view ("My classes"):
 *     - online classes this teacher runs (classes.teacher_id), and
 *     - in-person classes they've taken over for at least one date in the chosen
 *       range (class_session_teacher_assignments — "I'll teach" / "Every Monday"
 *       on the dashboard). Range defaults to 2 weeks ago onward, so a class just
 *       taught stays here while attendance is finished.
 *   ?view=all: every class at the teacher's branches, to look at a roster before
 *     picking a class up. Other teachers' online classes are view-only there.
 *
 *   Each class shows how many students are enrolled, plus students added to a
 *   single session (class_session_bookings — walk-ins / replacements who aren't
 *   on the roster) from the start of the date range onward, with their dates.
 *
 *   In-person classes are view-only for teachers: "Details" shows every field
 *   locked — they are set up by the office (admin Classes page).
 *   Online classes can be created and edited by the teacher who runs them
 *   (online-form.php), and deactivated / reactivated (availability/cancel.php).
 */
$pageTitle = 'My classes';
require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('view', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_online_class_columns($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_bookings_table($pdo);

$teacherId = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
if (!$teacherId) {
    render_error_page('Teacher profile not found.', 404);
}

$today = app_today();

$type = $_GET['type'] ?? '';
if (!in_array($type, ['', 'inperson', 'online'], true)) {
    $type = '';
}
$view = ($_GET['view'] ?? '') === 'all' ? 'all' : '';

// Date range for in-person takeovers. Blank "to" = every upcoming date.
$validDate = static fn($d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
$defaultFrom = date('Y-m-d', strtotime($today . ' -14 days'));
$from = $validDate($_GET['from'] ?? null) ? $_GET['from'] : $defaultFrom;
$to   = $validDate($_GET['to'] ?? null) ? $_GET['to'] : '';
if ($to !== '' && $to < $from) {
    [$from, $to] = [$to, $from];
}
$rangeIsDefault = $from === $defaultFrom && $to === '';

$onlineEnabled = is_feature_enabled('module_online_classes');

// Every date this teacher has taken over in the range, grouped by class.
$aSql = "
    SELECT csta.class_session_id, csta.session_date, cs.class_id, cs.start_time, cs.end_time
    FROM class_session_teacher_assignments csta
    INNER JOIN class_sessions cs ON cs.id = csta.class_session_id
    INNER JOIN classes c ON c.id = cs.class_id
    WHERE csta.teacher_id = :t AND COALESCE(c.is_online, 0) = 0 AND csta.session_date >= :from"
    . ($to !== '' ? " AND csta.session_date <= :to" : '') . "
    ORDER BY csta.session_date, cs.start_time
";
$aParams = ['t' => $teacherId, 'from' => $from] + ($to !== '' ? ['to' => $to] : []);
$aStmt = $pdo->prepare($aSql);
$aStmt->execute($aParams);
$myDates = [];
foreach ($aStmt->fetchAll() as $a) {
    $myDates[(int)$a['class_id']][] = $a;
}

$selectCols = "
    SELECT c.id, c.class_code, c.class_name, c.subject, c.status, COALESCE(c.is_online, 0) AS is_online,
           c.capacity, c.meeting_link, c.start_date, c.end_date, c.teacher_id,
           b.branch_name, ut.full_name AS usual_teacher,
           (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users ut ON t.user_id = ut.id
";
$orderBy = " ORDER BY FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name";

if ($view === 'all') {
    $stmt = $pdo->prepare($selectCols . "
        WHERE c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :t)" . $orderBy);
    $stmt->execute(['t' => $teacherId]);
} else {
    $takenIds = array_keys($myDates);
    $idSql = $takenIds ? ' OR c.id IN (' . implode(',', array_map('intval', $takenIds)) . ')' : '';
    $stmt = $pdo->prepare($selectCols . "
        WHERE (COALESCE(c.is_online, 0) = 1 AND c.teacher_id = :t)" . $idSql . $orderBy);
    $stmt->execute(['t' => $teacherId]);
}
$all = $stmt->fetchAll();

$ids = array_map(fn($c) => (int)$c['id'], $all);
$sessions = [];
$people = [];
$added = [];
if ($ids) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $sStmt = $pdo->prepare("
        SELECT id, class_id, day_of_week, start_time, end_time FROM class_sessions
        WHERE status = 'ACTIVE' AND class_id IN ($ph)
        ORDER BY FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
    ");
    $sStmt->execute($ids);
    foreach ($sStmt->fetchAll() as $s) {
        $sessions[(int)$s['class_id']][] = $s;
    }
    $pStmt = $pdo->prepare("
        SELECT sc.class_id, u.full_name FROM student_classes sc
        JOIN students s ON s.id = sc.student_id JOIN users u ON u.id = s.user_id
        WHERE sc.class_id IN ($ph) ORDER BY u.full_name
    ");
    $pStmt->execute($ids);
    foreach ($pStmt->fetchAll() as $p) {
        $people[(int)$p['class_id']][] = $p['full_name'];
    }

    // Students added to one session who aren't on the class roster, per class.
    $bSql = "
        SELECT cs.class_id, b.session_date, cs.start_time, u.full_name
        FROM class_session_bookings b
        INNER JOIN class_sessions cs ON cs.id = b.class_session_id
        INNER JOIN students s ON s.id = b.student_id
        INNER JOIN users u ON u.id = s.user_id
        WHERE b.status = 'BOOKED' AND s.status = 'ACTIVE' AND cs.class_id IN ($ph)
          AND b.session_date >= ?" . ($to !== '' ? ' AND b.session_date <= ?' : '') . "
          AND NOT EXISTS (SELECT 1 FROM student_classes sc WHERE sc.class_id = cs.class_id AND sc.student_id = b.student_id)
        ORDER BY b.session_date, cs.start_time, u.full_name
    ";
    $bStmt = $pdo->prepare($bSql);
    $bStmt->execute(array_merge($ids, [$from], $to !== '' ? [$to] : []));
    foreach ($bStmt->fetchAll() as $b) {
        $added[(int)$b['class_id']][] = $b;
    }
}

$countOnline = count(array_filter($all, fn($c) => (int)$c['is_online'] === 1));
$countInPerson = count($all) - $countOnline;
$list = array_values(array_filter($all, function ($c) use ($type) {
    if ($type === 'online') {
        return (int)$c['is_online'] === 1;
    }
    if ($type === 'inperson') {
        return (int)$c['is_online'] !== 1;
    }
    return true;
}));

// Weekly schedule (My classes view): every occurrence this teacher is teaching in
// the chosen week — their in-person takeovers and their own online classes —
// laid out as a timetable (days across, time slots down). ?wk= is weeks from now.
$wk = max(-26, min(26, (int)($_GET['wk'] ?? 0)));
$weekStart = date('Y-m-d', strtotime($today . ' -' . ((int)date('N', strtotime($today)) - 1) . ' days'));
$weekStart = date('Y-m-d', strtotime($weekStart . ' ' . ($wk >= 0 ? '+' : '') . ($wk * 7) . ' days'));
$weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));
$weekDays  = [];
for ($i = 0; $i < 7; $i++) {
    $weekDays[] = date('Y-m-d', strtotime($weekStart . ' +' . $i . ' days'));
}
$grid = [];   // "start|end" => [date => [occurrence, ...]]
$weekCount = 0;
if ($view === '') {
    $weekOcc = array_values(array_filter(
        teaching_occurrences($pdo, $weekStart, $weekEnd),
        function ($o) use ($teacherId, $type) {
            if (!in_array($teacherId, $o['teacher_ids'], true)) {
                return false;
            }
            $isOnline = (int)$o['is_online'] === 1;
            return $type === '' || ($type === 'online') === $isOnline;
        }
    ));
    $weekCounts = occurrence_student_counts($pdo, $weekOcc);
    foreach ($weekOcc as $o) {
        $o['students'] = $weekCounts[$o['class_session_id'] . '|' . $o['date']] ?? 0;
        $grid[$o['start_time'] . '|' . $o['end_time']][$o['date']][] = $o;
    }
    ksort($grid);
    $weekCount = count($weekOcc);
}

// Latest occurrence on or before today for a weekly session (for "Take attendance").
$lastOcc = static function (string $dow) use ($today): string {
    $d = getSessionDateForSelectedWeek($today, $dow);
    return $d > $today ? date('Y-m-d', strtotime($d . ' -7 days')) : $d;
};
$sessLabel = static fn(array $s): string => ucfirst(strtolower(substr($s['day_of_week'], 0, 3))) . ' '
    . fmt_time12($s['start_time']) . ' – ' . fmt_time12($s['end_time']);
$attendanceUrl = static fn(int $sessionId, string $date): string => BASE_URL
    . '/modules/admin/attendance/view.php?class_session_id=' . $sessionId . '&date=' . urlencode($date);

// Links keep the current view / range / type, overriding what's passed.
$state = ['view' => $view, 'type' => $type, 'from' => $rangeIsDefault ? '' : $from, 'to' => $to, 'wk' => $wk ?: ''];
$link = static fn(array $o = []): string => '?' . http_build_query(
    array_filter(array_merge($state, $o), fn($v) => $v !== '' && $v !== null)
);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>My classes</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-pills" role="group" aria-label="Whose classes">
                <a class="rd-pill <?php echo $view === '' ? 'is-on' : ''; ?>" href="<?php echo e($link(['view' => ''])); ?>">My classes</a>
                <a class="rd-pill <?php echo $view === 'all' ? 'is-on' : ''; ?>" href="<?php echo e($link(['view' => 'all'])); ?>">All classes at my branches</a>
            </div>
            <?php if ($onlineEnabled && can('create', 'module_classes')): ?>
                <a href="online-form.php" class="rd-btn rd-btn-primary">+ New online class</a>
            <?php endif; ?>
        </div>

        <?php if ($view === ''): ?>
            <form method="get" class="rd-row" style="gap:10px;" aria-label="In-person dates">
                <?php if ($type !== ''): ?><input type="hidden" name="type" value="<?php echo e($type); ?>"><?php endif; ?>
                <?php if ($wk): ?><input type="hidden" name="wk" value="<?php echo (int)$wk; ?>"><?php endif; ?>
                <span class="rd-muted">Online classes you run, and in-person classes you're teaching from</span>
                <label class="rd-sr" for="fFrom">From</label>
                <input id="fFrom" class="rd-input" type="date" name="from" value="<?php echo e($from); ?>" style="width:auto;">
                <span class="rd-muted">to</span>
                <label class="rd-sr" for="fTo">To</label>
                <input id="fTo" class="rd-input" type="date" name="to" value="<?php echo e($to); ?>" style="width:auto;" title="Leave blank for every upcoming date">
                <button type="submit" class="rd-btn rd-btn-ghost">Show</button>
                <?php if (!$rangeIsDefault): ?><a class="rd-small" href="<?php echo e($link(['from' => '', 'to' => ''])); ?>">Reset to last 2 weeks onward</a><?php endif; ?>
            </form>
        <?php else: ?>
            <div class="rd-muted">Every in-person and online class at your branches. Pick up open dates from <a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php#open">Open classes</a> on your dashboard.</div>
        <?php endif; ?>

        <div class="rd-pills" role="group" aria-label="Show">
            <a class="rd-pill <?php echo $type === '' ? 'is-on' : ''; ?>" href="<?php echo e($link(['type' => ''])); ?>">All (<?php echo count($all); ?>)</a>
            <a class="rd-pill <?php echo $type === 'inperson' ? 'is-on' : ''; ?>" href="<?php echo e($link(['type' => 'inperson'])); ?>">In-person (<?php echo $countInPerson; ?>)</a>
            <a class="rd-pill <?php echo $type === 'online' ? 'is-on' : ''; ?>" href="<?php echo e($link(['type' => 'online'])); ?>">Online (<?php echo $countOnline; ?>)</a>
        </div>

        <?php if ($view === ''): ?>
        <section class="rd-card" aria-labelledby="schedT">
            <div class="rd-row rd-between" style="align-items:center;">
                <div>
                    <h2 class="rd-h2" id="schedT">Weekly schedule</h2>
                    <div class="rd-sub"><?php echo e(date('j M', strtotime($weekStart)) . ' – ' . date('j M Y', strtotime($weekEnd))); ?> · <?php echo $weekCount === 1 ? '1 class' : $weekCount . ' classes'; ?> you're teaching</div>
                </div>
                <div class="rd-row" style="gap:8px;" role="group" aria-label="Week">
                    <a class="rd-btn rd-btn-ghost" href="<?php echo e($link(['wk' => $wk - 1 ?: ''])); ?>" aria-label="Previous week">‹ Prev</a>
                    <?php if ($wk !== 0): ?><a class="rd-btn rd-btn-ghost" href="<?php echo e($link(['wk' => ''])); ?>">This week</a><?php endif; ?>
                    <a class="rd-btn rd-btn-ghost" href="<?php echo e($link(['wk' => $wk + 1 ?: ''])); ?>" aria-label="Next week">Next ›</a>
                </div>
            </div>

            <?php if (!$grid): ?>
                <div class="rd-muted" style="padding:16px 0 4px;">No classes this week. Sign up for dates from <a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php#open">Open classes</a> on your dashboard.</div>
            <?php else: ?>
            <div class="rd-table-wrap" style="margin-top:14px;">
                <table class="rd-table rd-sched" style="min-width:860px;table-layout:fixed;">
                    <thead>
                        <tr>
                            <th scope="col" style="width:110px;">Time</th>
                            <?php foreach ($weekDays as $d): $isToday = $d === $today; ?>
                                <th scope="col" style="white-space:normal;<?php echo $isToday ? 'color:var(--primary);' : ''; ?>">
                                    <?php echo e(date('D', strtotime($d))); ?><?php echo $isToday ? ' · Today' : ''; ?>
                                    <span style="display:block;font-weight:400;text-transform:none;letter-spacing:0;font-size:13px;"><?php echo e(date('j M', strtotime($d))); ?></span>
                                </th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($grid as $slot => $byDate): [$st, $en] = explode('|', $slot); ?>
                            <tr>
                                <th scope="row" style="vertical-align:top;padding-top:12px;font-size:13px;text-transform:none;letter-spacing:0;color:var(--text-main);white-space:normal;">
                                    <?php echo e(fmt_time12($st)); ?><br><span class="rd-muted" style="font-weight:400;">to <?php echo e(fmt_time12($en)); ?></span>
                                </th>
                                <?php foreach ($weekDays as $d): ?>
                                    <td style="vertical-align:top;<?php echo $d === $today ? 'background:#fbf6f0;' : ''; ?>">
                                        <?php foreach ($byDate[$d] ?? [] as $o):
                                            $isOnline = (int)$o['is_online'] === 1;
                                            $canOpen = $o['date'] <= $today && can('view', 'module_attendance');
                                            $tag = $canOpen ? 'a' : 'div';
                                        ?>
                                            <<?php echo $tag; ?> class="rd-sched-item <?php echo $isOnline ? 'is-online' : 'is-inperson'; ?>"<?php if ($canOpen): ?> href="<?php echo e($attendanceUrl((int)$o['class_session_id'], $o['date'])); ?>" title="Open attendance for <?php echo e(date('D j M', strtotime($o['date']))); ?>"<?php endif; ?>>
                                                <span class="rd-sched-name"><?php echo e($o['class_name']); ?></span>
                                                <span class="rd-sched-meta"><?php echo e($isOnline ? 'Online' : $o['branch_name']); ?> · <?php echo e(n_students((int)$o['students'])); ?> · <?php echo e(n_teachers($o)); ?></span>
                                            </<?php echo $tag; ?>>
                                        <?php endforeach; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="rd-row rd-small rd-muted" style="margin-top:10px;gap:14px;">
                <span><span class="rd-sched-key is-inperson" aria-hidden="true"></span> In-person</span>
                <span><span class="rd-sched-key is-online" aria-hidden="true"></span> Online</span>
                <span>Click a past or today's class to open its attendance.</span>
            </div>
            <?php endif; ?>
        </section>

        <h2 class="rd-h2" style="margin-top:4px;">Class details</h2>
        <?php endif; ?>

        <?php if (!$list): ?>
            <div class="rd-card rd-muted">
                <?php if ($view === ''): ?>
                    You have no classes in this range. Sign up for in-person dates from <a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php#open">Open classes</a> on your dashboard<?php echo $onlineEnabled ? ', or create an online class' : ''; ?>.
                <?php else: ?>
                    No classes here yet.
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php foreach ($list as $c):
            $cid = (int)$c['id'];
            $online = (int)$c['is_online'] === 1;
            $mine = $online && (int)$c['teacher_id'] === $teacherId;
            $active = $c['status'] === 'ACTIVE';
            $sess = $sessions[$cid] ?? [];
            $count = (int)$c['student_count'];
            $addedRows = $added[$cid] ?? [];
            $addedCount = count($addedRows);
            $addedLabel = $addedCount === 1 ? '1 added to a session' : $addedCount . ' added to sessions';
            $cap = (int)$c['capacity'];
            $dates = $myDates[$cid] ?? [];

            // In-person "Take attendance": the latest date I hold up to today.
            $attendDate = null;
            foreach ($dates as $d) {
                if ($d['session_date'] <= $today) {
                    $attendDate = $d;
                }
            }
        ?>
        <section class="rd-card">
            <div class="rd-row rd-between" style="align-items:flex-start;gap:12px 20px;">
                <div class="rd-grow" style="flex:1 1 300px;">
                    <div class="rd-title" style="font-size:18px;"><?php echo e($c['class_name']); ?>
                        <?php echo $online ? '<span class="rd-tag rd-tag-online">Online</span>' : '<span class="rd-tag rd-tag-inperson">In-person</span>'; ?>
                        <?php if (!$active): ?><span class="rd-tag rd-tag-bad">Inactive</span><?php endif; ?>
                        <?php if ($view === 'all' && ($mine || $dates)): ?><span class="rd-tag rd-tag-ok">You teach this</span><?php endif; ?>
                    </div>
                    <div class="rd-muted" style="margin-top:4px;"><?php echo e($c['class_code']); ?> · <?php echo e($online ? 'Online' : $c['branch_name'] . ' branch'); ?> · <?php echo e(class_period_label($c['start_date'], $c['end_date'])); ?><?php if ($c['usual_teacher'] && !$mine): ?> · <?php echo $online ? 'run by ' : 'usually '; ?><?php echo e($c['usual_teacher']); ?><?php endif; ?></div>
                    <div class="rd-row" style="gap:6px;margin-top:10px;">
                        <?php foreach ($sess as $s): ?><span class="rd-tag rd-tag-neutral" style="font-size:13px;padding:5px 10px;"><?php echo e($sessLabel($s)); ?></span><?php endforeach; ?>
                        <?php if (!$sess): ?><span class="rd-muted rd-small">No weekly sessions set.</span><?php endif; ?>
                    </div>
                    <?php if (!$online && $dates): ?>
                        <div class="rd-row" style="gap:6px;margin-top:10px;align-items:center;">
                            <span class="rd-small" style="font-weight:600;">Your dates:</span>
                            <?php foreach (array_slice($dates, 0, 8) as $d): $past = $d['session_date'] < $today; ?>
                                <span class="rd-tag <?php echo $past ? 'rd-tag-neutral' : 'rd-tag-ok'; ?>" style="font-size:13px;padding:5px 10px;<?php echo $past ? 'opacity:.7;' : ''; ?>"><?php echo e(date('D j M', strtotime($d['session_date']))); ?> · <?php echo e(fmt_time12($d['start_time'])); ?></span>
                            <?php endforeach; ?>
                            <?php if (count($dates) > 8): ?><span class="rd-muted rd-small">+<?php echo count($dates) - 8; ?> more</span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($online): ?>
                        <div class="rd-row" style="margin-top:12px;gap:8px 12px;">
                            <span style="display:inline-block;width:160px;height:8px;border-radius:99px;background:#efe5da;overflow:hidden;" aria-hidden="true"><span style="display:block;height:8px;background:#1f4e8c;width:<?php echo $cap > 0 ? min(100, round($count / $cap * 100)) : 0; ?>%;"></span></span>
                            <span style="font-size:14px;font-weight:600;"><?php echo $count; ?> of <?php echo $cap; ?> seats booked</span>
                            <?php if ($addedCount): ?><span class="rd-tag rd-tag-info"><?php echo e($addedLabel); ?></span><?php endif; ?>
                            <?php if ($mine): ?>
                                <?php if ($c['meeting_link']): ?><a href="<?php echo e($c['meeting_link']); ?>" target="_blank" rel="noopener" class="rd-small">Meeting link ↗</a><?php else: ?><span class="rd-tag rd-tag-warn">No meeting link yet</span><?php endif; ?>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="rd-row" style="margin-top:12px;gap:8px;">
                            <span style="font-size:14px;font-weight:600;"><?php echo e(n_students($count)); ?> enrolled</span>
                            <?php if ($addedCount): ?><span class="rd-tag rd-tag-info"><?php echo e($addedLabel); ?></span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="rd-acts">
                    <?php if ($active && can('view', 'module_attendance')): ?>
                        <?php if ($online && $mine && $sess): $s0 = $sess[0]; ?>
                            <a class="rd-btn rd-btn-primary" href="<?php echo e($attendanceUrl((int)$s0['id'], $lastOcc($s0['day_of_week']))); ?>">Take attendance</a>
                        <?php elseif (!$online && $attendDate): ?>
                            <a class="rd-btn rd-btn-primary" href="<?php echo e($attendanceUrl((int)$attendDate['class_session_id'], $attendDate['session_date'])); ?>">Take attendance · <?php echo e(date('j M', strtotime($attendDate['session_date']))); ?></a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="ppl<?php echo $cid; ?>" aria-expanded="false">Students (<?php echo $count; ?><?php echo $addedCount ? ' + ' . $addedCount . ' added' : ''; ?>)</button>
                    <?php if ($mine): ?>
                        <?php if (can('edit', 'module_classes')): ?><a class="rd-btn rd-btn-ghost" href="online-form.php?id=<?php echo $cid; ?>">Edit</a><?php endif; ?>
                        <form method="post" action="<?php echo BASE_URL; ?>/modules/teacher/availability/cancel.php" style="margin:0;"
                              onsubmit="return confirm('<?php echo $active ? 'Deactivate this class? Students can\\\'t book it and attendance is paused until you reactivate it.' : 'Reactivate this class for bookings?'; ?>');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="class_id" value="<?php echo $cid; ?>">
                            <input type="hidden" name="action" value="<?php echo $active ? 'deactivate' : 'activate'; ?>">
                            <button type="submit" class="rd-btn rd-btn-ghost"><?php echo $active ? 'Deactivate' : 'Reactivate'; ?></button>
                        </form>
                    <?php elseif (!$online): ?>
                        <button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="det<?php echo $cid; ?>" aria-expanded="false">Details</button>
                    <?php endif; ?>
                </div>
            </div>

            <div id="ppl<?php echo $cid; ?>" hidden style="margin-top:14px;border-top:1px solid var(--border-light);padding-top:10px;">
                <div class="rd-small" style="font-weight:600;">Enrolled (<?php echo $count; ?>)</div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr));gap:6px 18px;">
                    <?php foreach ($people[$cid] ?? [] as $n): ?><div style="font-size:14px;padding:4px 0;"><?php echo e($n); ?></div><?php endforeach; ?>
                    <?php if (empty($people[$cid])): ?><div class="rd-muted">No students enrolled yet.</div><?php endif; ?>
                </div>
                <?php if ($addedRows): ?>
                    <div class="rd-small" style="font-weight:600;margin-top:12px;">Added to a session (<?php echo $addedCount; ?>)</div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(260px,100%),1fr));gap:6px 18px;">
                        <?php foreach ($addedRows as $a): ?>
                            <div style="font-size:14px;padding:4px 0;"><?php echo e($a['full_name']); ?>
                                <span class="rd-tag rd-tag-neutral" style="font-size:12px;"><?php echo e(date('D j M', strtotime($a['session_date']))); ?> · <?php echo e(fmt_time12($a['start_time'])); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!$online): ?>
            <div id="det<?php echo $cid; ?>" hidden style="margin-top:14px;border-top:1px solid var(--border-light);padding-top:14px;">
                <div class="rd-lock"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg> View only. In-person classes are set up by the office — ask an admin to change them.</div>
                <div class="rd-grid" style="margin-top:12px;">
                    <div class="rd-field"><label for="n<?php echo $cid; ?>">Class name</label><input id="n<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['class_name']); ?>" disabled></div>
                    <div class="rd-field"><label for="k<?php echo $cid; ?>">Class code</label><input id="k<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['class_code']); ?>" disabled></div>
                    <div class="rd-field"><label for="b<?php echo $cid; ?>">Branch</label><input id="b<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['branch_name']); ?>" disabled></div>
                    <div class="rd-field"><label for="u<?php echo $cid; ?>">Usual teacher</label><input id="u<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['usual_teacher'] ?? '—'); ?>" disabled></div>
                    <div class="rd-field"><label for="s<?php echo $cid; ?>">First class</label><input id="s<?php echo $cid; ?>" class="rd-input" value="<?php echo e(friendly_date($c['start_date'])); ?>" disabled></div>
                    <div class="rd-field"><label for="e<?php echo $cid; ?>">Last class</label><input id="e<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['end_date'] ? friendly_date($c['end_date']) : 'Ongoing'); ?>" disabled></div>
                    <div class="rd-field rd-full"><label for="w<?php echo $cid; ?>">Every week on</label><input id="w<?php echo $cid; ?>" class="rd-input" value="<?php echo e(implode(', ', array_map($sessLabel, $sess)) ?: '—'); ?>" disabled></div>
                    <?php if ($c['subject']): ?><div class="rd-field rd-full"><label for="j<?php echo $cid; ?>">Subject</label><input id="j<?php echo $cid; ?>" class="rd-input" value="<?php echo e($c['subject']); ?>" disabled></div><?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>
<script>
document.querySelectorAll('.js-toggle').forEach(function (b) {
    b.addEventListener('click', function () {
        var el = document.getElementById(b.getAttribute('data-target'));
        el.hidden = !el.hidden;
        b.setAttribute('aria-expanded', el.hidden ? 'false' : 'true');
        if (b.textContent.indexOf('Students') === 0 || b.textContent.indexOf('Hide students') === 0) {
            b.textContent = el.hidden ? b.textContent.replace('Hide students', 'Students') : b.textContent.replace(/^Students/, 'Hide students');
        }
    });
});
</script>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
