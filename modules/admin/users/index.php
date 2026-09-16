<?php
$pageTitle = 'User Management';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('view', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql    = "SELECT * FROM users WHERE 1 = 1";
$params = [];

if (current_user_role() !== ROLE_SUPER_ADMIN) {
    $sql .= " AND role != 'SUPER_ADMIN'";
}

// A branch admin manages only the two branch-level roles, and only at their
// own branch — every admin-tier account is filtered out here.
$sql .= branch_scope_users_sql('id', $params);

if ($search !== '') {
    $sql .= " AND (username LIKE :s1 OR email LIKE :s2 OR full_name LIKE :s3 OR mobile_number LIKE :s4)";
    $like = '%' . $search . '%';
    $params['s1'] = $like; $params['s2'] = $like; $params['s3'] = $like; $params['s4'] = $like;
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY id DESC');

$users      = $pag['rows'];
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];


require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>User Management</h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Users</h2>
                </div>

                <a href="create.php" class="primary-btn">
                    + Add User
                </a>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search by name, username, email, mobile..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                    <?php if ($search !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td data-label="" colspan="8">No users found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td data-label="ID"><?php echo e($user['id']); ?></td>
                            <td data-label="Name"><?php echo e($user['full_name']); ?></td>
                            <td data-label="Username"><?php echo e($user['username']); ?></td>
                            <td data-label="Email"><?php echo e($user['email']); ?></td>
                            <td data-label="Role"><?php echo e($user['role']); ?></td>
                            <td data-label="Status"><?php echo e($user['status']); ?></td>
                            <td data-label="Last Login"><?php echo e($user['last_login']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if ($user['role'] === ROLE_STUDENT): ?>
                                        <?php if (current_user_role() === ROLE_SUPER_ADMIN || is_feature_enabled('module_students')): ?>
                                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?user_id=<?php echo e($user['id']); ?>">View</a>
                                        <?php endif; ?>
                                    <?php elseif ($user['role'] === ROLE_TEACHER): ?>
                                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?user_id=<?php echo e($user['id']); ?>">View</a>
                                    <?php else: ?>
                                        <a href="view.php?id=<?php echo e($user['id']); ?>">View</a>
                                    <?php endif; ?>
                                    <a href="edit.php?id=<?php echo e($user['id']); ?>">Edit</a>
                                    <a href="reset-password.php?id=<?php echo e($user['id']); ?>">Reset Password</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this user status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $user['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $user['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php if (can('delete', 'module_users') && (int)$user['id'] !== (int)$_SESSION['user_id']): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this user? This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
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