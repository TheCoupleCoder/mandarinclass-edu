<?php
/**
 * My hours (portal redesign) — the teacher's own check-in / check-out for every
 * class they taught, month by month, with a fix-it button for a missing time.
 * Hours come from the teacher's own clock, never from when students came or left.
 */
$pageTitle = 'My hours';
require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo);

$tStmt = $pdo->prepare("SELECT t.id, t.join_date, t.created_at FROM teachers t WHERE t.user_id = :u LIMIT 1");
$tStmt->execute(['u' => $_SESSION['user_id']]);
$t = $tStmt->fetch();
if (!$t) {
    render_error_page('Teacher profile not found.', 404);
}
$teacherId = (int)$t['id'];

$current = date('Y-m', app_now());
$first = substr((string)($t['join_date'] ?: $t['created_at'] ?: $current), 0, 7);
if ($first > $current) {
    $first = $current;
}
$month = $_GET['month'] ?? $current;
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = $current;
}
$month = max($first, min($current, $month));

$start = $month . '-01';
$end = date('Y-m-t', strtotime($start));
$rows = teacher_hours_log($pdo, $teacherId, $start, min($end, date('Y-m-d', strtotime(app_today() . ' +0 days'))));

$taught = 0;
$minutes = 0;
$fix = 0;
foreach ($rows as $r) {
    $minutes += $r['minutes'];
    if ($r['minutes'] > 0) {
        $taught++;
    }
    if (in_array($r['status'], ['missing', 'noclock'], true)) {
        $fix++;
    }
}
$shift = static fn(string $m, int $by): string => date('Y-m', strtotime($m . '-01 ' . ($by > 0 ? '+' : '') . $by . ' month'));
$prev = $shift($month, -1);
$next = $shift($month, 1);

require_once __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>My teaching hours</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">Your check-in and check-out times for every class you taught.</div>

        <div class="rd-card rd-row rd-between" style="padding:12px 14px;">
            <div class="rd-stepper">
                <a class="rd-step" href="?month=<?php echo e($prev); ?>" aria-label="Previous month" <?php echo $month <= $first ? 'aria-disabled="true"' : ''; ?>><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></a>
                <div class="rd-step-label" aria-live="polite"><?php echo e(date('F Y', strtotime($start))); ?></div>
                <a class="rd-step" href="?month=<?php echo e($next); ?>" aria-label="Next month" <?php echo $month >= $current ? 'aria-disabled="true"' : ''; ?>><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></a>
            </div>
            <form method="get" class="rd-row" style="gap:10px;">
                <?php if ($month !== $current): ?><a class="rd-btn rd-btn-ghost" href="?">This month</a><?php endif; ?>
                <label for="jump" class="rd-muted rd-small" style="font-weight:600;">Jump to</label>
                <input id="jump" name="month" class="rd-input" type="month" min="<?php echo e($first); ?>" max="<?php echo e($current); ?>" value="<?php echo e($month); ?>" style="width:auto;" onchange="this.form.submit()">
            </form>
        </div>

        <div class="rd-tiles">
            <div class="rd-tile"><div class="rd-muted">Classes taught</div><div class="rd-tile-v"><?php echo $taught; ?></div></div>
            <div class="rd-tile"><div class="rd-muted">Hours recorded</div><div class="rd-tile-v"><?php echo e(fmt_hours($minutes)); ?></div></div>
            <div class="rd-tile <?php echo $fix ? 'rd-tile-warn' : ''; ?>"><div class="rd-muted">Need fixing</div><div class="rd-tile-v"><?php echo $fix; ?></div></div>
        </div>

        <section class="rd-card" aria-label="Classes">
            <div class="rd-table-wrap">
                <table class="rd-table" style="min-width:780px;">
                    <thead><tr><th>Date</th><th>Class</th><th>Scheduled</th><th>Checked in</th><th>Checked out</th><th class="rd-r">Hours</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($rows as $r):
                        [$label, $cls] = teacher_hours_status($r['status']);
                        $canFix = in_array($r['status'], ['missing', 'noclock', 'late', 'ok', 'edited'], true) && $r['date'] <= app_today();
                    ?>
                        <tr class="js-hrow" data-session="<?php echo (int)$r['class_session_id']; ?>" data-date="<?php echo e($r['date']); ?>">
                            <td style="font-weight:600;white-space:nowrap;"><?php echo e(date('D j M', strtotime($r['date']))); ?></td>
                            <td><?php echo e($r['class_name']); ?> <?php echo $r['is_online'] ? '<span class="rd-tag rd-tag-online">Online</span>' : '<span class="rd-tag rd-tag-inperson">' . e($r['branch_name']) . '</span>'; ?></td>
                            <td style="white-space:nowrap;"><?php echo e(fmt_time12($r['start_time'])); ?> – <?php echo e(fmt_time12($r['end_time'])); ?></td>
                            <td><span class="js-view"><?php echo e($r['check_in'] ? fmt_time12($r['check_in']) : '—'); ?></span>
                                <input class="rd-input js-in" type="time" hidden style="width:auto;min-height:38px;" aria-label="Check-in time" value="<?php echo e($r['check_in'] ? substr($r['check_in'], 11, 5) : substr($r['start_time'], 0, 5)); ?>"></td>
                            <td><span class="js-view"><?php echo e($r['check_out'] ? fmt_time12($r['check_out']) : '—'); ?></span>
                                <input class="rd-input js-out" type="time" hidden style="width:auto;min-height:38px;" aria-label="Check-out time" value="<?php echo e($r['check_out'] ? substr($r['check_out'], 11, 5) : substr($r['end_time'], 0, 5)); ?>"></td>
                            <td class="rd-r" style="font-weight:600;"><?php echo $r['minutes'] ? e(number_format($r['minutes'] / 60, 1)) : '—'; ?></td>
                            <td style="white-space:nowrap;">
                                <span class="<?php echo e($cls); ?>"><?php echo e($label); ?></span>
                                <?php if ($canFix): ?>
                                    <button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-fix" style="margin-left:6px;"><?php echo in_array($r['status'], ['missing', 'noclock'], true) ? 'Fix' : 'Edit'; ?></button>
                                    <button type="button" class="rd-btn rd-btn-primary rd-btn-sm js-save" hidden>📍 Save</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$rows): ?><div class="rd-muted" style="padding:24px;text-align:center;">No classes recorded in <?php echo e(date('F Y', strtotime($start))); ?>.</div><?php endif; ?>
            <div class="rd-muted rd-small" style="margin-top:14px;">Hours come from your own check-in and check-out, not from when students arrived or left. Saving a time change records your current location, and changes show as "Typed in" for the office.</div>
        </section>
    </div>
<script>
(function () {
    // Edit → time boxes → Save: the location sheet records where the teacher is.
    document.addEventListener('click', function (e) {
        var fx = e.target.closest('.js-fix'), sv = e.target.closest('.js-save');
        if (fx) {
            var row = fx.closest('.js-hrow');
            row.querySelectorAll('.js-view').forEach(function (v) { v.hidden = true; });
            row.querySelectorAll('.js-in, .js-out').forEach(function (i) { i.hidden = false; });
            fx.hidden = true; row.querySelector('.js-save').hidden = false;
        } else if (sv) {
            var r = sv.closest('.js-hrow');
            var ci = r.querySelector('.js-in').value, co = r.querySelector('.js-out').value;
            if (ci && co && co <= ci) { rdToast('Check-out must be after check-in.'); return; }
            sv.disabled = true;
            rdClock('set', r.getAttribute('data-session'), r.getAttribute('data-date'), { check_in: ci, check_out: co })
                .then(function (d) {
                    sv.disabled = false;
                    if (d && d.ok) { rdReloadWithMsg(d.message); }
                });
        }
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
