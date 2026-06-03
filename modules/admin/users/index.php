<?php
$pageTitle = 'User Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

if ($search !== '') {
    $stmt = $pdo->prepare("
        SELECT *
        FROM users
        WHERE username LIKE :search
           OR email LIKE :search
           OR full_name LIKE :search
           OR mobile_number LIKE :search
        ORDER BY id DESC
    ");
    $stmt->execute([
        'search' => '%' . $search . '%'
    ]);
} else {
    $stmt = $pdo->query("
        SELECT *
        FROM users
        ORDER BY id DESC
    ");
}

$users = $stmt->fetchAll();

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
        <div class="content-card">
            <div class="filter-form">
                <h2>Users</h2>
                <a href="create.php" class="primary-btn">
                    + Add User
                </a>
            </div>

            <form method="get" class="filter-form">
                <input
                    type="text"
                    name="search"
                    placeholder="Search by name, username, email, mobile..."
                    value="<?php echo e($search); ?>"
                    class="filter-input" style="width:300px;"
                >
                <button type="submit" class="btn-dark">
                    Search
                </button>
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
                            <td colspan="8">No users found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td><?php echo e($user['id']); ?></td>
                            <td><?php echo e($user['full_name']); ?></td>
                            <td><?php echo e($user['username']); ?></td>
                            <td><?php echo e($user['email']); ?></td>
                            <td><?php echo e($user['role']); ?></td>
                            <td><?php echo e($user['status']); ?></td>
                            <td><?php echo e($user['last_login']); ?></td>
                            <td>
                                <a href="edit.php?id=<?php echo e($user['id']); ?>">Edit</a>
                                |
                                <a href="reset-password.php?id=<?php echo e($user['id']); ?>">Reset Password</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this user status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
                                    <button type="submit" class="btn-link">
                                        <?php echo $user['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>