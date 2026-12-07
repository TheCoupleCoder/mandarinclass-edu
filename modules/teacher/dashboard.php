<?php
/**
 * Teacher dashboard (portal redesign).
 *
 *   Today        — the teacher's own classes today: check in / check out (their
 *                  own hours, kept apart from student attendance), take attendance,
 *                  open the meeting link for online classes.
 *   Coming up    — classes they are down to teach in the next 2 weeks, with
 *                  "Can't make it" (release-teacher.php).
 *   Open classes — occurrences at their branches with no teacher yet, or with a
 *                  co-teacher place still free (Settings → Teaching rules),
 *                  filtered by week and branch: "I'll teach" / "Co-teach"
 *                  (set-teacher.php) for one date or
 *                  "Every <day>" for all shown weeks. Signing up for a class
 *                  today reloads the page so it moves straight under Today,
 *                  ready to check in.
 *
 * A teacher is down to teach an occurrence once it is claimed/assigned in
 * class_session_teacher_assignments — the same rule as before; the class's
 * usual (default) teacher is shown as a hint only.
 */
$pageTitle = 'Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../config/database.php';

$pdo = (new Database())->connect();
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_teacher_log_table($pdo);
ensure_class_session_bookings_table($pdo);
ensure_teacher_clock_table($pdo);

$teacherStmt = $pdo->prepare("
    SELECT t.id, u.full_name FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.user_id = :u LIMIT 1
");
$teacherStmt->execute(['u' => $_SESSION['user_id']]);
$me = $teacherStmt->fetch();
if (!$me) {
    render_error_page('Teacher profile not found.', 404);
}
$teacherId = (int)$me['id'];
$branchIds = teacher_branch_ids($pdo, $teacherId);

$today     = app_today();
$nowTs     = app_now();
$nowTime   = date('H:i:s', $nowTs);
$weekStart = getSessionDateForSelectedWeek($today, 'MONDAY');
$rangeEnd  = date('Y-m-d', strtotime($weekStart . ' +20 days'));   // this week + 2
$comingEnd = date('Y-m-d', strtotime($today . ' +14 days'));

$occ = teaching_occurrences($pdo, $weekStart, $rangeEnd, $branchIds);
$counts = occurrence_student_counts($pdo, $occ);

// Attendance marks per occurrence (for "Take attendance" vs "View attendance").
$marked = [];
if ($occ) {
    $mStmt = $pdo->prepare("
        SELECT class_session_id, DATE(attendance_date) AS d, COUNT(*) AS n
        FROM attendance
        WHERE attendance_date >= :s AND attendance_date < DATE_ADD(:e, INTERVAL 1 DAY)
        GROUP BY class_session_id, DATE(attendance_date)
    ");
    $mStmt->execute(['s' => $weekStart, 'e' => $today]);
    foreach ($mStmt->fetchAll() as $r) {
        $marked[$r['class_session_id'] . '|' . $r['d']] = (int)$r['n'];
    }
}
$clocks = teacher_clock_map($pdo, $teacherId, $weekStart, $today);

$weekIndex = static function (string $date) use ($weekStart): int {
    return (int)floor((strtotime($date) - strtotime($weekStart)) / (7 * 86400));
};

$todayMine = [];
$coming    = [];
$open      = [];
$others    = [];
$myThisWeek = 0;
foreach ($occ as $o) {
    $k = $o['class_session_id'] . '|' . $o['date'];
    $o['key']      = $k;
    $o['students'] = $counts[$k] ?? 0;
    $o['marked']   = $marked[$k] ?? 0;
    $o['week']     = $weekIndex($o['date']);
    $o['mine']     = in_array($teacherId, $o['teacher_ids'], true);
    if ($o['mine'] && $o['week'] === 0) {
        $myThisWeek++;
    }
    if ($o['mine'] && $o['date'] === $today) {
        $todayMine[] = $o;
    } elseif ($o['mine'] && $o['date'] > $today && $o['date'] <= $comingEnd) {
        $coming[] = $o;
    } elseif (!$o['mine'] && $o['teacher_room'] > 0 && ($o['date'] > $today || ($o['date'] === $today && $o['end_time'] > $nowTime))) {
        $open[] = $o;   // nobody yet, or a co-teacher place still free
    } elseif ($o['teacher_id'] !== null && !$o['mine'] && $o['date'] >= $today) {
        $others[] = $o;
    }
}

// Attendance still to finish: my classes in the last 7 days (up to now) with
// booked students not all marked.
$toFinish = [];
$finishFrom = date('Y-m-d', strtotime($today . ' -6 days'));
$recent = teaching_occurrences($pdo, $finishFrom, $today, null);
$recentCounts = occurrence_student_counts($pdo, array_filter($recent, fn($o) => in_array($teacherId, $o['teacher_ids'], true)));
foreach ($recent as $o) {
    if (!in_array($teacherId, $o['teacher_ids'], true)) {
        continue;
    }
    if ($o['date'] === $today && $o['start_time'] > $nowTime) {
        continue;
    }
    $k = $o['class_session_id'] . '|' . $o['date'];
    $booked = $recentCounts[$k] ?? 0;
    $m = $marked[$k] ?? null;
    if ($m === null) {
        $mq = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE class_session_id = :s AND DATE(attendance_date) = :d");
        $mq->execute(['s' => $o['class_session_id'], 'd' => $o['date']]);
        $m = (int)$mq->fetchColumn();
    }
    if ($booked > 0 && $m < $booked) {
        $o['booked'] = $booked;
        $o['marked'] = $m;
        $toFinish[] = $o;
    }
}

// Hours taught this month (from the teacher's own check-in / check-out).
$monthMinutes = 0;
foreach (teacher_hours_log($pdo, $teacherId, date('Y-m-01', $nowTs), $today) as $h) {
    $monthMinutes += $h['minutes'];
}
$openThisWeek = count(array_filter($open, fn($o) => $o['week'] === 0));

$branchNames = [];
foreach ($occ as $o) {
    $branchNames[(int)$o['branch_id']] = !empty($o['is_online']) ? 'Online' : $o['branch_name'];
}
asort($branchNames);

$hour = (int)date('G', $nowTs);
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
// "Ms. Chow Kim Siew" greets as "Ms. Chow", not just "Ms.".
$nameParts = preg_split('/\s+/', trim((string)$me['full_name'])) ?: [];
$firstName = $nameParts[0] ?? '';
if (count($nameParts) > 1 && preg_match('/^(mr|mrs|ms|miss|mdm|madam|dr|prof|cikgu|puan|encik|teacher)\.?$/i', $firstName)) {
    $firstName .= ' ' . $nameParts[1];
}

$viewUrl = static fn(array $o): string => BASE_URL . '/modules/admin/attendance/view.php?class_session_id='
    . (int)$o['class_session_id'] . '&date=' . urlencode($o['date']);
$where = static fn(array $o): string => !empty($o['is_online']) ? 'Online' : $o['branch_name'] . ' branch';
$modeTag = static fn(array $o): string => !empty($o['is_online'])
    ? '<span class="rd-tag rd-tag-online">Online</span>'
    : '<span class="rd-tag rd-tag-inperson">In-person</span>';
$dayFull = static fn(string $d): string => date('l', strtotime($d));

require_once __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1><?php echo e($greeting . ($firstName !== '' ? ', ' . $firstName : '')); ?></h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile">Welcome, <?php echo e($me['full_name']); ?></a></div>
    </div>

    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-muted"><?php echo e(date('l, j F', $nowTs)); ?> · <?php echo e(fmt_time12($nowTime)); ?></div>

        <div class="rd-tiles">
            <a href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php" class="rd-tile">
                <div class="rd-muted">My classes this week</div>
                <div class="rd-tile-v"><?php echo (int)$myThisWeek; ?></div>
            </a>
            <a href="<?php echo BASE_URL; ?>/modules/teacher/hours.php" class="rd-tile">
                <div class="rd-muted">Hours taught in <?php echo e(date('F', $nowTs)); ?></div>
                <div class="rd-tile-v"><?php echo e(fmt_hours($monthMinutes)); ?></div>
            </a>
            <a href="#finish" class="rd-tile <?php echo $toFinish ? 'rd-tile-warn' : ''; ?>">
                <div class="rd-muted">Attendance to finish</div>
                <div class="rd-tile-v"><?php echo count($toFinish); ?> <span class="rd-small"><?php echo count($toFinish) === 1 ? 'class' : 'classes'; ?></span></div>
            </a>
            <a href="#open" class="rd-tile">
                <div class="rd-muted">Open classes this week</div>
                <div class="rd-tile-v"><?php echo (int)$openThisWeek; ?> <span class="rd-small" style="color:var(--primary);">need a teacher →</span></div>
            </a>
        </div>

        <!-- TODAY -->
        <section class="rd-card" aria-labelledby="todayT">
            <h2 class="rd-h2" id="todayT">Today</h2>
            <div class="rd-sub">Check in when you start teaching and check out when you finish. Your hours are recorded separately from student attendance.</div>
            <?php if (!$todayMine): ?>
                <div class="rd-muted" style="padding:16px 0 4px;">You're not teaching any classes today. Pick one from <a href="#open">Open classes</a> below.</div>
            <?php endif; ?>
            <?php foreach ($todayMine as $o):
                $c = $clocks[$o['key']] ?? null;
                $hasIn = $c && $c['check_in'];
                $hasOut = $c && $c['check_out'];
                $mins = teacher_clock_minutes($c);
                $done = $o['students'] > 0 && $o['marked'] >= $o['students'];
            ?>
                <div class="rd-list-row" style="align-items:flex-start;">
                    <div class="rd-time"><b><?php echo e(fmt_time12($o['start_time'])); ?></b><span class="rd-muted rd-small">to <?php echo e(fmt_time12($o['end_time'])); ?></span></div>
                    <div class="rd-grow">
                        <div class="rd-title"><?php echo e($o['class_name']); ?> <?php echo $modeTag($o); ?></div>
                        <div class="rd-muted" style="margin-top:3px;"><?php echo e($where($o)); ?> · <?php echo e(n_students((int)$o['students'])); ?> · <?php echo e(n_teachers($o)); ?> · Attendance <?php echo (int)$o['marked']; ?> of <?php echo (int)$o['students']; ?> done</div>
                        <div class="rd-clock">
                            <span class="rd-dot <?php echo $hasIn && !$hasOut ? 'rd-dot-on' : ''; ?>" aria-hidden="true"></span>
                            <strong>
                                <?php if (!$c || $c['status'] === 'TAUGHT'): ?>
                                    <?php echo !$hasIn ? 'Not checked in yet' : ($hasOut ? 'Checked in ' . e(fmt_time12($c['check_in'])) . ' · out ' . e(fmt_time12($c['check_out'])) : 'Teaching now · checked in ' . e(fmt_time12($c['check_in']))); ?>
                                <?php else: ?>
                                    <?php echo $c['status'] === 'COVERED' ? 'Another teacher covered' : 'Class not held'; ?>
                                <?php endif; ?>
                            </strong>
                            <span class="rd-muted"><?php echo $hasOut ? e(fmt_hours($mins)) . ' recorded' : 'Scheduled ' . e(fmt_time12($o['start_time'])) . '–' . e(fmt_time12($o['end_time'])); ?></span>
                        </div>
                    </div>
                    <div class="rd-acts">
                        <?php if (!$c || $c['status'] === 'TAUGHT'): ?>
                            <?php if (!$hasIn): ?>
                                <button type="button" class="rd-btn rd-btn-green js-clock" data-action="in" data-session="<?php echo (int)$o['class_session_id']; ?>" data-date="<?php echo e($o['date']); ?>">Check in</button>
                            <?php elseif (!$hasOut): ?>
                                <button type="button" class="rd-btn rd-btn-green js-clock" data-action="out" data-session="<?php echo (int)$o['class_session_id']; ?>" data-date="<?php echo e($o['date']); ?>">Check out</button>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if (!empty($o['is_online']) && !empty($o['meeting_link'])): ?>
                            <a class="rd-btn rd-btn-ghost" href="<?php echo e($o['meeting_link']); ?>" target="_blank" rel="noopener">Open meeting link</a>
                        <?php endif; ?>
                        <a class="rd-btn <?php echo $done ? 'rd-btn-ghost' : 'rd-btn-primary'; ?>" href="<?php echo e($viewUrl($o)); ?>"><?php echo $done ? 'View attendance' : 'Take attendance'; ?></a>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <?php if ($toFinish): ?>
        <section class="rd-card rd-card-alert" id="finish" aria-labelledby="finT">
            <h2 class="rd-h2" id="finT">Attendance to finish</h2>
            <div class="rd-sub">Your classes in the last 7 days where some students aren't marked yet. No credit is used until they're marked.</div>
            <?php foreach ($toFinish as $o): ?>
                <div class="rd-list-row">
                    <div class="rd-dblock"><div class="d1"><?php echo e(date('D', strtotime($o['date']))); ?></div><div class="d2"><?php echo e(date('j', strtotime($o['date']))); ?></div><div class="d3"><?php echo e(date('M', strtotime($o['date']))); ?></div></div>
                    <div class="rd-grow">
                        <div class="rd-title"><?php echo e($o['class_name']); ?> <?php echo $modeTag($o); ?></div>
                        <div class="rd-muted"><?php echo e(fmt_time12($o['start_time'])); ?> · <?php echo e($where($o)); ?> · <?php echo (int)$o['marked']; ?> of <?php echo (int)$o['booked']; ?> marked</div>
                    </div>
                    <a class="rd-btn rd-btn-primary" href="<?php echo e($viewUrl($o)); ?>">Finish attendance</a>
                </div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <!-- COMING UP -->
        <section class="rd-card" aria-labelledby="comT">
            <h2 class="rd-h2" id="comT">Coming up</h2>
            <div class="rd-sub">Classes you're teaching in the next 2 weeks, in-person and online.</div>
            <?php if (!$coming): ?>
                <div class="rd-muted" style="padding:16px 0 4px;">Nothing coming up. Pick a class from Open classes below.</div>
            <?php endif; ?>
            <?php $lastDate = null; foreach ($coming as $o): ?>
                <?php if ($o['date'] !== $lastDate): $lastDate = $o['date']; ?>
                    <div class="rd-group-label"><?php echo e(date('l, j M', strtotime($o['date']))); ?></div>
                <?php endif; ?>
                <div class="rd-list-row js-occ" data-session="<?php echo (int)$o['class_session_id']; ?>" data-date="<?php echo e($o['date']); ?>">
                    <div class="rd-time"><b><?php echo e(fmt_time12($o['start_time'])); ?></b><span class="rd-muted rd-small">to <?php echo e(fmt_time12($o['end_time'])); ?></span></div>
                    <div class="rd-grow">
                        <div class="rd-title"><?php echo e($o['class_name']); ?> <?php echo $modeTag($o); ?>
                            <?php if ((int)$o['usual_teacher_id'] === $teacherId): ?><span class="rd-tag rd-tag-ok">Your regular class</span><?php endif; ?>
                        </div>
                        <div class="rd-muted" style="margin-top:3px;"><?php echo e($where($o)); ?> · <?php echo e(n_students((int)$o['students'])); ?> · <?php echo e(n_teachers($o)); ?></div>
                    </div>
                    <div class="rd-acts js-acts">
                        <?php if (!empty($o['is_online']) && (int)$o['usual_teacher_id'] === $teacherId): ?>
                            <?php // Their own online class: nothing to release (no sign-up row) — it's theirs every week. ?>
                            <a class="rd-btn rd-btn-quiet" href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php?type=online">Manage</a>
                        <?php else: ?>
                            <button type="button" class="rd-btn rd-btn-quiet js-drop" data-label="<?php echo e($o['class_name'] . ' on ' . date('D j M', strtotime($o['date']))); ?>">Can't make it</button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>

        <!-- OPEN CLASSES -->
        <section class="rd-card" id="open" aria-labelledby="openT">
            <h2 class="rd-h2" id="openT">Open classes — need a teacher</h2>
            <div class="rd-sub">First come, first served. Sign up for one date, or every week. Classes that already have a teacher show here while a co-teacher place is free.</div>

            <div class="rd-pills" style="margin-top:16px;" role="group" aria-label="Week">
                <?php for ($w = 0; $w < 3; $w++):
                    $ws = date('Y-m-d', strtotime($weekStart . " +" . ($w * 7) . " days"));
                    $we = date('Y-m-d', strtotime($ws . ' +6 days'));
                    $lab = ['This week', 'Next week', 'Week after'][$w];
                ?>
                    <button type="button" class="rd-pill js-week" data-week="<?php echo $w; ?>" aria-pressed="<?php echo $w === 0 ? 'true' : 'false'; ?>"><?php echo $lab; ?> <span class="rd-pill-sub">· <?php echo e(date(date('M', strtotime($ws)) === date('M', strtotime($we)) ? 'j' : 'j M', strtotime($ws)) . '–' . date('j M', strtotime($we))); ?></span></button>
                <?php endfor; ?>
            </div>
            <div class="rd-pills" style="margin-top:10px;" role="group" aria-label="Branch">
                <button type="button" class="rd-pill js-branch" data-branch="" aria-pressed="true">All</button>
                <?php foreach (array_unique($branchNames) as $bName): ?>
                    <button type="button" class="rd-pill js-branch" data-branch="<?php echo e($bName); ?>" aria-pressed="false"><?php echo e($bName); ?></button>
                <?php endforeach; ?>
            </div>

            <div style="margin-top:12px;" id="openList">
                <?php foreach ($open as $o): ?>
                    <div class="rd-list-row js-occ js-open" data-week="<?php echo (int)$o['week']; ?>" data-branch="<?php echo e(!empty($o['is_online']) ? 'Online' : $o['branch_name']); ?>"
                         data-session="<?php echo (int)$o['class_session_id']; ?>" data-date="<?php echo e($o['date']); ?>" data-day="<?php echo e($dayFull($o['date'])); ?>">
                        <div class="rd-dblock"><div class="d1"><?php echo e(date('D', strtotime($o['date']))); ?></div><div class="d2"><?php echo e(date('j', strtotime($o['date']))); ?></div><div class="d3"><?php echo e(date('M', strtotime($o['date']))); ?></div></div>
                        <div class="rd-grow">
                            <div class="rd-title"><?php echo e($o['class_name']); ?> <?php echo $modeTag($o); ?>
                                <?php if ($o['date'] === $today): ?><span class="rd-tag rd-tag-now">Today</span><?php endif; ?>
                            </div>
                            <div class="rd-muted" style="margin-top:3px;"><?php echo e(fmt_time12($o['start_time'])); ?>–<?php echo e(fmt_time12($o['end_time'])); ?> · <?php echo e($where($o)); ?> · <?php echo e(n_students((int)$o['students'])); ?> · <?php echo e(n_teachers($o)); ?><?php if ($o['teacher_name']): ?> · <?php echo e($o['teacher_name']); ?> <?php echo count($o['teachers']) === 1 ? 'is' : 'are'; ?> teaching<?php elseif ($o['usual_teacher_name']): ?> · usually <?php echo e($o['usual_teacher_name']); ?><?php endif; ?></div>
                        </div>
                        <div class="rd-acts js-acts">
                            <?php if ($o['teacher_id'] !== null): ?><span class="rd-tag rd-tag-info"><?php echo (int)$o['teacher_room']; ?> co-teacher place<?php echo $o['teacher_room'] === 1 ? '' : 's'; ?> left</span><?php endif; ?>
                            <button type="button" class="rd-btn rd-btn-primary js-claim" data-label="<?php echo e($o['class_name'] . ' on ' . date('D j M', strtotime($o['date']))); ?>"><?php echo $o['teacher_id'] !== null ? 'Co-teach' : "I'll teach"; ?></button>
                            <button type="button" class="rd-btn rd-btn-ghost js-weekly">Every <?php echo e($dayFull($o['date'])); ?></button>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div class="rd-list-row rd-muted js-empty" hidden>Every class in this view has a teacher. Nothing to pick up.</div>
            </div>

            <?php if ($others): ?>
            <details style="margin-top:14px;border-top:1px solid var(--border-light);padding-top:12px;">
                <summary class="rd-btn rd-btn-ghost" style="list-style:none;">Show classes other teachers are teaching (<?php echo count($others); ?>)</summary>
                <?php foreach ($others as $o): ?>
                    <div class="rd-list-row js-other" data-week="<?php echo (int)$o['week']; ?>">
                        <div class="rd-dblock"><div class="d1"><?php echo e(date('D', strtotime($o['date']))); ?></div><div class="d2"><?php echo e(date('j', strtotime($o['date']))); ?></div><div class="d3"><?php echo e(date('M', strtotime($o['date']))); ?></div></div>
                        <div class="rd-grow">
                            <div class="rd-title"><?php echo e($o['class_name']); ?> <?php echo $modeTag($o); ?></div>
                            <div class="rd-muted"><?php echo e(fmt_time12($o['start_time'])); ?>–<?php echo e(fmt_time12($o['end_time'])); ?> · <?php echo e($where($o)); ?> · <?php echo e(n_teachers($o)); ?></div>
                        </div>
                        <div class="rd-muted" style="font-weight:600;"><?php echo e($o['teacher_name']); ?> <?php echo count($o['teachers']) === 1 ? 'is' : 'are'; ?> teaching</div>
                    </div>
                <?php endforeach; ?>
            </details>
            <?php endif; ?>
        </section>
    </div>

<script>
(function () {
    var TID = <?php echo (int)$teacherId; ?>;
    var SET = '<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php';
    var REL = '<?php echo BASE_URL; ?>/modules/admin/attendance/release-teacher.php';
    var CLOCK = '<?php echo BASE_URL; ?>/modules/teacher/clock.php';
    var TODAY = '<?php echo e($today); ?>';

    function claim(s, d) { return rdPost(SET, { class_session_id: s, date: d, teacher_id: TID }); }
    function release(s, d) { return rdPost(REL, { class_session_id: s, date: d }); }
    // Reload onto the Today card (where the new class now sits with Check in), with msg as a toast.
    function toToday(msg) {
        var u = new URL(window.location.href);
        u.searchParams.set('rd_msg', msg);
        u.hash = 'todayT';
        window.location.href = u.href;
    }

    // Week / branch filters for Open classes.
    var week = '0', branch = '';
    function applyFilters() {
        var shown = 0;
        document.querySelectorAll('.js-open').forEach(function (row) {
            var ok = row.getAttribute('data-week') === week && (!branch || row.getAttribute('data-branch') === branch) && !row.classList.contains('is-taken');
            row.hidden = !ok;
            if (ok) { shown++; }
        });
        document.querySelector('.js-empty').hidden = shown > 0;
    }
    document.querySelectorAll('.js-week').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.js-week').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
            b.setAttribute('aria-pressed', 'true'); week = b.getAttribute('data-week'); applyFilters();
        });
    });
    document.querySelectorAll('.js-branch').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.js-branch').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
            b.setAttribute('aria-pressed', 'true'); branch = b.getAttribute('data-branch'); applyFilters();
        });
    });
    applyFilters();

    function markTaken(row, text) {
        row.classList.add('is-taken');
        row.querySelector('.js-acts').innerHTML = '<span class="rd-tag rd-tag-ok">' + text + '</span>';
    }
    function restore(row, html) {
        row.classList.remove('is-taken');
        row.querySelector('.js-acts').innerHTML = html;
        applyFilters();
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('.js-claim, .js-weekly, .js-drop, .js-clock');
        if (!btn) { return; }
        var row = btn.closest('.js-occ');

        if (btn.classList.contains('js-clock')) {
            // Location-checked: opens the map sheet, then clocks in / out.
            btn.disabled = true;
            rdClock(btn.getAttribute('data-action'), btn.getAttribute('data-session'), btn.getAttribute('data-date'))
                .then(function (d) {
                    btn.disabled = false;
                    if (d && d.ok) { rdReloadWithMsg(d.message); }
                });
            return;
        }

        var s = row.getAttribute('data-session'), d = row.getAttribute('data-date');
        var actsHtml = row.querySelector('.js-acts').innerHTML;

        if (btn.classList.contains('js-claim')) {
            btn.disabled = true;
            claim(s, d).then(function (r) {
                if (!r.ok) { btn.disabled = false; rdToast(r.error || 'Could not sign up.'); return; }
                // A class today belongs under Today with its Check in button.
                if (d === TODAY) { toToday('You’re teaching ' + btn.getAttribute('data-label') + '. It’s under Today — check in when you start.'); return; }
                markTaken(row, '✓ You’re teaching');
                rdToast('You’re teaching ' + btn.getAttribute('data-label') + '.', function () {
                    release(s, d).then(function (u) { if (u.ok) { restore(row, actsHtml); } else { rdToast(u.error || 'Could not undo.'); } });
                });
            });
        } else if (btn.classList.contains('js-weekly')) {
            var day = row.getAttribute('data-day');
            var rows = Array.prototype.filter.call(document.querySelectorAll('.js-open'), function (r) {
                return r.getAttribute('data-session') === s && !r.classList.contains('is-taken') && r.getAttribute('data-date') >= d;
            });
            btn.disabled = true;
            var done = [], htmls = rows.map(function (r) { return r.querySelector('.js-acts').innerHTML; });
            rows.reduce(function (p, r) {
                return p.then(function () {
                    return claim(s, r.getAttribute('data-date')).then(function (res) { if (res.ok) { done.push(r); markTaken(r, '✓ You’re teaching'); } });
                });
            }, Promise.resolve()).then(function () {
                if (!done.length) { btn.disabled = false; rdToast('Those dates were already taken.'); return; }
                var msg = 'You’re teaching every ' + day + ' — ' + done.length + ' date' + (done.length > 1 ? 's' : '') + ' added.';
                if (done.some(function (r) { return r.getAttribute('data-date') === TODAY; })) {
                    toToday(msg + ' Today’s class is under Today — check in when you start.');
                    return;
                }
                rdToast(msg, function () {
                    done.forEach(function (r) {
                        release(s, r.getAttribute('data-date')).then(function () { restore(r, htmls[rows.indexOf(r)]); });
                    });
                });
            });
        } else if (btn.classList.contains('js-drop')) {
            if (!confirm('Give up ' + btn.getAttribute('data-label') + '? It goes back to Open classes for another teacher.')) { return; }
            btn.disabled = true;
            release(s, d).then(function (r) {
                if (!r.ok) { btn.disabled = false; rdToast(r.error || 'Could not release.'); return; }
                row.style.opacity = '.5';
                row.querySelector('.js-acts').innerHTML = '<span class="rd-tag rd-tag-neutral">Released</span>';
                rdToast('Released ' + btn.getAttribute('data-label') + '. It’s now in Open classes.', function () {
                    claim(s, d).then(function (u) { if (u.ok) { row.style.opacity = ''; row.querySelector('.js-acts').innerHTML = actsHtml; } else { rdToast(u.error || 'Someone else took it.'); } });
                });
            });
        }
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
