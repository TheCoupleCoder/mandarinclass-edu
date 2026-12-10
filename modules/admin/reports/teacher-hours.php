<?php
/**
 * Teacher hours report (new, portal redesign) — classes taught and hours per
 * teacher for a month, from each teacher's own check-in / check-out, with late
 * starts, missing check-outs and times edited after the day. Every class is
 * listed underneath (paginated). Download as CSV (teachers/hours-export.php).
 *
 * Print / PDF (?print=1) is a table document: the per-teacher table with its
 * totals, then a timesheet with every class grouped by teacher (oldest first)
 * and a subtotal row per teacher. The on-screen tiles are left off the paper.
 *
 * On screen, a teacher's name narrows the report to that teacher, and a class
 * row opens its check-in / check-out details. Admins with attendance rights get
 * an Edit button per class to correct the times in place, without leaving the
 * report (modules/teacher/clock.php, action=set → ADMIN).
 */
$pageTitle = 'Teacher Attendance Report';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo);

$current = date('Y-m', app_now());
$month = $_GET['month'] ?? $current;
if (!preg_match('/^\d{4}-\d{2}$/', $month) || $month > $current) {
    $month = $current;
}
$start = $month . '-01';
$end = min(date('Y-m-t', strtotime($start)), app_today());
$teacherFilter = (int)($_GET['teacher_id'] ?? 0);
$branchFilter = (int)($_GET['branch_id'] ?? 0);
if (is_branch_scoped()) {
    // One of their own branches, or all of theirs (0 below). No branch
    // set = sees nothing (never "every branch").
    $branchFilter = in_array($branchFilter, current_branch_ids(), true) ? $branchFilter : 0;
}

$p = [];
$sql = "SELECT t.id, t.employee_code, u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.status = 'ACTIVE'";
if ($branchFilter || is_branch_scoped()) {
    $sql .= " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE "
        . branch_scope_in('branch_id', $branchFilter ? [$branchFilter] : (current_branch_ids() ?: [0]), $p, 'b') . ")";
}
$q = $pdo->prepare($sql . " ORDER BY u.full_name");
$q->execute($p);
$allTeachers = $q->fetchAll();
$branches = selectable_branches($pdo);

$perTeacher = [];
$allRows = [];
$tot = ['mins' => 0, 'classes' => 0, 'late' => 0, 'fix' => 0, 'edited' => 0, 'covered' => 0];
$tableTot = $tot;
// On screen the Per teacher table always lists every teacher (the picked one
// highlighted) so the admin can hop between them; the teacher filter narrows
// the tiles and the class list. The PDF keeps to the picked teacher only.
$isPrint = ($_GET['print'] ?? '') === '1';
foreach ($allTeachers as $t) {
    $picked = !$teacherFilter || (int)$t['id'] === $teacherFilter;
    if (!$picked && $isPrint) {
        continue;
    }
    $row = ['id' => (int)$t['id'], 'name' => $t['full_name'], 'code' => $t['employee_code'], 'mins' => 0, 'classes' => 0, 'late' => 0, 'fix' => 0, 'edited' => 0, 'covered' => 0];
    foreach (teacher_hours_log($pdo, (int)$t['id'], $start, $end, is_branch_scoped() ? ($branchFilter ? [$branchFilter] : (current_branch_ids() ?: [0])) : null) as $r) {
        $row['mins'] += $r['minutes'];
        $row['classes'] += $r['minutes'] > 0 ? 1 : 0;
        $row['late'] += $r['status'] === 'late' ? 1 : 0;
        $row['fix'] += in_array($r['status'], ['missing', 'noclock'], true) ? 1 : 0;
        $row['edited'] += !empty($r['clock']['edited_late']) ? 1 : 0;
        $row['covered'] += $r['status'] === 'covered' ? 1 : 0;
        $r['teacher'] = $t['full_name'];
        $r['teacher_id'] = (int)$t['id'];
        $r['teacher_code'] = $t['employee_code'];
        if ($picked) {
            $allRows[] = $r;
        }
    }
    foreach ($tot as $k => $v) {
        $tot[$k] += $picked ? $row[$k] : 0;
        $tableTot[$k] += $row[$k];
    }
    $row['picked'] = $teacherFilter && $picked;
    $perTeacher[] = $row;
}
usort($perTeacher, fn($a, $b) => $b['mins'] <=> $a['mins']);
usort($allRows, fn($a, $b) => strcmp($b['date'] . $b['start_time'], $a['date'] . $a['start_time']));

$perPage = 15;
$total = count($allRows);
$totalPages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
// The PDF (?print=1) takes every class taught, not just the page on screen.
$pageRows = $isPrint ? $allRows : array_slice($allRows, ($page - 1) * $perPage, $perPage);

// PDF timesheet: every class grouped by teacher (A–Z), oldest date first.
$timesheet = [];
if ($isPrint) {
    $sorted = $allRows;
    usort($sorted, fn($a, $b) => strcasecmp($a['teacher'], $b['teacher']) ?: strcmp($a['date'] . $a['start_time'], $b['date'] . $b['start_time']));
    foreach ($sorted as $r) {
        $timesheet[$r['teacher']][] = $r;
    }
}

$canEditTimes = can('create', 'module_attendance');
$canHistory = can('view', 'module_teachers');
$teacherUrl = static fn(int $teacherId) => '?' . http_build_query(array_merge(array_diff_key($_GET, ['page' => 1]), ['teacher_id' => $teacherId])) . '#classes';
$historyUrl = static fn(int $teacherId) => BASE_URL . '/modules/admin/teachers/clock-history.php?' . http_build_query(['teacher_id' => $teacherId, 'month' => $month]);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div><a href="index.php" class="rd-back">← Reports</a><h1>Teacher Attendance Report</h1></div>
    </div>
    <div class="page-content rd-stack">
        <?php
        require_once __DIR__ . '/../../../includes/report_export.php';
        echo report_print_head('Teacher Attendance Report — Check-in & hours', array_filter([
            'Month'   => date('F Y', strtotime($start)),
            'Branch'  => $branchFilter ? (string)$pdo->query('SELECT branch_name FROM branches WHERE id = ' . (int)$branchFilter)->fetchColumn() : (is_branch_scoped() ? (current_branch_name() ?? 'No branch') : 'All branches'),
            'Teacher' => $teacherFilter ? (string)$pdo->query('SELECT u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = ' . (int)$teacherFilter)->fetchColumn() : 'All teachers',
        ]));
        $reportTab = 'hours';
        require __DIR__ . '/../../../includes/partials/teacher_report_tabs.php';
        ?>
        <div class="rd-row rd-between no-print">
            <div class="rd-muted">From each teacher's own check-in and check-out — never from when students came or left.</div>
            <div class="rd-row">
                <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/teachers/hours-export.php?month=<?php echo e($month); ?>">Download CSV</a>
                <a class="rd-btn rd-btn-ghost" href="?<?php echo e(http_build_query(array_merge(array_diff_key($_GET, ['page' => 1]), ['print' => '1']))); ?>" target="_blank" rel="noopener">Print / PDF</a>
            </div>
        </div>

        <form method="get" class="rd-card rd-filters" style="padding:16px 18px;">
            <div class="rd-field"><label for="m">Month</label><input id="m" type="month" name="month" class="rd-input" max="<?php echo e($current); ?>" value="<?php echo e($month); ?>"></div>
            <?php if (!is_branch_scoped() || count($branches) > 1): ?>
            <div class="rd-field"><label for="b">Branch</label><select id="b" name="branch_id" class="rd-input"><option value=""><?php echo is_branch_scoped() ? 'All my branches' : 'All branches'; ?></option>
                <?php foreach ($branches as $b): ?><option value="<?php echo (int)$b['id']; ?>" <?php echo $branchFilter === (int)$b['id'] ? 'selected' : ''; ?>><?php echo e($b['branch_name']); ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <div class="rd-field"><label for="t">Teacher</label><select id="t" name="teacher_id" class="rd-input"><option value="">All teachers</option>
                <?php foreach ($allTeachers as $t): ?><option value="<?php echo (int)$t['id']; ?>" <?php echo $teacherFilter === (int)$t['id'] ? 'selected' : ''; ?>><?php echo e($t['full_name']); ?></option><?php endforeach; ?></select></div>
            <div class="rd-row"><button type="submit" class="rd-btn rd-btn-dark">Filter</button><a class="rd-link" href="?">Reset</a></div>
        </form>

        <div class="rd-tiles">
            <div class="rd-tile"><div class="rd-muted">Hours taught</div><div class="rd-tile-v"><?php echo e(fmt_hours($tot['mins'])); ?></div></div>
            <div class="rd-tile"><div class="rd-muted">Classes taught</div><div class="rd-tile-v"><?php echo (int)$tot['classes']; ?></div></div>
            <div class="rd-tile"><div class="rd-muted">Late starts</div><div class="rd-tile-v"><?php echo (int)$tot['late']; ?></div><div class="rd-muted rd-small">Checked in over 10 min late</div></div>
            <div class="rd-tile <?php echo $tot['fix'] ? 'rd-tile-warn' : ''; ?>"><div class="rd-muted">Need fixing</div><div class="rd-tile-v"><?php echo (int)$tot['fix']; ?></div><div class="rd-muted rd-small">No check-in or check-out</div></div>
        </div>

        <section class="rd-card">
            <h2 class="rd-h2">Per teacher</h2>
            <div class="rd-table-wrap" style="margin-top:10px;"><table class="rd-table" style="min-width:760px;">
                <thead><tr><th>Teacher</th><th class="rd-r">Classes</th><th class="rd-r">Hours</th><th class="rd-r">Late starts</th><th class="rd-r">Need fixing</th><th class="rd-r">Edited after the day</th><th class="rd-r">Covered by others</th></tr></thead>
                <tbody>
                <?php foreach ($perTeacher as $r): ?>
                    <tr<?php echo $r['picked'] ? ' style="background:var(--rd-info-bg);"' : ''; ?>><td style="font-weight:600;"><a class="rd-link" href="<?php echo e($teacherUrl($r['id'])); ?>" title="Show <?php echo e($r['name']); ?>'s classes below"><?php echo e($r['name']); ?></a> <span class="rd-muted rd-small"><?php echo e($r['code']); ?></span><?php if ($r['picked']): ?> <span class="rd-tag rd-tag-info">Showing below</span><?php endif; ?><?php if (!$r['classes'] && !$r['fix']): ?> <span class="rd-tag rd-tag-neutral">No classes</span><?php endif; ?></td>
                        <td class="rd-r"><?php echo (int)$r['classes']; ?></td><td class="rd-r" style="font-weight:700;"><?php echo e(fmt_hours($r['mins'])); ?></td>
                        <td class="rd-r"><?php echo (int)$r['late']; ?></td><td class="rd-r"><?php echo $r['fix'] ? '<span class="rd-tag rd-tag-warn">' . (int)$r['fix'] . '</span>' : '0'; ?></td>
                        <td class="rd-r"><?php echo (int)$r['edited']; ?></td><td class="rd-r"><?php echo (int)$r['covered']; ?></td></tr>
                <?php endforeach; ?>
                <?php if (!$perTeacher): ?><tr><td colspan="7" class="rd-muted">No teachers match.</td></tr><?php endif; ?>
                </tbody>
                <tfoot><tr><td>Total</td><td class="rd-r"><?php echo (int)$tableTot['classes']; ?></td><td class="rd-r"><?php echo e(fmt_hours($tableTot['mins'])); ?></td><td class="rd-r"><?php echo (int)$tableTot['late']; ?></td><td class="rd-r"><?php echo (int)$tableTot['fix']; ?></td><td class="rd-r"><?php echo (int)$tableTot['edited']; ?></td><td class="rd-r"><?php echo (int)$tableTot['covered']; ?></td></tr></tfoot>
            </table></div>
            <div class="rd-muted rd-small" style="margin-top:8px;">Pay amounts aren't shown — waiting on how teachers are paid (per hour or per class).</div>
        </section>

        <?php if ($isPrint): ?>
        <section class="rd-card">
            <h2 class="rd-h2">Timesheet — every class taught</h2>
            <table class="rd-table rph-timesheet">
                <thead><tr><th>Date</th><th>Class</th><th>Where</th><th>Scheduled</th><th>Check-in</th><th>Check-out</th><th class="rd-r">Hours</th><th>Status</th></tr></thead>
                <tbody>
                <?php if (!$timesheet): ?><tr><td colspan="8" class="rd-muted">No classes in this month.</td></tr><?php endif; ?>
                <?php foreach ($timesheet as $name => $rows):
                    $subMins = array_sum(array_column($rows, 'minutes'));
                    $subTaught = count(array_filter($rows, fn($r) => $r['minutes'] > 0));
                ?>
                    <tr class="rph-group"><td colspan="8"><?php echo e($name); ?><?php if ($rows[0]['teacher_code']): ?> <span class="rd-small"><?php echo e($rows[0]['teacher_code']); ?></span><?php endif; ?></td></tr>
                    <?php foreach ($rows as $r): [$lab] = teacher_hours_status($r['status']); ?>
                        <tr><td style="white-space:nowrap;"><?php echo e(date('D j M', strtotime($r['date']))); ?></td>
                            <td><?php echo e($r['class_name']); ?></td>
                            <td><?php echo e($r['is_online'] ? 'Online' : $r['branch_name']); ?></td>
                            <td style="white-space:nowrap;"><?php echo e(fmt_time12($r['start_time'])); ?> – <?php echo e(fmt_time12($r['end_time'])); ?></td>
                            <td><?php echo e($r['check_in'] ? fmt_time12($r['check_in']) : '—'); ?></td>
                            <td><?php echo e($r['check_out'] ? fmt_time12($r['check_out']) : '—'); ?></td>
                            <td class="rd-r"><?php echo $r['minutes'] ? e(number_format($r['minutes'] / 60, 1)) : '—'; ?></td>
                            <td><?php echo e($lab); ?><?php echo !empty($r['clock']['edited_late']) ? ' · edited' : ''; ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="rph-subtotal"><td colspan="6">Subtotal — <?php echo e($name); ?> · <?php echo $subTaught === 1 ? '1 class' : $subTaught . ' classes'; ?> taught</td><td class="rd-r"><?php echo e(number_format($subMins / 60, 1)); ?></td><td></td></tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($timesheet): ?>
                <tfoot><tr class="rph-subtotal"><td colspan="6">Total — <?php echo (int)$tot['classes']; ?> classes taught</td><td class="rd-r"><?php echo e(number_format($tot['mins'] / 60, 1)); ?></td><td></td></tr></tfoot>
                <?php endif; ?>
            </table>
            <div class="rd-muted rd-small">Hours are from each teacher's own check-in and check-out. "edited" = times changed after the class day.</div>
        </section>
        <?php else: ?>
        <section class="rd-card">
            <div class="rd-row rd-between" id="classes">
                <h2 class="rd-h2">Every class taught</h2>
                <?php if ($teacherFilter): ?><a class="rd-link rd-small" href="?<?php echo e(http_build_query(array_diff_key($_GET, ['teacher_id' => 1, 'page' => 1]))); ?>#classes">Show all teachers' classes</a><?php endif; ?>
            </div>
            <div class="rd-table-wrap" style="margin-top:10px;"><table class="rd-table" style="min-width:820px;">
                <thead><tr><th>Date</th><th>Teacher</th><th>Class</th><th>Scheduled</th><th>In</th><th>Out</th><th class="rd-r">Hours</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (!$pageRows): $prevMonth = date('Y-m', strtotime($start . ' -1 month')); ?>
                    <tr><td colspan="9" class="rd-muted">No classes in <?php echo e(date('F Y', strtotime($start))); ?><?php echo $teacherFilter ? ' for this teacher' : ''; ?>.
                        <a class="rd-link" href="?<?php echo e(http_build_query(array_merge(array_diff_key($_GET, ['page' => 1]), ['month' => $prevMonth]))); ?>#classes">See <?php echo e(date('F Y', strtotime($prevMonth . '-01'))); ?> →</a></td></tr>
                <?php endif; ?>
                <?php foreach ($pageRows as $i => $r): [$lab, $cls] = teacher_hours_status($r['status']);
                    $c = $r['clock'] ?? [];
                    $canFix = $canEditTimes && $r['date'] <= app_today() && !in_array($r['status'], ['covered', 'notheld'], true);
                ?>
                    <tr class="js-trow" tabindex="0" role="button" aria-expanded="false" aria-controls="tdet<?php echo (int)$i; ?>" style="cursor:pointer;" title="Show check-in / check-out details"><td style="white-space:nowrap;"><?php echo e(date('D j M', strtotime($r['date']))); ?></td><td style="font-weight:600;"><?php echo e($r['teacher']); ?></td>
                        <td><?php echo e($r['class_name']); ?> <span class="rd-muted rd-small"><?php echo e($r['is_online'] ? 'Online' : $r['branch_name']); ?></span></td>
                        <td style="white-space:nowrap;"><?php echo e(fmt_time12($r['start_time'])); ?> – <?php echo e(fmt_time12($r['end_time'])); ?></td>
                        <td><?php echo e($r['check_in'] ? fmt_time12($r['check_in']) : '—'); ?></td><td><?php echo e($r['check_out'] ? fmt_time12($r['check_out']) : '—'); ?></td>
                        <td class="rd-r"><?php echo $r['minutes'] ? e(number_format($r['minutes'] / 60, 1)) : '—'; ?></td><td><span class="<?php echo e($cls); ?>"><?php echo e($lab); ?></span></td>
                        <td class="rd-r" style="white-space:nowrap;"><?php if ($canFix): ?><button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-tedit"><?php echo in_array($r['status'], ['missing', 'noclock'], true) ? 'Fix' : 'Edit'; ?></button><?php else: ?><span class="rd-muted" aria-hidden="true">▾</span><?php endif; ?></td></tr>
                    <tr id="tdet<?php echo (int)$i; ?>" class="js-tdet" hidden data-session="<?php echo (int)$r['class_session_id']; ?>" data-date="<?php echo e($r['date']); ?>" data-teacher="<?php echo (int)$r['teacher_id']; ?>">
                        <td colspan="9" style="background:var(--rd-neutral-bg);">
                            <div class="rd-row" style="gap:28px;flex-wrap:wrap;align-items:flex-start;padding:4px 0;">
                                <div><div class="rd-muted rd-small">Check-in</div>
                                    <div style="font-weight:600;"><?php echo e($r['check_in'] ? fmt_time12($r['check_in']) : '—'); ?></div>
                                    <div class="rd-muted rd-small"><?php echo e(teacher_clock_source_label($c['check_in_source'] ?? null)); ?></div></div>
                                <div><div class="rd-muted rd-small">Check-out</div>
                                    <div style="font-weight:600;"><?php echo e($r['check_out'] ? fmt_time12($r['check_out']) : '—'); ?></div>
                                    <div class="rd-muted rd-small"><?php echo e(teacher_clock_source_label($c['check_out_source'] ?? null)); ?></div></div>
                                <div><div class="rd-muted rd-small">Hours</div>
                                    <div style="font-weight:600;"><?php echo $r['minutes'] ? e(fmt_hours($r['minutes'])) : '—'; ?></div>
                                    <?php if (!empty($c['edited_late'])): ?><div class="rd-muted rd-small">Edited after the class day</div><?php endif; ?></div>
                                <?php if (($c['note'] ?? '') !== ''): ?><div><div class="rd-muted rd-small">Note</div><div><?php echo e($c['note']); ?></div></div><?php endif; ?>
                                <?php if ($canFix): ?>
                                <div><div class="rd-muted rd-small">Correct the times</div>
                                    <div class="rd-row" style="gap:6px;">
                                        <input class="rd-input js-in" type="time" style="width:auto;min-height:38px;" aria-label="Check-in time" value="<?php echo e($r['check_in'] ? substr($r['check_in'], 11, 5) : substr($r['start_time'], 0, 5)); ?>">
                                        <span class="rd-muted">to</span>
                                        <input class="rd-input js-out" type="time" style="width:auto;min-height:38px;" aria-label="Check-out time" value="<?php echo e($r['check_out'] ? substr($r['check_out'], 11, 5) : substr($r['end_time'], 0, 5)); ?>">
                                        <button type="button" class="rd-btn rd-btn-primary rd-btn-sm js-tsave">Save</button>
                                    </div>
                                    <div class="rd-muted rd-small">Saved as "Entered by office" and kept in the history.</div></div>
                                <?php endif; ?>
                                <?php if ($canHistory): ?><div style="margin-left:auto;align-self:center;"><a class="rd-link rd-small" href="<?php echo e($historyUrl($r['teacher_id'])); ?>" target="_blank" rel="noopener">Full check-in history ↗</a></div><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </section>
        <?php endif; ?>
    </div>
<?php if (!$isPrint): ?>
<script>
(function () {
    var CLOCK = '<?php echo BASE_URL; ?>/modules/teacher/clock.php';
    function toggle(row, force) {
        var det = document.getElementById(row.getAttribute('aria-controls'));
        var open = force === undefined ? row.getAttribute('aria-expanded') !== 'true' : force;
        row.setAttribute('aria-expanded', open ? 'true' : 'false');
        det.hidden = !open;
        return det;
    }
    document.addEventListener('click', function (e) {
        var row = e.target.closest('.js-trow'), sv = e.target.closest('.js-tsave'), ed = e.target.closest('.js-tedit');
        if (ed) {
            var inp = toggle(ed.closest('.js-trow'), true).querySelector('.js-in');
            if (inp) { inp.focus(); }
        } else if (row && !e.target.closest('a')) {
            toggle(row);
        } else if (sv) {
            var d = sv.closest('.js-tdet');
            sv.disabled = true;
            rdPost(CLOCK, { action: 'set', class_session_id: d.getAttribute('data-session'), date: d.getAttribute('data-date'),
                teacher_id: d.getAttribute('data-teacher'), check_in: d.querySelector('.js-in').value, check_out: d.querySelector('.js-out').value })
                .then(function (r) {
                    sv.disabled = false;
                    if (r.ok) { rdReloadWithMsg(r.message); }
                    else { rdToast(r.error || 'Not saved.'); }
                });
        }
    });
    document.addEventListener('keydown', function (e) {
        var row = e.target.closest && e.target.closest('.js-trow');
        if (row && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); toggle(row); }
    });
})();
</script>
<?php endif; ?>
<?php if ($isPrint): ?><script>window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 350); });</script><?php endif; ?>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
