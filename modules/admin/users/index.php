<?php
$pageTitle = 'User Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('view', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

if ($search !== '') {
    $searchParam = '%' . $search . '%';
    if(current_user_role() == ROLE_SUPER_ADMIN){
        $stmt = $pdo->prepare("
            SELECT *
            FROM users
            WHERE username LIKE :s1
            OR email LIKE :s2
            OR full_name LIKE :s3
            OR mobile_number LIKE :s4
            ORDER BY id DESC
        ");
        $stmt->execute([
            's1' => $searchParam,
            's2' => $searchParam,
            's3' => $searchParam,
            's4' => $searchParam,
        ]);
    } else {
        $stmt = $pdo->prepare("
            SELECT *
            FROM users
            WHERE (
                username LIKE :s1
                OR email LIKE :s2
                OR full_name LIKE :s3
                OR mobile_number LIKE :s4
            )
            AND role != 'SUPER_ADMIN'
            ORDER BY id DESC
        ");
        $stmt->execute([
            's1' => $searchParam,
            's2' => $searchParam,
            's3' => $searchParam,
            's4' => $searchParam,
        ]);
    }
} else {
    if(current_user_role() == ROLE_SUPER_ADMIN){
        $stmt = $pdo->query("
            SELECT *
            FROM users
            ORDER BY id DESC
        ");
    } else {
        $stmt = $pdo->query("
            SELECT *
            FROM users
            WHERE ROLE != 'SUPER_ADMIN'
            ORDER BY id DESC
        ");
    }
}

$users = $stmt->fetchAll();

$flashSuccess = isset($_GET['deleted']) ? 'User deleted successfully.' : '';
$flashError   = isset($_GET['error'])   ? urldecode($_GET['error'])    : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>User Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>
        <?php if ($flashError): ?>
            <div class="alert-error"><?php echo e($flashError); ?></div>
        <?php endif; ?>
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
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>