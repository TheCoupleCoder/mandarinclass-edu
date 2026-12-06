<?php
/**
 * Classes (admin, portal redesign) — master / detail.
 *
 * Left: the class list (search, branch, type pills, status, 15 per page). Each card
 * carries every column the old table had: name + code, where, every-week
 * times, usual teacher, students (or seats booked), period and status.
 * Right: the selected class — header, then two tabs:
 *   Students (n) / Bookings — the roster with level, credits and since-date,
 *                             enrol a student (search, other branches), remove.
 *   Details & schedule      — every field of the class, and the actions:
 *                             Edit, Bookings (online), Deactivate / Activate,
 *                             Close & archive, Delete.
 * Enrol / remove post to students.php and status changes to toggle-status.php
 * / close.php / delete.php, which send the user back here (return_to).
 */
$pageTitle = 'Classes';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_classes');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_online_class_columns($pdo);
ensure_student_levels_schema($pdo);
ensure_enrollment_history_table($pdo);

$search = trim($_GET['search'] ?? '');
$type = $_GET['type'] ?? '';
if (!in_array($type, ['', 'inperson', 'online'], true)) {
    $type = '';
}
$status = $_GET['status'] ?? 'ACTIVE';
if (!in_array($status, ['ACTIVE', 'INACTIVE', 'ALL'], true)) {
    $status = 'ACTIVE';
}
$tab = ($_GET['tab'] ?? '') === 'details' ? 'details' : 'students';

// Branch filter (same as Students). Branch admins are already scoped to theirs.
$branchOptions = is_branch_scoped() ? [] : selectable_branches($pdo);
$branchFilter = (int)($_GET['branch'] ?? 0);
if (!in_array($branchFilter, array_map('intval', array_column($branchOptions, 'id')), true)) {
    $branchFilter = 0;
}

$sessionsSql = "(SELECT GROUP_CONCAT(CONCAT(LEFT(cs.day_of_week, 3), ' ', TIME_FORMAT(cs.start_time, '%l:%i %p'), '–', TIME_FORMAT(cs.end_time, '%l:%i %p'))
                   ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time SEPARATOR ', ')
              FROM class_sessions cs WHERE cs.class_id = c.id AND cs.status = 'ACTIVE')";

$params = [];
$sql = "
    SELECT c.id, c.class_code, c.class_name, c.status, c.start_date, c.end_date, COALESCE(c.is_online, 0) AS is_online,
           c.capacity, c.branch_id, b.branch_name, u.full_name AS teacher_name,
           (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count,
           $sessionsSql AS sessions
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE 1 = 1" . branch_scope_sql('c.branch_id', $params);
if ($search !== '') {
    $sql .= " AND (c.class_code LIKE :s1 OR c.class_name LIKE :s2 OR b.branch_name LIKE :s3 OR u.full_name LIKE :s4) ";
    foreach (range(1, 4) as $i) {
        $params['s' . $i] = '%' . $search . '%';
    }
}
if ($type === 'online') {
    $sql .= " AND COALESCE(c.is_online, 0) = 1 ";
} elseif ($type === 'inperson') {
    $sql .= " AND COALESCE(c.is_online, 0) = 0 ";
}
if ($branchFilter > 0) {
    $sql .= " AND c.branch_id = :br_filter ";
    $params['br_filter'] = $branchFilter;
}
if ($status !== 'ALL') {
    $sql .= " AND c.status = :st ";
    $params['st'] = $status;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY b.branch_name, c.class_name');
$classes = $pag['rows'];
$page = $pag['page'];
$total = $pag['total'];
$totalPages = $pag['totalPages'];

$onlineEnabled = is_feature_enabled('module_online_classes');
$canEdit = can('edit', 'module_classes');
$canStudents = is_feature_enabled('module_students');

/** Current page URL with some parameters changed (page kept unless reset). */
$qs = static function (array $over, bool $keepPage = true): string {
    $q = array_merge($_GET, $over);
    if (!$keepPage) {
        unset($q['page']);
    }
    unset($q['all_branches']);
    return '?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
};

/* --------------------------------------------------------- selected class -- */
$selId = (int)($_GET['sel'] ?? 0);
$sel = null;
if ($selId > 0) {
    $sp = [];
    $st = $pdo->prepare("
        SELECT c.*, COALESCE(c.is_online, 0) AS is_online, b.branch_name, u.full_name AS teacher_name,
               (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count,
               $sessionsSql AS sessions
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.id = :id" . branch_scope_sql('c.branch_id', $sp));
    $st->execute(['id' => $selId] + $sp);
    $sel = $st->fetch() ?: null;
}
if (!$sel && $classes) {
    $selId = (int)$classes[0]['id'];
    $sp = [];
    $st = $pdo->prepare("
        SELECT c.*, COALESCE(c.is_online, 0) AS is_online, b.branch_name, u.full_name AS teacher_name,
               (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count,
               $sessionsSql AS sessions
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.id = :id");
    $st->execute(['id' => $selId]);
    $sel = $st->fetch() ?: null;
}

$roster = [];
$available = [];
$showAllBranches = isset($_GET['all_branches']) && !is_branch_scoped();
if ($sel) {
    $selId = (int)$sel['id'];
    $rs = $pdo->prepare("
        SELECT s.id, s.student_code, s.status, u.full_name,
               (SELECT h.start_date FROM student_enrollment_history h
                 WHERE h.student_id = s.id AND h.class_id = :cid2 AND h.end_date IS NULL
                 ORDER BY h.start_date DESC LIMIT 1) AS joined_date
        FROM student_classes sc
        INNER JOIN students s ON sc.student_id = s.id
        INNER JOIN users u ON s.user_id = u.id
        WHERE sc.class_id = :cid
        ORDER BY u.full_name");
    $rs->execute(['cid' => $selId, 'cid2' => $selId]);
    foreach ($rs->fetchAll() as $r) {
        $lvl = student_current_level($pdo, (int)$r['id']);
        $r['level'] = $lvl ? $lvl['programme_name'] . ' · ' . $lvl['level_name'] : null;
        $r['credits'] = $lvl ? credit_balance($pdo, (int)$r['id'], (int)$lvl['level_id']) : null;
        $roster[] = $r;
    }

    if ($canStudents && $sel['status'] === 'ACTIVE') {
        $avSql = "SELECT s.id, s.student_code, u.full_name FROM students s INNER JOIN users u ON s.user_id = u.id
                  WHERE s.status = 'ACTIVE' AND s.id NOT IN (SELECT student_id FROM student_classes WHERE class_id = :cid)";
        $avParams = ['cid' => $selId];
        if (!$showAllBranches && !(int)$sel['is_online']) {
            $avSql .= " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id = :bid)";
            $avParams['bid'] = (int)$sel['branch_id'];
        } elseif (is_branch_scoped()) {
            $avSql .= " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id = :bid)";
            $avParams['bid'] = (int)current_branch_id();
        }
        $avSql .= " ORDER BY u.full_name";
        $av = $pdo->prepare($avSql);
        $av->execute($avParams);
        $available = $av->fetchAll();
    }
}

$returnTo = 'index.php' . $qs(['sel' => $selId ?: '']);
$returnToDetails = 'index.php' . $qs(['sel' => $selId ?: '', 'tab' => 'details']);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Classes</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <?php $branchLabel = is_branch_scoped() ? (current_branch_name() ?? 'Your branch') : 'All branches';
            foreach ($branchOptions as $bo) { if ((int)$bo['id'] === $branchFilter) { $branchLabel = $bo['branch_name']; } } ?>
            <div class="rd-muted">In-person and online classes · <?php echo e($branchLabel); ?> · <?php echo (int)$total; ?> class<?php echo $total === 1 ? '' : 'es'; ?></div>
            <?php if (can('create', 'module_classes')): ?><a href="create.php" class="rd-btn rd-btn-primary">+ New class</a><?php endif; ?>
        </div>

        <form method="get" class="rd-row" style="gap:10px;">
            <label class="rd-sr" for="q">Search classes</label>
            <input id="q" type="search" name="search" class="rd-input" placeholder="Class, code, branch or teacher" value="<?php echo e($search); ?>" style="flex:1 1 240px;max-width:360px;">
            <?php if (count($branchOptions) > 1): ?>
                <label class="rd-sr" for="br">Branch</label>
                <select id="br" name="branch" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value="">All branches</option>
                    <?php foreach ($branchOptions as $bo): ?><option value="<?php echo (int)$bo['id']; ?>" <?php echo $branchFilter === (int)$bo['id'] ? 'selected' : ''; ?>><?php echo e($bo['branch_name']); ?></option><?php endforeach; ?>
                </select>
            <?php endif; ?>
            <label class="rd-sr" for="st">Status</label>
            <select id="st" name="status" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>Active</option>
                <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>Inactive / closed</option>
                <option value="ALL" <?php echo $status === 'ALL' ? 'selected' : ''; ?>>All statuses</option>
            </select>
            <input type="hidden" name="type" value="<?php echo e($type); ?>">
            <button type="submit" class="rd-btn rd-btn-dark">Search</button>
            <?php if ($search !== '' || $type !== '' || $branchFilter || $status !== 'ACTIVE'): ?><a class="rd-link" href="index.php">Clear</a><?php endif; ?>
        </form>

        <div class="rd-pills" role="group" aria-label="Show">
            <a class="rd-pill" aria-pressed="<?php echo $type === '' ? 'true' : 'false'; ?>" href="<?php echo e($qs(['type' => '', 'sel' => ''], false)); ?>">All</a>
            <a class="rd-pill" aria-pressed="<?php echo $type === 'inperson' ? 'true' : 'false'; ?>" href="<?php echo e($qs(['type' => 'inperson', 'sel' => ''], false)); ?>">In-person</a>
            <?php if ($onlineEnabled): ?><a class="rd-pill" aria-pressed="<?php echo $type === 'online' ? 'true' : 'false'; ?>" href="<?php echo e($qs(['type' => 'online', 'sel' => ''], false)); ?>">Online</a><?php endif; ?>
            <a class="rd-pill" aria-pressed="<?php echo $status === 'INACTIVE' ? 'true' : 'false'; ?>" href="<?php echo e($qs(['status' => $status === 'INACTIVE' ? 'ACTIVE' : 'INACTIVE', 'sel' => ''], false)); ?>">Inactive &amp; closed</a>
        </div>

        <div class="rd-master">
            <div class="rd-master-list cls-list">
                <?php if (!$classes): ?><div class="rd-card rd-muted" style="text-align:center;">No classes match.</div><?php endif; ?>
                <?php foreach ($classes as $c): $online = (int)$c['is_online'] === 1; ?>
                    <a class="rd-item" href="<?php echo e($qs(['sel' => $c['id'], 'tab' => ''])); ?>" aria-current="<?php echo (int)$c['id'] === $selId ? 'true' : 'false'; ?>">
                        <span class="cls-top"><b><?php echo e($c['class_name']); ?></b><span class="rd-tag <?php echo $online ? 'rd-tag-online' : 'rd-tag-neutral'; ?>"><?php echo $online ? 'Online' : 'In-person'; ?></span></span>
                        <span class="rd-muted rd-small"><?php echo e($c['class_code']); ?> · <?php echo e($online ? 'Online · ' . $c['branch_name'] : $c['branch_name']); ?></span>
                        <span class="rd-muted rd-small"><?php echo e($c['sessions'] ?: 'No weekly time set'); ?></span>
                        <span class="rd-muted rd-small">Teacher: <?php echo e($c['teacher_name'] ?: '—'); ?></span>
                        <span class="cls-bottom">
                            <span class="rd-small"><?php echo $online ? (int)$c['student_count'] . ' of ' . (int)$c['capacity'] . ' seats booked' : (int)$c['student_count'] . ' student' . ((int)$c['student_count'] === 1 ? '' : 's'); ?></span>
                            <?php echo status_pill($c['status']); ?>
                        </span>
                        <span class="rd-muted rd-small"><?php echo e(class_period_label($c['start_date'], $c['end_date'])); ?></span>
                    </a>
                <?php endforeach; ?>
                <?php if ($totalPages > 1): ?>
                    <nav class="cls-pager" aria-label="Class list pages">
                        <?php if ($page > 1): ?><a class="rd-btn rd-btn-ghost rd-btn-sm" href="<?php echo e($qs(['page' => $page - 1, 'sel' => ''])); ?>">‹ Prev</a><?php endif; ?>
                        <span class="rd-muted rd-small">Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                        <?php if ($page < $totalPages): ?><a class="rd-btn rd-btn-ghost rd-btn-sm" href="<?php echo e($qs(['page' => $page + 1, 'sel' => ''])); ?>">Next ›</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>

            <?php if ($sel): $online = (int)$sel['is_online'] === 1; $count = count($roster); ?>
            <section class="rd-card rd-master-detail" aria-labelledby="clsTitle">
                <div class="rd-row rd-between" style="align-items:center;">
                    <h2 class="rd-h2" id="clsTitle"><?php echo e($sel['class_name']); ?> <span class="rd-tag <?php echo $online ? 'rd-tag-online' : 'rd-tag-neutral'; ?>" style="font-family:'Inter',Arial,sans-serif;vertical-align:middle;"><?php echo $online ? 'Online' : 'In-person'; ?></span></h2>
                    <?php echo status_pill($sel['status']); ?>
                </div>
                <div class="rd-muted" style="margin-top:4px;">
                    <?php echo e($sel['class_code']); ?> · <?php echo e($online ? 'Online · ' . $sel['branch_name'] : $sel['branch_name']); ?> · <?php echo e($sel['sessions'] ?: 'no weekly time'); ?> · usual teacher <?php echo e($sel['teacher_name'] ?: '—'); ?> · <?php echo e(class_period_label($sel['start_date'], $sel['end_date'])); ?>
                </div>

                <div class="rd-tabs" role="tablist" aria-label="Class sections" style="margin-top:14px;">
                    <a role="tab" href="<?php echo e($qs(['tab' => ''])); ?>" aria-selected="<?php echo $tab === 'students' ? 'true' : 'false'; ?>"><?php echo $online ? 'Bookings (' . $count . '/' . (int)$sel['capacity'] . ')' : 'Students (' . $count . ')'; ?></a>
                    <a role="tab" href="<?php echo e($qs(['tab' => 'details'])); ?>" aria-selected="<?php echo $tab === 'details' ? 'true' : 'false'; ?>">Details &amp; schedule</a>
                </div>

                <?php if ($tab === 'students'): ?>
                <div class="rd-stack" style="margin-top:16px;gap:14px;">
                    <?php if ($canStudents && $sel['status'] === 'ACTIVE'): ?>
                    <form method="post" action="students.php?id=<?php echo $selId; ?>" id="enrolForm">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="return_to" value="<?php echo e($returnTo); ?>">
                        <div class="rd-row" style="align-items:center;gap:10px;">
                            <label for="addQ" style="font-size:13px;font-weight:600;"><?php echo $online ? 'Book a student into this class' : 'Enrol a student'; ?></label>
                            <?php if (!is_branch_scoped() && !$online): ?>
                                <a class="rd-link rd-small" style="margin-left:auto;" href="<?php echo e($qs(['all_branches' => null]) . ($showAllBranches ? '' : '&all_branches=1')); ?>"><?php echo $showAllBranches ? 'Only this branch' : 'Show other branches'; ?></a>
                            <?php endif; ?>
                        </div>
                        <input id="addQ" class="rd-input" type="search" placeholder="Type a name or student code" autocomplete="off" style="margin-top:6px;">
                        <div class="cls-res" id="addRes" aria-live="polite"></div>
                        <p class="rd-muted rd-small" style="margin:6px 0 0;"><?php echo count($available); ?> student<?php echo count($available) === 1 ? '' : 's'; ?> available<?php echo $showAllBranches || $online ? '' : ' at ' . e($sel['branch_name']); ?>. Timetable clashes are checked when you add.</p>
                    </form>
                    <?php elseif ($sel['status'] !== 'ACTIVE'): ?>
                        <div class="rd-notice">This class is <?php echo e(strtolower($sel['status'])); ?>. Activate it under Details &amp; schedule to enrol students.</div>
                    <?php endif; ?>

                    <div class="rd-table-wrap"><table class="rd-table" style="min-width:560px;">
                        <thead><tr><th>Student</th><th>Level</th><th class="rd-r">Credits</th><th>Since</th><th></th></tr></thead>
                        <tbody>
                        <?php if (!$roster): ?><tr><td colspan="5" class="rd-muted" style="text-align:center;padding:20px;">No students yet.</td></tr><?php endif; ?>
                        <?php foreach ($roster as $r): ?>
                            <tr>
                                <td><a href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$r['id']; ?>" style="font-weight:600;"><?php echo e($r['full_name']); ?></a><div class="rd-muted rd-small"><?php echo e($r['student_code']); ?><?php echo $r['status'] !== 'ACTIVE' ? ' · inactive' : ''; ?></div></td>
                                <td><?php echo $r['level'] ? e($r['level']) : '<span class="rd-muted">Not set</span>'; ?></td>
                                <td class="rd-r"><?php echo $r['credits'] === null ? '<span class="rd-muted">—</span>' : '<span class="' . ($r['credits'] < 0 ? 'rd-neg' : '') . '">' . (int)$r['credits'] . '</span>'; ?></td>
                                <td class="rd-small" style="white-space:nowrap;"><?php echo $r['joined_date'] ? e(date('j M Y', strtotime($r['joined_date']))) : '—'; ?></td>
                                <td class="rd-r">
                                    <?php if ($canStudents): ?>
                                    <form method="post" action="students.php?id=<?php echo $selId; ?>" style="display:inline;" onsubmit="return confirm('Remove <?php echo e(addslashes($r['full_name'])); ?> from this class? Their attendance history is kept.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="student_id" value="<?php echo (int)$r['id']; ?>">
                                        <input type="hidden" name="return_to" value="<?php echo e($returnTo); ?>">
                                        <button type="submit" class="rd-btn rd-btn-danger rd-btn-sm"><?php echo $online ? 'Remove booking' : 'Remove'; ?></button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table></div>
                </div>
                <?php else: ?>
                <div class="rd-stack" style="margin-top:16px;gap:16px;">
                    <dl class="cls-dl">
                        <div><dt>Class type</dt><dd><?php echo $online ? 'Online' : 'In-person'; ?></dd></div>
                        <div><dt>Class name</dt><dd><?php echo e($sel['class_name']); ?></dd></div>
                        <div><dt>Class code</dt><dd><?php echo e($sel['class_code']); ?></dd></div>
                        <div><dt>Branch</dt><dd><?php echo e($sel['branch_name']); ?></dd></div>
                        <div><dt>Usual teacher</dt><dd><?php echo e($sel['teacher_name'] ?: '—'); ?></dd></div>
                        <div><dt><?php echo $online ? 'Seats' : 'Capacity'; ?></dt><dd><?php echo $sel['capacity'] !== null && $sel['capacity'] !== '' ? (int)$sel['capacity'] : '—'; ?></dd></div>
                        <?php if (!empty($sel['subject'])): ?><div><dt>Subject / level</dt><dd><?php echo e($sel['subject']); ?></dd></div><?php endif; ?>
                        <div><dt>First class</dt><dd><?php echo !empty($sel['start_date']) && $sel['start_date'] !== '0000-00-00' ? e(date('j M Y', strtotime($sel['start_date']))) : '—'; ?></dd></div>
                        <div><dt>Last class</dt><dd><?php echo !empty($sel['end_date']) && $sel['end_date'] !== '0000-00-00' ? e(date('j M Y', strtotime($sel['end_date']))) : 'Ongoing'; ?></dd></div>
                        <div><dt>Every week</dt><dd><?php echo e($sel['sessions'] ?: '—'); ?></dd></div>
                        <div><dt>Students</dt><dd><?php echo $online ? $count . ' of ' . (int)$sel['capacity'] . ' seats booked' : $count; ?></dd></div>
                        <div><dt>Status</dt><dd><?php echo status_pill($sel['status']); ?></dd></div>
                        <?php if ($online): ?><div class="cls-dl-wide"><dt>Meeting link</dt><dd><?php echo !empty($sel['meeting_link']) ? '<a href="' . e($sel['meeting_link']) . '" target="_blank" rel="noopener">' . e($sel['meeting_link']) . '</a>' : '—'; ?></dd></div><?php endif; ?>
                        <?php if ((float)($sel['fee_amount'] ?? 0) > 0): ?><div><dt>Per-class fee (old setting)</dt><dd><?php echo e(fee_type_label($sel['fee_type'] ?? '')); ?> · RM <?php echo e(number_format((float)$sel['fee_amount'], 2)); ?></dd></div><?php endif; ?>
                    </dl>
                    <div class="rd-muted rd-small">Fees are charged through packages. The old per-class fee shows above only for a class that still has one.</div>

                    <div class="rd-row rd-between" style="border-top:1px solid var(--border-light);padding-top:16px;gap:10px;">
                        <div class="rd-row" style="gap:8px;">
                            <?php if ($canEdit): ?>
                                <form method="post" action="toggle-status.php" style="margin:0;" onsubmit="return confirm('<?php echo $sel['status'] === 'ACTIVE' ? 'Deactivate this class? It stops running; history is kept.' : 'Activate this class again?'; ?>');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="id" value="<?php echo $selId; ?>">
                                    <input type="hidden" name="return_to" value="<?php echo e($returnToDetails); ?>">
                                    <button type="submit" class="rd-btn rd-btn-ghost"><?php echo $sel['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?></button>
                                </form>
                                <?php if ($sel['status'] === 'ACTIVE'): ?>
                                <form method="post" action="close.php" style="margin:0;" onsubmit="return confirm('Close and archive this class? It stops running and no one can book it. Attendance history is kept.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="id" value="<?php echo $selId; ?>">
                                    <input type="hidden" name="return_to" value="<?php echo e($returnToDetails); ?>">
                                    <button type="submit" class="rd-btn rd-btn-danger">Close &amp; archive</button>
                                </form>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (can('delete', 'module_classes')): ?>
                                <form method="post" action="delete.php" style="margin:0;" onsubmit="return confirm('Permanently delete this class? Only classes with no students, billing or attendance can be deleted.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="id" value="<?php echo $selId; ?>">
                                    <button type="submit" class="rd-btn rd-btn-danger" <?php echo $count > 0 ? 'disabled title="Has students — remove them or close the class instead"' : ''; ?>>Delete</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <div class="rd-row" style="gap:8px;">
                            <?php if ($online && $onlineEnabled): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/online-classes/view.php?id=<?php echo $selId; ?>">Bookings by date</a><?php endif; ?>
                            <?php if ($canEdit): ?><a class="rd-btn rd-btn-primary" href="edit.php?id=<?php echo $selId; ?>">Edit details &amp; schedule</a><?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
    </div>

<style>
.cls-top, .cls-bottom { display: flex; justify-content: space-between; align-items: center; gap: 8px; width: 100%; }
.cls-top b { color: var(--text-main); }
.cls-bottom { margin-top: 2px; }
.cls-pager { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-top: 4px; }
.cls-res { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
.cls-dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(200px, 100%), 1fr)); gap: 14px 18px; margin: 0; }
.cls-dl dt { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); margin-bottom: 3px; }
.cls-dl dd { margin: 0; font-size: 14.5px; color: var(--text-main); overflow-wrap: anywhere; }
.cls-dl-wide { grid-column: 1 / -1; }
@media (min-width: 900px) { .rd-master-detail { position: sticky; top: 16px; } }
</style>

<?php if ($sel && $available): ?>
<script>
(function () {
    var people = <?php echo json_encode(array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['full_name'], 'code' => $s['student_code']], $available), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
    var q = document.getElementById('addQ'), res = document.getElementById('addRes'), form = document.getElementById('enrolForm');
    if (!q || !res || !form) { return; }
    function render() {
        var term = q.value.trim().toLowerCase();
        res.innerHTML = '';
        if (term.length < 2) { return; }
        var hits = people.filter(function (p) { return (p.name + ' ' + p.code).toLowerCase().indexOf(term) >= 0; }).slice(0, 12);
        if (!hits.length) {
            var none = document.createElement('span');
            none.className = 'rd-muted rd-small';
            none.textContent = 'No available student matches “' + q.value + '”.';
            res.appendChild(none);
            return;
        }
        hits.forEach(function (p) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'rd-btn rd-btn-ghost rd-btn-sm';
            b.textContent = '+ ' + p.name + ' · ' + p.code;
            b.addEventListener('click', function () {
                var h = document.createElement('input');
                h.type = 'hidden'; h.name = 'student_ids[]'; h.value = p.id;
                form.appendChild(h);
                b.disabled = true;
                b.textContent = 'Adding ' + p.name + '…';
                form.submit();
            });
            res.appendChild(b);
        });
    }
    q.addEventListener('input', render);
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
