<?php
/**
 * Teachers (admin, portal redesign) — who teaches where, plus their hours for a
 * month from their own check-in / check-out (teacher_session_clock). Pick a
 * teacher to see every class they taught that month. Existing actions are kept:
 * profile, edit, reset password, activate / deactivate, delete, login as.
 * "Export hours" downloads the month as CSV (hours-export.php).
 */
$pageTitle = 'Teachers';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo);

// Public applications waiting for a decision — ADMIN / SUPER_ADMIN only.
require_once __DIR__ . '/../../../includes/teacher-applications.php';
$canReviewApplications = teacher_application_can_review();
$pendingApplications = 0;
if ($canReviewApplications) {
    ensure_teacher_applications_schema($pdo);
    $pendingApplications = teacher_application_queue_count($pdo);
}

$current = date('Y-m', app_now());
$month = $_GET['month'] ?? $current;
if (!preg_match('/^\d{4}-\d{2}$/', $month) || $month > $current) {
    $month = $current;
}
$start = $month . '-01';
$end = min(date('Y-m-t', strtotime($start)), app_today());
$prevM = date('Y-m', strtotime($start . ' -1 month'));
$nextM = date('Y-m', strtotime($start . ' +1 month'));
$search = trim($_GET['search'] ?? '');

$p = [];
$sql = "
    SELECT t.id, t.employee_code, t.status, t.is_public, t.specialization, t.hourly_rate, t.join_date,
           u.id AS user_id, u.full_name, u.email, u.username,
           GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ') AS branches
    FROM teachers t
    JOIN users u ON u.id = t.user_id
    LEFT JOIN teacher_branches tb ON tb.teacher_id = t.id
    LEFT JOIN branches b ON b.id = tb.branch_id
    WHERE 1 = 1";
if (is_branch_scoped()) {
    $sql .= " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE 1 = 1" . branch_scope_sql('branch_id', $p) . ")";
}
if ($search !== '') {
    $sql .= " AND (u.full_name LIKE :s1 OR t.employee_code LIKE :s2 OR u.email LIKE :s3)";
    $p['s1'] = $p['s2'] = $p['s3'] = '%' . $search . '%';
}
$sql .= " GROUP BY t.id ORDER BY FIELD(t.status, 'ACTIVE', 'INACTIVE'), u.full_name";
$q = $pdo->prepare($sql);
$q->execute($p);
$teachers = $q->fetchAll();

$logs = [];
$sum = [];
foreach ($teachers as $t) {
    $log = teacher_hours_log($pdo, (int)$t['id'], $start, $end, is_branch_scoped() ? (current_branch_ids() ?: [0]) : null);
    $logs[(int)$t['id']] = $log;
    $mins = 0;
    $classes = 0;
    $fix = 0;
    foreach ($log as $r) {
        $mins += $r['minutes'];
        if ($r['minutes'] > 0) {
            $classes++;
        }
        if (in_array($r['status'], ['missing', 'noclock'], true)) {
            $fix++;
        }
    }
    $sum[(int)$t['id']] = ['mins' => $mins, 'classes' => $classes, 'fix' => $fix, 'assigned' => count($log)];
}
$selId = (int)($_GET['teacher'] ?? 0);
$sel = null;
foreach ($teachers as $t) {
    if ((int)$t['id'] === $selId) {
        $sel = $t;
    }
}
$isSuper = current_user_role() === ROLE_SUPER_ADMIN;
$qs = static function (array $over): string {
    return '?' . http_build_query(array_filter(array_merge($_GET, $over), fn($v) => $v !== '' && $v !== null));
};

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Teachers</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-stepper">
                <a class="rd-step" href="<?php echo e($qs(['month' => $prevM])); ?>" aria-label="Previous month"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg></a>
                <div class="rd-step-label" style="min-width:170px;font-size:19px;"><?php echo e(date('F Y', strtotime($start))); ?></div>
                <a class="rd-step" href="<?php echo e($qs(['month' => $nextM])); ?>" aria-label="Next month" <?php echo $month >= $current ? 'aria-disabled="true"' : ''; ?>><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M9 18l6-6-6-6"/></svg></a>
            </div>
            <div class="rd-row">
                <?php if ($canReviewApplications): ?><a class="rd-btn rd-btn-ghost" href="applications.php">Applications<?php echo $pendingApplications > 0 ? ' <span class="rd-badge">' . $pendingApplications . '</span>' : ''; ?></a><?php endif; ?>
                <a class="rd-btn rd-btn-ghost" href="hours-export.php?month=<?php echo e($month); ?>">Export hours</a>
                <?php if (can('create', 'module_users')): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/users/create.php?role=TEACHER">+ Add teacher</a><?php endif; ?>
            </div>
        </div>

        <form method="get" class="rd-row">
            <input type="hidden" name="month" value="<?php echo e($month); ?>">
            <label class="rd-sr" for="q">Search teachers</label>
            <input id="q" type="search" name="search" class="rd-input" placeholder="Name, code or email" value="<?php echo e($search); ?>" style="max-width:340px;">
            <button type="submit" class="rd-btn rd-btn-dark">Search</button>
            <?php if ($search !== ''): ?><a class="rd-link" href="?month=<?php echo e($month); ?>">Clear</a><?php endif; ?>
        </form>

        <section class="rd-card" style="padding:8px 18px 12px;">
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:860px;">
                <thead><tr><th>Teacher</th><th>Branches</th><th class="rd-r">Classes taught</th><th class="rd-r">Hours</th><th>Needs fixing</th><th>Website</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($teachers as $t): $s = $sum[(int)$t['id']]; ?>
                    <tr class="<?php echo $sel && (int)$sel['id'] === (int)$t['id'] ? 'is-on' : ''; ?>">
                        <td><a href="<?php echo e($qs(['teacher' => (int)$t['id']])); ?>#detail" style="font-weight:600;"><?php echo e($t['full_name']); ?></a><div class="rd-muted rd-small"><?php echo e($t['employee_code']); ?></div></td>
                        <td class="rd-small"><?php echo e($t['branches'] ?: '—'); ?></td>
                        <td class="rd-r"><?php echo $s['classes'] ?: ($s['assigned'] ? '0' : '<span class="rd-muted">None this month</span>'); ?></td>
                        <td class="rd-r" style="font-weight:700;"><?php echo e(fmt_hours($s['mins'])); ?></td>
                        <td><?php echo $s['fix'] ? '<span class="rd-tag rd-tag-warn">' . $s['fix'] . ' to fix</span>' : '<span class="rd-muted">—</span>'; ?></td>
                        <td><?php echo (int)$t['is_public'] ? '<span class="rd-tag rd-tag-ok">Shown</span>' : '<span class="rd-tag rd-tag-neutral">Hidden</span>'; ?></td>
                        <td><?php echo status_pill($t['status']); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$teachers): ?><tr><td colspan="7" class="rd-muted" style="text-align:center;padding:24px;">No teachers found.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
            <div class="rd-muted rd-small" style="margin-top:10px;">Hours come from each teacher's own check-in and check-out. "To fix" means a class with no check-in or no check-out. Click a name to see their classes.</div>
        </section>

        <?php if ($sel): $tid = (int)$sel['id']; ?>
        <section class="rd-card rd-stack" id="detail" style="gap:16px;">
            <div class="rd-row rd-between">
                <h2 class="rd-h2"><?php echo e($sel['full_name']); ?></h2>
                <div class="rd-row">
                    <a class="rd-btn rd-btn-ghost rd-btn-sm" href="<?php echo BASE_URL; ?>/modules/account/profile.php?teacher_id=<?php echo $tid; ?>">Profile</a>
                    <a class="rd-btn rd-btn-ghost rd-btn-sm" href="clock-history.php?teacher_id=<?php echo $tid; ?>&amp;month=<?php echo e($month); ?>">Check-in history</a>
                    <?php if (can('edit', 'module_teachers')): ?><a class="rd-btn rd-btn-ghost rd-btn-sm" href="edit.php?id=<?php echo $tid; ?>">Edit</a><?php endif; ?>
                    <?php if (can('edit', 'module_users')): ?><a class="rd-btn rd-btn-ghost rd-btn-sm" href="<?php echo BASE_URL; ?>/modules/admin/users/reset-password.php?id=<?php echo (int)$sel['user_id']; ?>">Reset password</a><?php endif; ?>
                    <?php if (can('edit', 'module_teachers')): ?>
                    <form method="post" action="toggle-status.php" style="margin:0;" onsubmit="return confirm('Change this teacher\'s status?');">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="id" value="<?php echo $tid; ?>">
                        <button type="submit" class="rd-btn <?php echo $sel['status'] === 'ACTIVE' ? 'rd-btn-danger' : 'rd-btn-ghost'; ?> rd-btn-sm"><?php echo $sel['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?></button>
                    </form>
                    <?php endif; ?>
                    <?php if (can('delete', 'module_teachers')): ?>
                    <form method="post" action="delete.php" style="margin:0;" onsubmit="return confirm('Delete this teacher profile? Their user account will remain. This cannot be undone.');">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="id" value="<?php echo $tid; ?>">
                        <button type="submit" class="rd-btn rd-btn-danger rd-btn-sm">Delete</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="rd-grid">
                <?php foreach (['Employee code' => $sel['employee_code'], 'Branches' => $sel['branches'] ?: '—', 'Specialisation' => $sel['specialization'] ?: '—',
                    'Hourly rate' => $sel['hourly_rate'] !== null ? 'RM ' . number_format((float)$sel['hourly_rate'], 2) : '—', 'Joined' => friendly_date($sel['join_date']),
                    'Public profile' => (int)$sel['is_public'] ? 'Shown on Our Teachers page' : 'Hidden from website'] as $k => $v): ?>
                    <div><div class="rd-muted rd-small" style="text-transform:uppercase;letter-spacing:.05em;font-weight:600;"><?php echo e($k); ?></div><div style="color:var(--text-main);margin-top:2px;"><?php echo e($v); ?></div></div>
                <?php endforeach; ?>
            </div>
            <div>
                <div class="rd-title" style="margin-bottom:6px;"><?php echo e(date('F', strtotime($start))); ?> classes and hours</div>
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:720px;">
                    <thead><tr><th>Date</th><th>Class</th><th>Scheduled</th><th>In</th><th>Out</th><th class="rd-r">Hours</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (!$logs[$tid]): ?><tr><td colspan="7" class="rd-muted">No classes this month.</td></tr><?php endif; ?>
                    <?php foreach ($logs[$tid] as $r): [$lab, $cls] = teacher_hours_status($r['status']); ?>
                        <tr>
                            <td style="white-space:nowrap;"><?php echo e(date('D j M', strtotime($r['date']))); ?></td>
                            <td><?php echo e($r['class_name']); ?> <span class="rd-muted rd-small"><?php echo e($r['is_online'] ? 'Online' : $r['branch_name']); ?></span></td>
                            <td style="white-space:nowrap;"><?php echo e(fmt_time12($r['start_time'])); ?> – <?php echo e(fmt_time12($r['end_time'])); ?></td>
                            <td><?php echo e($r['check_in'] ? fmt_time12($r['check_in']) : '—'); ?></td>
                            <td><?php echo e($r['check_out'] ? fmt_time12($r['check_out']) : '—'); ?></td>
                            <td class="rd-r"><?php echo $r['minutes'] ? e(number_format($r['minutes'] / 60, 1)) : '—'; ?></td>
                            <td><span class="<?php echo e($cls); ?>"><?php echo e($lab); ?></span> <a class="rd-link" href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo (int)$r['class_session_id']; ?>&date=<?php echo e($r['date']); ?>#ttT">Open</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <div class="rd-muted rd-small" style="margin-top:8px;">To correct a time, open the class — the office can edit the teacher's times there.</div>
            </div>
            <?php if ($isSuper): ?>
            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php" class="rd-row" style="border-top:1px solid var(--border-light);padding-top:14px;">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="username" value="<?php echo e($sel['username']); ?>">
                <label for="impPw" class="rd-label">Login as <?php echo e($sel['full_name']); ?></label>
                <input id="impPw" type="password" name="confirm_password" required placeholder="Your password" autocomplete="off" class="rd-input" style="width:auto;">
                <button type="submit" class="rd-btn rd-btn-ghost">Login as</button>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
