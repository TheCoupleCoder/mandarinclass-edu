<?php
$pageTitle = 'Branch Management';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('view', 'module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();
ensure_branch_short_codes($pdo);

$search = trim($_GET['search'] ?? '');

$sql    = "SELECT * FROM branches WHERE 1 = 1";
$params = [];

// A branch admin sees exactly one row: their own branch, read-only. The
// create/edit/delete endpoints already refuse them (module_branches is
// view-only in the matrix); this keeps the other branches off the screen.
$sql .= branch_scope_sql('id', $params);

if ($search !== '') {
    // Distinct placeholders — :search can't be reused with EMULATE_PREPARES=false.
    $sql .= " AND (branch_code LIKE :s1 OR branch_name LIKE :s2
                   OR contact_number LIKE :s3 OR email LIKE :s4)";
    $like = '%' . $search . '%';
    $params['s1'] = $like; $params['s2'] = $like; $params['s3'] = $like; $params['s4'] = $like;
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY id DESC');

$branches   = $pag['rows'];
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];


require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Branch Management</h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <h2>Branches</h2>
                <?php if (can('create', 'module_branches')): ?>
                <a href="create.php" class="primary-btn">
                    + Add Branch
                </a>
                <?php endif; ?>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search by code, name, contact, email..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                    <?php if ($search !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/branches/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Code</th>
                        <th>Short form</th>
                        <th>Branch Name</th>
                        <th>Contact</th>
                        <th>Email</th>
                        <th>Postcode</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($branches)): ?>
                        <tr>
                            <td data-label="" colspan="9">No branches found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($branches as $branch): ?>
                        <tr>
                            <td data-label="ID"><?php echo e($branch['id']); ?></td>
                            <td data-label="Code"><?php echo e($branch['branch_code']); ?></td>
                            <td data-label="Short form"><?php echo e($branch['short_code'] ?? ''); ?></td>
                            <td data-label="Branch Name"><?php echo e($branch['branch_name']); ?></td>
                            <td data-label="Contact"><?php echo e($branch['contact_number']); ?></td>
                            <td data-label="Email"><?php echo e($branch['email']); ?></td>
                            <td data-label="Postcode"><?php echo e($branch['postcode']); ?></td>
                            <td data-label="Status"><?php echo e($branch['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if (can('edit', 'module_branches')): ?>
                                    <a href="edit.php?id=<?php echo e($branch['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this branch status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($branch['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $branch['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $branch['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (can('delete', 'module_branches')): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this branch? This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($branch['id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (!can('edit', 'module_branches') && !can('delete', 'module_branches')): ?>
                                        <span class="muted">View only</span>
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