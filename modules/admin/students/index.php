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

$sql = "
    SELECT
        s.*,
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
        INNER JOIN student_branches asb ON asb.student_id = s.id AND asb.branch_id = :scope_branch
    ";
    $params['scope_branch'] = (int)current_branch_id();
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
        <h1><?php echo $isTeacher ? 'Students' : 'Student Management'; ?></h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Students</h2>
                </div>
                <?php if (can('create', 'module_students')): ?>
                <a href="<?php echo BASE_URL; ?>/modules/admin/users/create.php?role=STUDENT" class="primary-btn">
                    + Add Student
                </a>
                <?php endif; ?>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search student..." value="<?php echo e($search); ?>">
                    <select name="learner_type" onchange="this.form.submit()">
                        <option value="">All learner types</option>
                        <?php foreach (learner_type_options() as $ltValue => $ltLabel): ?>
                            <option value="<?php echo e($ltValue); ?>" <?php echo $learnerType === $ltValue ? 'selected' : ''; ?>><?php echo e($ltLabel); ?></option>
                        <?php endforeach; ?>
                        <option value="UNSET" <?php echo $learnerType === 'UNSET' ? 'selected' : ''; ?>>Not set</option>
                    </select>
                    <button type="submit">Search</button>
                    <?php if ($search !== '' || $learnerType !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Name</th>
                        <th>Type</th>
                        <th>Email</th>
                        <th>Branches</th>
                        <th>Level</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $student): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                            <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                            <td data-label="Type">
                                <?php if (empty($student['learner_type'])): ?>
                                    <span class="muted-text">Not set</span>
                                <?php else: ?>
                                    <span class="learner-badge learner-<?php echo e(strtolower($student['learner_type'])); ?>"><?php echo e(learner_type_label($student['learner_type'])); ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Email"><?php echo e($student['email']); ?></td>
                            <td data-label="Branches"><?php echo e($student['branches']); ?></td>
                            <td data-label="Level">
                                <?php $sLevel = $levelByStudent[$student['id']] ?? null; ?>
                                <?php if ($sLevel === null): ?>
                                    <span class="muted-text">No level</span>
                                <?php else: ?>
                                    <div style="white-space:nowrap;margin-bottom:3px;font-weight:600;"><?php echo e($sLevel['level_name']); ?></div>
                                    <?php $bal = $creditByStudent[$student['id']] ?? 0; ?>
                                    <span class="credit-badge <?php echo $bal <= 0 ? 'credit-badge-zero' : ''; ?>"><?php echo $bal; ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Status"><?php echo status_pill($student['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?student_id=<?php echo e($student['id']); ?>">View</a>
                                    <?php if (can('edit', 'module_students')): ?>
                                    <a href="edit.php?id=<?php echo e($student['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this student status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($student['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $student['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $student['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (can('delete', 'module_students')): ?>
                                    <a href="delete-confirm.php?id=<?php echo e($student['id']); ?>" class="btn-link action-danger">Delete</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($students)): ?>
                        <tr>
                            <td data-label="" colspan="8">No students found.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<style>
.credit-badge {
    font-size:12px; font-weight:600; color:#1c7a3d; background:#e3f5e8;
    padding:2px 9px; border-radius:999px; white-space:nowrap;
}
.credit-badge-zero { color:#b00020; background:#ffe4e4; }
.learner-badge {
    font-size:12px; font-weight:600; padding:2px 9px; border-radius:999px; white-space:nowrap;
}
.learner-adult { color:#1f4e8c; background:#e3edfa; }
.learner-kid   { color:#8a4b00; background:#fff0d9; }
</style>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>