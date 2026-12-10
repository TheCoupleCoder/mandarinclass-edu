<?php
/**
 * Attendance board (portal redesign) — every class on one day, who is teaching
 * it and whether attendance is done. Opens on today across all branches (a
 * branch admin is fixed to their branch; a teacher sees their own branches).
 *
 *   ‹ day ›, Today, a date picker, branch pills, "only show classes that need
 *   something". A class with no teacher can be assigned right on its card
 *   (set-teacher.php; a teacher can sign themselves up). Classes marked "not
 *   held" and replacement (makeup) classes on the day are shown too. Underneath:
 *   classes earlier this week whose attendance still isn't finished.
 */
require_once __DIR__ . '/../../../includes/auth.php';
$pageTitle = current_user_role() === ROLE_BRANCH_ADMIN ? 'Classes & attendance' : 'Attendance';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('module_attendance');
require_permission('view', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_bookings_table($pdo);

$isTeacher = current_user_role() === ROLE_TEACHER;
$myTid = $isTeacher ? teacher_id_for_user($pdo, (int)$_SESSION['user_id']) : null;
if ($isTeacher && !$myTid) {
    render_error_page('Teacher profile not found.', 404);
}

$today = app_today();
$date = $_GET['date'] ?? $today;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
    $date = $today;
}
$prev = date('Y-m-d', strtotime($date . ' -1 day'));
$next = date('Y-m-d', strtotime($date . ' +1 day'));

// Branches this user may look at.
if ($isTeacher) {
    $allowed = teacher_branch_ids($pdo, $myTid);
} elseif (is_branch_scoped()) {
    $allowed = current_branch_ids(); // one or several; [] = none
} else {
    $allowed = null; // every branch
}
$bp = [];
$bSql = "SELECT id, branch_name FROM branches WHERE status = 'ACTIVE'";
if ($allowed !== null) {
    $bSql .= $allowed ? ' AND id IN (' . implode(',', array_map('intval', $allowed)) . ')' : ' AND 1 = 0';
}
$branchList = $pdo->query($bSql . ' ORDER BY branch_name')->fetchAll();
$branchFilter = (int)($_GET['branch_id'] ?? 0);
if ($branchFilter && $allowed !== null && !in_array($branchFilter, $allowed, true)) {
    $branchFilter = 0;
}
$scope = $branchFilter ? [$branchFilter] : $allowed;

// Regular occurrences on the day (cancelled ones are added back below as "not held").
$cards = [];
foreach (teaching_occurrences($pdo, $date, $date, $scope) as $o) {
    $o['kind'] = 'regular';
    $cards[] = $o;
}
$scopeSql = $scope === null ? '' : ($scope ? ' AND c.branch_id IN (' . implode(',', array_map('intval', $scope)) . ')' : ' AND 1 = 0');
$cStmt = $pdo->prepare("
    SELECT csc.class_session_id, csc.reason, cs.start_time, cs.end_time, c.id AS class_id, c.class_name, c.branch_id,
           b.branch_name, COALESCE(c.is_online, 0) AS is_online
    FROM class_session_cancellations csc
    JOIN class_sessions cs ON cs.id = csc.class_session_id JOIN classes c ON c.id = cs.class_id JOIN branches b ON b.id = c.branch_id
    WHERE csc.session_date = :d $scopeSql
");
$cStmt->execute(['d' => $date]);
foreach ($cStmt->fetchAll() as $r) {
    $r['kind'] = 'notheld';
    $r['date'] = $date;
    $r['teacher_id'] = null;
    $r['teacher_name'] = null;
    $r['teachers'] = [];
    $r['teacher_ids'] = [];
    $r['teacher_room'] = 0;
    $cards[] = $r;
}
$rStmt = $pdo->prepare("
    SELECT r.original_class_session_id AS class_session_id, r.start_time, r.end_time, r.original_date,
           c.id AS class_id, c.class_name, c.branch_id, b.branch_name, COALESCE(c.is_online, 0) AS is_online
    FROM class_session_replacements r
    JOIN classes c ON c.id = r.class_id JOIN branches b ON b.id = c.branch_id
    WHERE r.replacement_date = :d $scopeSql
");
$rStmt->execute(['d' => $date]);
foreach ($rStmt->fetchAll() as $r) {
    $r['kind'] = 'makeup';
    $r['date'] = $date;
    $ts = get_session_teachers($pdo, (int)$r['class_session_id'], $date);
    $r['teachers'] = $ts;
    $r['teacher_ids'] = array_map(fn($t) => (int)$t['teacher_id'], $ts);
    $r['teacher_id'] = $ts ? (int)$ts[0]['teacher_id'] : null;
    $r['teacher_name'] = $ts ? session_teacher_names($ts) : null;
    $r['teacher_limit'] = session_teacher_limit($pdo, (int)$r['class_session_id']);
    $r['teacher_room'] = max(0, $r['teacher_limit'] - count($ts));
    $cards[] = $r;
}
usort($cards, fn($a, $b) => strcmp($a['start_time'] . $a['class_name'], $b['start_time'] . $b['class_name']));

$counts = occurrence_student_counts($pdo, $cards);
$marks = [];
$mStmt = $pdo->prepare("SELECT class_session_id, COUNT(*) n FROM attendance WHERE DATE(attendance_date) = :d GROUP BY class_session_id");
$mStmt->execute(['d' => $date]);
foreach ($mStmt->fetchAll() as $r) {
    $marks[(int)$r['class_session_id']] = (int)$r['n'];
}

$branchTeachers = [];
$needCount = 0;
$nowTime = date('H:i:s', app_now());
foreach ($cards as &$c) {
    $booked = $counts[$c['class_session_id'] . '|' . $date] ?? 0;
    $m = $marks[(int)$c['class_session_id']] ?? 0;
    $started = $date < $today || ($date === $today && $c['start_time'] <= $nowTime);
    if ($c['kind'] === 'notheld') {
        $c['st'] = ['Not held · ' . session_cancellation_label((string)$c['reason']), 'rd-tag-neutral'];
        $c['needs'] = false;
    } else {
        if ($booked === 0) {
            $c['st'] = ['No students', 'rd-tag-neutral'];
        } elseif ($m >= $booked) {
            $c['st'] = ['Done · ' . $m . '/' . $booked, 'rd-tag-ok'];
        } elseif ($m > 0) {
            $c['st'] = [$m . ' of ' . $booked . ' marked', 'rd-tag-warn'];
        } else {
            $c['st'] = ['Not taken', $started ? 'rd-tag-bad' : 'rd-tag-neutral'];
        }
        $c['needs'] = $c['teacher_id'] === null || ($started && $booked > 0 && $m < $booked);
    }
    $c['booked'] = $booked;
    if ($c['needs']) {
        $needCount++;
    }
    $bid = (int)$c['branch_id'];
    if (!$isTeacher && !isset($branchTeachers[$bid])) {
        $branchTeachers[$bid] = teachers_for_branch($pdo, $bid);
    }
}
unset($c);

// Earlier this week, still unfinished.
$weekStart = getSessionDateForSelectedWeek($today, 'MONDAY');
$earlier = [];
if ($today > $weekStart) {
    // Several branches: fetch all, the $allowed check below narrows it.
    $gapBranch = $branchFilter ?: (is_branch_scoped() && count($allowed) === 1 ? $allowed[0] : null);
    foreach (get_missing_attendance($pdo, $weekStart, date('Y-m-d', strtotime($today . ' -1 day')), $gapBranch) as $g) {
        if ($allowed !== null && !in_array((int)$g['branch_id'], $allowed, true)) {
            continue;
        }
        $earlier[$g['class_session_id'] . '|' . $g['session_date']] = $g;
    }
}

$canAssign = can('create', 'module_attendance');
$qs = static function (array $over): string {
    $q = array_merge($_GET, $over);
    return '?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null && $v !== 0));
};

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1><?php echo e($pageTitle); ?></h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-muted">Every class on the day, who's teaching and whether attendance is done.</div>

        <div class="rd-card rd-row rd-between" style="padding:12px 14px;">
            <div class="rd-stepper">
                <a class="rd-step" href="<?php echo e($qs(['date' => $prev])); ?>" aria-label="Previous day"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></a>
                <div class="rd-step-label" aria-live="polite"><?php echo $date === $today ? 'Today · ' : ''; ?><?php echo e(date('D j M', strtotime($date))); ?></div>
                <a class="rd-step" href="<?php echo e($qs(['date' => $next])); ?>" aria-label="Next day"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></a>
                <?php if ($date !== $today): ?><a class="rd-btn rd-btn-ghost" href="<?php echo e($qs(['date' => ''])); ?>">Today</a><?php endif; ?>
                <form method="get" style="margin:0;">
                    <?php if ($branchFilter): ?><input type="hidden" name="branch_id" value="<?php echo $branchFilter; ?>"><?php endif; ?>
                    <label class="rd-sr" for="dp">Go to date</label>
                    <input id="dp" type="date" name="date" class="rd-input" value="<?php echo e($date); ?>" style="width:auto;" onchange="this.form.submit()">
                </form>
            </div>
            <?php if (count($branchList) > 1): ?>
            <div class="rd-pills" role="group" aria-label="Branch">
                <a class="rd-pill <?php echo !$branchFilter ? 'is-on' : ''; ?>" href="<?php echo e($qs(['branch_id' => ''])); ?>"><?php echo $isTeacher ? 'All my branches' : 'All branches'; ?></a>
                <?php foreach ($branchList as $b): ?>
                    <a class="rd-pill <?php echo $branchFilter === (int)$b['id'] ? 'is-on' : ''; ?>" href="<?php echo e($qs(['branch_id' => (int)$b['id']])); ?>"><?php echo e($b['branch_name']); ?></a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="rd-row rd-between">
            <div class="rd-muted"><?php echo count($cards); ?> class<?php echo count($cards) === 1 ? '' : 'es'; ?> · <?php echo $needCount; ?> need attention</div>
            <label class="rd-check" style="font-weight:600;"><input type="checkbox" id="onlyNeeds"> Only show classes that need something</label>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:14px;" id="cards">
            <?php foreach ($cards as $c):
                $url = BASE_URL . '/modules/admin/attendance/view.php?class_session_id=' . (int)$c['class_session_id'] . '&date=' . urlencode($date);
                $done = $c['st'][1] === 'rd-tag-ok';
            ?>
            <div class="rd-card rd-stack js-card <?php echo $c['needs'] ? 'rd-card-alert' : ''; ?>" data-needs="<?php echo $c['needs'] ? '1' : '0'; ?>" style="gap:10px;padding:16px 18px;">
                <div class="rd-row rd-between" style="align-items:flex-start;flex-wrap:nowrap;">
                    <div>
                        <div class="rd-title"><?php echo e(fmt_time12($c['start_time'])); ?> · <?php echo e($c['class_name']); ?></div>
                        <div class="rd-muted rd-small"><?php echo e(!empty($c['is_online']) ? 'Online' : $c['branch_name']); ?> · <?php echo (int)$c['booked']; ?> booked<?php if ($c['kind'] !== 'notheld'): ?> · <?php echo e(n_teachers($c)); ?><?php endif; ?>
                            <?php if ($c['kind'] === 'makeup'): ?> · <span class="rd-tag rd-tag-info">Replacement for <?php echo e(date('j M', strtotime($c['original_date']))); ?></span><?php endif; ?></div>
                    </div>
                    <span class="rd-tag <?php echo $c['st'][1]; ?>"><?php echo e($c['st'][0]); ?></span>
                </div>
                <?php if ($c['kind'] !== 'notheld'): ?>
                    <?php $amOn = $isTeacher && in_array((int)$myTid, $c['teacher_ids'], true); ?>
                    <?php if ($c['teacher_id']): ?>
                        <div style="font-size:14px;"><?php echo count($c['teachers']) > 1 ? 'Teachers' : 'Teacher'; ?>: <strong><?php echo e($c['teacher_name']); ?></strong></div>
                    <?php endif; ?>
                    <?php if ($canAssign && !$isTeacher && $c['teacher_room'] > 0): ?>
                        <div class="rd-row js-assign" data-session="<?php echo (int)$c['class_session_id']; ?>" data-date="<?php echo e($date); ?>" style="gap:8px;">
                            <label class="rd-sr" for="as<?php echo (int)$c['class_session_id']; ?>">Teacher for <?php echo e($c['class_name']); ?></label>
                            <select id="as<?php echo (int)$c['class_session_id']; ?>" class="rd-input js-asel" style="flex:1 1 150px;width:auto;">
                                <option value=""><?php echo $c['teacher_id'] ? 'Add a co-teacher…' : 'No teacher — choose…'; ?></option>
                                <?php foreach ($branchTeachers[(int)$c['branch_id']] ?? [] as $t): if (in_array((int)$t['id'], $c['teacher_ids'], true)) continue; ?><option value="<?php echo (int)$t['id']; ?>"><?php echo e($t['full_name']); ?></option><?php endforeach; ?>
                            </select>
                            <button type="button" class="rd-btn rd-btn-primary js-ago" disabled><?php echo $c['teacher_id'] ? 'Add' : 'Assign'; ?></button>
                        </div>
                    <?php elseif ($isTeacher && $canAssign && !$amOn && $c['teacher_room'] > 0): ?>
                        <div class="rd-row js-assign" data-session="<?php echo (int)$c['class_session_id']; ?>" data-date="<?php echo e($date); ?>">
                            <?php if (!$c['teacher_id']): ?><span class="rd-tag rd-tag-warn">No teacher yet</span><?php endif; ?>
                            <button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-self" data-teacher="<?php echo (int)$myTid; ?>"><?php echo $c['teacher_id'] ? 'Co-teach' : "I'll teach"; ?></button>
                        </div>
                    <?php elseif (!$c['teacher_id']): ?>
                        <div><span class="rd-tag rd-tag-warn">No teacher yet</span></div>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="rd-row" style="gap:8px;">
                    <a class="rd-btn <?php echo ($done || $c['kind'] === 'notheld') ? 'rd-btn-ghost' : 'rd-btn-primary'; ?>" href="<?php echo e($url); ?>"><?php echo $c['kind'] === 'notheld' ? 'Open' : ($done ? 'View register' : (can('create', 'module_attendance') ? 'Open register' : 'View register')); ?></a>
                    <?php if ($c['kind'] === 'regular' && !$done && can('create', 'module_attendance')): ?><a class="rd-btn rd-btn-ghost" href="<?php echo e($url); ?>#ttT">Not held…</a><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if (!$cards): ?><div class="rd-card rd-muted" style="text-align:center;padding:30px;">No classes on this day.</div><?php endif; ?>
        <div class="rd-card rd-muted js-none" hidden style="text-align:center;padding:30px;">Nothing needs attention here.</div>

        <?php if ($earlier): ?>
        <section class="rd-card">
            <div class="rd-title">Earlier this week, still not done</div>
            <div class="rd-row" style="margin-top:10px;gap:8px;">
                <?php foreach (array_slice($earlier, 0, 12) as $g): ?>
                    <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo (int)$g['class_session_id']; ?>&date=<?php echo e($g['session_date']); ?>"><?php echo e(date('D j M', strtotime($g['session_date']))); ?> · <?php echo e($g['class_name']); ?></a>
                <?php endforeach; ?>
                <?php if (!$isTeacher && can('view', 'module_reports')): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/reports/attendance-report.php#missing-attendance">Full list in Reports →</a><?php endif; ?>
            </div>
        </section>
        <?php endif; ?>
    </div>
<script>
(function () {
    var SET = '<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php';
    var only = document.getElementById('onlyNeeds');
    try { only.checked = localStorage.getItem('rdAttOnlyNeeds') === '1'; } catch (e) {}
    if (/[?&]need=1(&|$)/.test(location.search)) { only.checked = true; }
    function apply() {
        var shown = 0;
        document.querySelectorAll('.js-card').forEach(function (c) {
            var ok = !only.checked || c.getAttribute('data-needs') === '1';
            c.hidden = !ok; if (ok) { shown++; }
        });
        var none = document.querySelector('.js-none');
        if (none) { none.hidden = !(only.checked && shown === 0 && document.querySelectorAll('.js-card').length); }
        try { localStorage.setItem('rdAttOnlyNeeds', only.checked ? '1' : '0'); } catch (e) {}
    }
    only.addEventListener('change', apply); apply();

    document.querySelectorAll('.js-assign').forEach(function (row) {
        var sel = row.querySelector('.js-asel'), go = row.querySelector('.js-ago'), self = row.querySelector('.js-self');
        if (sel) { sel.addEventListener('change', function () { go.disabled = !sel.value; }); }
        function assign(tid, btn) {
            btn.disabled = true;
            rdPost(SET, { class_session_id: row.getAttribute('data-session'), date: row.getAttribute('data-date'), teacher_id: tid }).then(function (r) {
                if (!r.ok) { btn.disabled = false; rdToast(r.error || 'Could not assign.'); return; }
                rdToast(r.teacher_name + ' will teach this class.');
                rdReloadSoon(800);
            });
        }
        if (go) { go.addEventListener('click', function () { assign(sel.value, go); }); }
        if (self) { self.addEventListener('click', function () { assign(self.getAttribute('data-teacher'), self); }); }
    });
})();
</script>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
