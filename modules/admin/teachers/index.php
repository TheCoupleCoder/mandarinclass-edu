<?php
$pageTitle = 'Teacher Management';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT 
        t.*,
        u.full_name,
        u.email,
        u.mobile_number,
        GROUP_CONCAT(b.branch_name SEPARATOR ', ') AS branches
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
    LEFT JOIN branches b ON tb.branch_id = b.id
";

$params = [];

// A branch admin sees only teachers assigned to their own branch. Joined
// (rather than filtered in the WHERE) so it survives the optional search
// clause below, which owns the WHERE keyword.
if (is_branch_scoped()) {
    $sql .= "
        INNER JOIN teacher_branches atb ON atb.teacher_id = t.id AND atb.branch_id = :scope_branch
    ";
    $params['scope_branch'] = (int)current_branch_id();
}

if ($search !== '') {
    $searchParam = '%' . $search . '%';
    $sql .= "
        WHERE u.full_name LIKE :s1
           OR u.email LIKE :s2
           OR t.employee_code LIKE :s3
           OR t.specialization LIKE :s4
    ";
    $params['s1'] = $searchParam;
    $params['s2'] = $searchParam;
    $params['s3'] = $searchParam;
    $params['s4'] = $searchParam;
}

$sql .= " GROUP BY t.id";

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY t.id DESC');

$teachers   = $pag['rows'];
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];


require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Management</h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Teachers</h2>
                </div>
                <a href="<?php echo BASE_URL; ?>/modules/admin/users/create.php?role=TEACHER" class="primary-btn">
                    + Add Teacher
                </a>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search teacher..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                    <?php if ($search !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/teachers/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Employee Code</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Branches</th>
                        <th>Specialization</th>
                        <th>Status</th>
                        <th>Public</th>
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($teachers)): ?>
                        <tr>
                            <td data-label="" colspan="9">No teachers found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($teachers as $teacher): ?>
                        <tr>
                            <td data-label="ID"><?php echo e($teacher['id']); ?></td>
                            <td data-label="Employee Code"><?php echo e($teacher['employee_code']); ?></td>
                            <td data-label="Name"><?php echo e($teacher['full_name']); ?></td>
                            <td data-label="Email"><?php echo e($teacher['email']); ?></td>
                            <td data-label="Branches"><?php echo e($teacher['branches']); ?></td>
                            <td data-label="Specialization"><?php echo e($teacher['specialization']); ?></td>
                            <td data-label="Status"><?php echo e($teacher['status']); ?></td>
                            <td data-label="Public">
                                <?php if (!empty($teacher['is_public'])): ?>
                                    <span class="pill pill-success">Public</span>
                                <?php else: ?>
                                    <span class="pill pill-danger">Hidden</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?teacher_id=<?php echo e($teacher['id']); ?>">View</a>
                                    <a href="edit.php?id=<?php echo e($teacher['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this teacher status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($teacher['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $teacher['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $teacher['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php if (can('delete', 'module_teachers')): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Delete this teacher profile? Their user account will remain. This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($teacher['id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>