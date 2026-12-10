<?php
$pageTitle = 'Student Management';

require_once __DIR__ . '/../../../includes/header.php';

$isTeacher = current_user_role() === ROLE_TEACHER;

if (!is_admin_role() && !$isTeacher) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('view', 'module_students');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo);       // DDL — levels/programmes, for each student's own level
ensure_credits_schema($pdo);        // DDL — credit_ledger
ensure_student_levels_schema($pdo); // DDL — student_levels, for student_current_level()
ensure_student_learner_type_column($pdo); // DDL — students.learner_type (Adult / Kid)
ensure_branch_short_codes($pdo);          // DDL — branches.short_code + one-time student re-code

// A teacher only sees students at a branch they're assigned to (read-only —
// module_students grants teachers 'view' only, so Add/Edit/Deactivate/Delete
// below stay hidden via the existing can() checks).
$teacherId = null;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacherId = (int)$tStmt->fetchColumn() ?: null;
    if (!$teacherId) {
        render_error_page('Teacher profile not found.', 404);
    }
}

$search = trim($_GET['search'] ?? '');
// Learner type filter: ADULT / KID, or UNSET for students not categorised yet.
$learnerType = strtoupper(trim($_GET['learner_type'] ?? ''));
if ($learnerType !== 'UNSET' && learner_type_from_input($learnerType) === null) {
    $learnerType = '';
}

// Redesign filters: status (default Active), level, and "show only" quick filters.
$status = strtoupper(trim($_GET['status'] ?? 'ACTIVE'));
if (!in_array($status, ['ACTIVE', 'INACTIVE', 'ALL'], true)) {
    $status = 'ACTIVE';
}
$levelFilter = (int)($_GET['level'] ?? 0);

// Branch filter: a teacher picks from their own branches, an admin from every
// branch, a branch admin from their own branches (no picker when just one).
$branchOptions = [];
if ($isTeacher) {
    $boStmt = $pdo->prepare("
        SELECT b.id, b.branch_name, b.short_code
        FROM branches b
        INNER JOIN teacher_branches tb ON tb.branch_id = b.id AND tb.teacher_id = :teacher_id
        WHERE b.status = 'ACTIVE'
        ORDER BY b.branch_name
    ");
    $boStmt->execute(['teacher_id' => $teacherId]);
    $branchOptions = $boStmt->fetchAll();
} elseif (!is_branch_scoped()) {
    $branchOptions = $pdo->query("SELECT id, branch_name, short_code FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name")->fetchAll();
} elseif (count(current_branch_ids()) > 1) {
    // A branch admin over several branches picks among their own.
    $boParams = [];
    $boStmt = $pdo->prepare("SELECT id, branch_name, short_code FROM branches WHERE status = 'ACTIVE'"
        . branch_scope_sql('id', $boParams) . " ORDER BY branch_name");
    $boStmt->execute($boParams);
    $branchOptions = $boStmt->fetchAll();
}
$branchFilter = (int)($_GET['branch'] ?? 0);
if (!in_array($branchFilter, array_map('intval', array_column($branchOptions, 'id')), true)) {
    $branchFilter = 0;
}
$quick = $_GET['quick'] ?? '';
if (!in_array($quick, ['', 'owes', 'nolevel', 'noclass', 'deposit'], true)) {
    $quick = '';
}
ensure_deposits_schema($pdo);
$owedMap = credit_owed_by_student($pdo);
$levelOptions = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

$sql = "
    SELECT
        s.*,
        (SELECT COUNT(*) FROM student_classes scx WHERE scx.student_id = s.id) AS class_count,
        u.full_name,
        u.email,
        u.mobile_number,
        GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN student_branches sb ON s.id = sb.student_id
    LEFT JOIN branches b ON sb.branch_id = b.id
";

$params = [];

if ($isTeacher) {
    $sql .= "
        INNER JOIN student_branches tsb ON tsb.student_id = s.id
        INNER JOIN teacher_branches tb  ON tb.branch_id = tsb.branch_id AND tb.teacher_id = :teacher_id
    ";
    $params['teacher_id'] = $teacherId;
}

// A branch admin sees only students based at their own branch. Joined the same
// way as the teacher scope above (a student may attend several branches, so
// this is an "attends my branch" test, not an equality on one column).
if (is_branch_scoped()) {
    $sql .= "
        INNER JOIN student_branches asb ON asb.student_id = s.id AND " . branch_scope_in('asb.branch_id', current_branch_ids() ?: [0], $params, 'scope_branch') . "
    ";
}

$where = [];

if ($search !== '') {
    // Distinct placeholders: with PDO::ATTR_EMULATE_PREPARES=false, a named
    // placeholder cannot be reused across multiple tokens (throws HY093).
    $where[] = "(
        u.full_name LIKE :s1
        OR u.email LIKE :s2
        OR s.student_code LIKE :s3
        OR u.mobile_number LIKE :s4
    )";
    $like = '%' . $search . '%';
    $params['s1'] = $like;
    $params['s2'] = $like;
    $params['s3'] = $like;
    $params['s4'] = $like;
}

if ($learnerType === 'UNSET') {
    $where[] = "s.learner_type IS NULL";
} elseif ($learnerType !== '') {
    $where[] = "s.learner_type = :learner_type";
    $params['learner_type'] = $learnerType;
}

if ($status !== 'ALL') {
    $where[] = "s.status = :st_filter";
    $params['st_filter'] = $status;
}
if ($branchFilter > 0) {
    $where[] = "EXISTS (SELECT 1 FROM student_branches sbf WHERE sbf.student_id = s.id AND sbf.branch_id = :br_filter)";
    $params['br_filter'] = $branchFilter;
}
if ($levelFilter > 0) {
    $where[] = "EXISTS (SELECT 1 FROM student_levels slf WHERE slf.student_id = s.id AND slf.status = 'ACTIVE' AND slf.level_id = :lv_filter)";
    $params['lv_filter'] = $levelFilter;
}
if ($quick === 'owes') {
    $owedIds = array_keys($owedMap);
    $where[] = $owedIds ? 's.id IN (' . implode(',', array_map('intval', $owedIds)) . ')' : '1 = 0';
} elseif ($quick === 'nolevel') {
    $where[] = "NOT EXISTS (SELECT 1 FROM student_levels sln WHERE sln.student_id = s.id AND sln.status = 'ACTIVE')";
} elseif ($quick === 'noclass') {
    $where[] = "NOT EXISTS (SELECT 1 FROM student_classes scn WHERE scn.student_id = s.id)";
} elseif ($quick === 'deposit') {
    $where[] = "EXISTS (SELECT 1 FROM student_deposits sdq WHERE sdq.student_id = s.id AND sdq.status = 'HELD')";
}

if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}

$sql .= " GROUP BY s.id";

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY s.id DESC');

$students   = $pag['rows'];
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];

// Each student's own current level and credit balance — both GLOBAL now, the
// same at every branch, so this is one lookup per student rather than a
// per-branch breakdown.
$studentIds      = array_column($students, 'id');
$levelByStudent  = [];
$creditByStudent = [];
if (!empty($studentIds)) {
    $ph = implode(',', array_fill(0, count($studentIds), '?'));

    $slStmt = $pdo->prepare("
        SELECT sl.student_id, sl.level_id, l.name AS level_name, p.name AS programme_name
        FROM student_levels sl
        INNER JOIN levels     l ON sl.level_id  = l.id
        INNER JOIN programmes p ON l.programme_id = p.id
        WHERE sl.student_id IN ($ph) AND sl.status = 'ACTIVE'
    ");
    $slStmt->execute($studentIds);
    foreach ($slStmt->fetchAll() as $r) {
        $levelByStudent[(int)$r['student_id']] = [
            'level_id'   => (int)$r['level_id'],
            'level_name' => $r['programme_name'] . ' · ' . $r['level_name'],
        ];
    }

    foreach ($studentIds as $sid) {
        $lvl = $levelByStudent[$sid] ?? null;
        if ($lvl !== null) {
            $creditByStudent[$sid] = credit_balance($pdo, $sid, $lvl['level_id']);
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Students</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>

    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-muted"><?php echo $isTeacher ? 'Students at your branches.' : 'Click a name to see and do everything for that student.'; ?></div>
            <div class="rd-row">
                <?php if (!$isTeacher && can('create', 'module_billing')): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php">Take payment</a><?php endif; ?>
                <?php if (can('create', 'module_students')): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/students/new.php">+ New student</a><?php endif; ?>
            </div>
        </div>

        <form method="get" class="rd-card" style="padding:16px 18px;">
            <div class="rd-row">
                <label class="rd-sr" for="q">Search students</label>
                <input id="q" type="search" name="search" class="rd-input" placeholder="Name, student code, email or phone" value="<?php echo e($search); ?>" style="flex:1 1 260px;max-width:380px;">
                <?php if (count($branchOptions) > 1): ?>
                <label class="rd-sr" for="br">Branch</label>
                <select id="br" name="branch" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value=""><?php echo $isTeacher ? 'All my branches' : 'All branches'; ?></option>
                    <?php foreach ($branchOptions as $bo): ?><option value="<?php echo (int)$bo['id']; ?>" <?php echo $branchFilter === (int)$bo['id'] ? 'selected' : ''; ?>><?php echo e($bo['branch_name'] . ($bo['short_code'] ? ' (' . $bo['short_code'] . ')' : '')); ?></option><?php endforeach; ?>
                </select>
                <?php endif; ?>
                <label class="rd-sr" for="lt">Kids or adults</label>
                <select id="lt" name="learner_type" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value="">Kids &amp; adults</option>
                    <?php foreach (learner_type_options() as $ltValue => $ltLabel): ?>
                        <option value="<?php echo e($ltValue); ?>" <?php echo $learnerType === $ltValue ? 'selected' : ''; ?>><?php echo e($ltLabel); ?>s only</option>
                    <?php endforeach; ?>
                    <option value="UNSET" <?php echo $learnerType === 'UNSET' ? 'selected' : ''; ?>>Type not set</option>
                </select>
                <label class="rd-sr" for="lv">Level</label>
                <select id="lv" name="level" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value="">All levels</option>
                    <?php foreach ($levelOptions as $lo): ?><option value="<?php echo (int)$lo['id']; ?>" <?php echo $levelFilter === (int)$lo['id'] ? 'selected' : ''; ?>><?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?></option><?php endforeach; ?>
                </select>
                <label class="rd-sr" for="st">Status</label>
                <select id="st" name="status" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>Active</option>
                    <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>Inactive</option>
                    <option value="ALL" <?php echo $status === 'ALL' ? 'selected' : ''; ?>>All</option>
                </select>
                <input type="hidden" name="quick" value="<?php echo e($quick); ?>">
                <button type="submit" class="rd-btn rd-btn-dark">Search</button>
                <?php if ($search !== '' || $learnerType !== '' || $branchFilter || $levelFilter || $status !== 'ACTIVE' || $quick !== ''): ?>
                    <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="rd-link">Clear</a>
                <?php endif; ?>
            </div>
            <?php if (!$isTeacher): ?>
            <div class="rd-row" style="margin-top:12px;gap:8px;" role="group" aria-label="Show only">
                <span class="rd-muted rd-small">Show only:</span>
                <?php
                $qp = $_GET; unset($qp['page']);
                foreach (['owes' => 'Owe classes', 'nolevel' => 'No level set', 'noclass' => 'Not in a class', 'deposit' => 'Deposit held'] as $qk => $ql):
                    $qp['quick'] = $quick === $qk ? '' : $qk;
                ?>
                    <a class="rd-pill <?php echo $quick === $qk ? 'is-on' : ''; ?>" href="?<?php echo e(http_build_query($qp)); ?>"><?php echo $ql; ?></a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </form>

        <section class="rd-card" style="padding:8px 18px 14px;">
            <div class="rd-table-wrap">
                <?php $showBranchCol = count($branchOptions) > 1; ?>
                <table class="rd-table" style="min-width:<?php echo $showBranchCol ? 900 : 780; ?>px;">
                    <thead><tr><th>Student</th><th>Kids / Adult</th><?php if ($showBranchCol): ?><th>Branch</th><?php endif; ?><th>Level</th><th class="rd-r">Classes</th><th class="rd-r">Credits</th><th class="rd-r">Owes</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($students as $student):
                        $sid = (int)$student['id'];
                        $sLevel = $levelByStudent[$sid] ?? null;
                        $bal = $creditByStudent[$sid] ?? null;
                        $owe = $owedMap[$sid]['owed'] ?? 0;
                        $viewUrl = $isTeacher
                            ? BASE_URL . '/modules/account/profile.php?student_id=' . $sid
                            : BASE_URL . '/modules/admin/students/view.php?id=' . $sid;
                    ?>
                        <tr>
                            <td><a href="<?php echo e($viewUrl); ?>" style="font-weight:600;"><?php echo e($student['full_name']); ?></a><div class="rd-muted rd-small"><?php echo e($student['student_code']); ?></div></td>
                            <td><?php if (empty($student['learner_type'])): ?><span class="rd-muted">Not set</span><?php else: ?><span class="rd-tag <?php echo $student['learner_type'] === 'KID' ? 'rd-tag-warn' : 'rd-tag-info'; ?>"><?php echo e(learner_type_label($student['learner_type'])); ?></span><?php endif; ?></td>
                            <?php if ($showBranchCol): ?><td><?php echo e($student['branches'] ?: '—'); ?></td><?php endif; ?>
                            <td><?php echo $sLevel ? '<span class="rd-tag rd-tag-neutral">' . e($sLevel['level_name']) . '</span>' : '<span class="rd-tag rd-tag-warn">Not set</span>'; ?></td>
                            <td class="rd-r"><?php echo (int)$student['class_count'] ?: '<span class="rd-muted">None</span>'; ?></td>
                            <td class="rd-r"><?php echo $bal === null ? '<span class="rd-muted">—</span>' : '<span class="' . ($bal < 0 ? 'rd-neg' : '') . '">' . (int)$bal . '</span>'; ?></td>
                            <td class="rd-r"><?php echo $owe > 0 ? '<span class="rd-neg">RM ' . number_format($owe, 2) . '</span>' : '<span class="rd-muted">—</span>'; ?></td>
                            <td><?php echo status_pill($student['status']); ?></td>
                            <td class="rd-r" style="white-space:nowrap;">
                                <?php if (!$isTeacher && can('create', 'module_billing') && $student['status'] === 'ACTIVE'): ?>
                                    <a href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php?student_id=<?php echo $sid; ?>" class="rd-small">Take payment</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($students)): ?><tr><td colspan="<?php echo $showBranchCol ? 9 : 8; ?>" class="rd-muted" style="text-align:center;padding:24px;">No students match. Try clearing the filters.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </section>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
