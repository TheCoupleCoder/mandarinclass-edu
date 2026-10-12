<?php
/**
 * My classes (portal redesign) — every class at the teacher's branches, in-person
 * and online together (this replaces the separate "My Availability" page).
 *
 *   In-person classes are view-only for teachers: "Details" shows every field
 *   locked — they are set up by the office (admin Classes page).
 *   Online classes can be created and edited by the teacher (online-form.php),
 *   and deactivated / reactivated (availability/cancel.php).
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

$teacherId = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
if (!$teacherId) {
    render_error_page('Teacher profile not found.', 404);
}

$type = $_GET['type'] ?? '';
if (!in_array($type, ['', 'inperson', 'online'], true)) {
    $type = '';
}
$onlineEnabled = is_feature_enabled('module_online_classes');

$stmt = $pdo->prepare("
    SELECT c.id, c.class_code, c.class_name, c.subject, c.status, COALESCE(c.is_online, 0) AS is_online,
           c.capacity, c.meeting_link, c.start_date, c.end_date, c.teacher_id,
           b.branch_name, ut.full_name AS usual_teacher,
           (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users ut ON t.user_id = ut.id
    WHERE c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :t)
    ORDER BY FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name
");
$stmt->execute(['t' => $teacherId]);
$all = $stmt->fetchAll();

$ids = array_map(fn($c) => (int)$c['id'], $all);
$sessions = [];
$people = [];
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

$today = app_today();
// Latest occurrence on or before today for a weekly session (for "Take attendance").
$lastOcc = static function (string $dow) use ($today): string {
    $d = getSessionDateForSelectedWeek($today, $dow);
    return $d > $today ? date('Y-m-d', strtotime($d . ' -7 days')) : $d;
};
$sessLabel = static fn(array $s): string => ucfirst(strtolower(substr($s['day_of_week'], 0, 3))) . ' '
    . fmt_time12($s['start_time']) . ' – ' . fmt_time12($s['end_time']);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>My classes</h1>
        <div class="user-info"><?php echo e($_SESSION['full_name'] ?? ''); ?></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-muted">In-person and online classes at your branches.</div>
            <?php if ($onlineEnabled && can('create', 'module_classes')): ?>
                <a href="online-form.php" class="rd-btn rd-btn-primary">+ New online class</a>
            <?php endif; ?>
        </div>

        <div class="rd-pills" role="group" aria-label="Show">
            <a class="rd-pill <?php echo $type === '' ? 'is-on' : ''; ?>" href="?">All (<?php echo count($all); ?>)</a>
            <a class="rd-pill <?php echo $type === 'inperson' ? 'is-on' : ''; ?>" href="?type=inperson">In-person (<?php echo $countInPerson; ?>)</a>
            <a class="rd-pill <?php echo $type === 'online' ? 'is-on' : ''; ?>" href="?type=online">Online (<?php echo $countOnline; ?>)</a>
        </div>

        <?php if (!$list): ?>
            <div class="rd-card rd-muted">No classes here yet.</div>
        <?php endif; ?>

        <?php foreach ($list as $c):
            $cid = (int)$c['id'];
            $online = (int)$c['is_online'] === 1;
            $active = $c['status'] === 'ACTIVE';
            $sess = $sessions[$cid] ?? [];
            $count = (int)$c['student_count'];
            $cap = (int)$c['capacity'];
        ?>
        <section class="rd-card">
            <div class="rd-row rd-between" style="align-items:flex-start;gap:12px 20px;">
                <div class="rd-grow" style="flex:1 1 300px;">
                    <div class="rd-title" style="font-size:18px;"><?php echo e($c['class_name']); ?>
                        <?php echo $online ? '<span class="rd-tag rd-tag-online">Online</span>' : '<span class="rd-tag rd-tag-inperson">In-person</span>'; ?>
                        <?php if (!$active): ?><span class="rd-tag rd-tag-bad">Inactive</span><?php endif; ?>
                    </div>
                    <div class="rd-muted" style="margin-top:4px;"><?php echo e($c['class_code']); ?> · <?php echo e($online ? 'Online' : $c['branch_name'] . ' branch'); ?> · <?php echo e(class_period_label($c['start_date'], $c['end_date'])); ?><?php if ($c['usual_teacher']): ?> · usually <?php echo e($c['usual_teacher']); ?><?php endif; ?></div>
                    <div class="rd-row" style="gap:6px;margin-top:10px;">
                        <?php foreach ($sess as $s): ?><span class="rd-tag rd-tag-neutral" style="font-size:13px;padding:5px 10px;"><?php echo e($sessLabel($s)); ?></span><?php endforeach; ?>
                        <?php if (!$sess): ?><span class="rd-muted rd-small">No weekly sessions set.</span><?php endif; ?>
                    </div>
                    <?php if ($online): ?>
                        <div class="rd-row" style="margin-top:12px;gap:8px 12px;">
                            <span style="display:inline-block;width:160px;height:8px;border-radius:99px;background:#efe5da;overflow:hidden;" aria-hidden="true"><span style="display:block;height:8px;background:#1f4e8c;width:<?php echo $cap > 0 ? min(100, round($count / $cap * 100)) : 0; ?>%;"></span></span>
                            <span style="font-size:14px;font-weight:600;"><?php echo $count; ?> of <?php echo $cap; ?> seats booked</span>
                            <?php if ($c['meeting_link']): ?><a href="<?php echo e($c['meeting_link']); ?>" target="_blank" rel="noopener" class="rd-small">Meeting link ↗</a><?php else: ?><span class="rd-tag rd-tag-warn">No meeting link yet</span><?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="rd-muted rd-small" style="margin-top:12px;"><?php echo e(n_students($count)); ?> enrolled.</div>
                    <?php endif; ?>
                </div>
                <div class="rd-acts">
                    <?php if ($sess && $active && can('view', 'module_attendance')): $s0 = $sess[0]; ?>
                        <a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo (int)$s0['id']; ?>&date=<?php echo e($lastOcc($s0['day_of_week'])); ?>">Take attendance</a>
                    <?php endif; ?>
                    <button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="ppl<?php echo $cid; ?>" aria-expanded="false">Students (<?php echo $count; ?>)</button>
                    <?php if ($online): ?>
                        <?php if (can('edit', 'module_classes')): ?><a class="rd-btn rd-btn-ghost" href="online-form.php?id=<?php echo $cid; ?>">Edit</a><?php endif; ?>
                        <form method="post" action="<?php echo BASE_URL; ?>/modules/teacher/availability/cancel.php" style="margin:0;"
                              onsubmit="return confirm('<?php echo $active ? 'Deactivate this class? Students can\\\'t book it and attendance is paused until you reactivate it.' : 'Reactivate this class for bookings?'; ?>');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="class_id" value="<?php echo $cid; ?>">
                            <input type="hidden" name="action" value="<?php echo $active ? 'deactivate' : 'activate'; ?>">
                            <button type="submit" class="rd-btn rd-btn-ghost"><?php echo $active ? 'Deactivate' : 'Reactivate'; ?></button>
                        </form>
                    <?php else: ?>
                        <button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="det<?php echo $cid; ?>" aria-expanded="false">Details</button>
                    <?php endif; ?>
                </div>
            </div>

            <div id="ppl<?php echo $cid; ?>" hidden style="margin-top:14px;border-top:1px solid var(--border-light);padding-top:10px;"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(220px,100%),1fr));gap:6px 18px;">
                <?php foreach ($people[$cid] ?? [] as $n): ?><div style="font-size:14px;padding:4px 0;"><?php echo e($n); ?></div><?php endforeach; ?>
                <?php if (empty($people[$cid])): ?><div class="rd-muted">No students yet.</div><?php endif; ?>
            </div></div>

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
