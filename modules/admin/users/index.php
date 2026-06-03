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
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <h2>Users</h2>
                <a href="create.php" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                    + Add User
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search by name, username, email, mobile..."
                    value="<?php echo e($search); ?>"
                    style="padding:10px;width:300px;border:1px solid #ddd;border-radius:8px;"
                >
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    Search
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">ID</th>
                        <th style="padding:12px;text-align:left;">Name</th>
                        <th style="padding:12px;text-align:left;">Username</th>
                        <th style="padding:12px;text-align:left;">Email</th>
                        <th style="padding:12px;text-align:left;">Role</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Last Login</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td colspan="8" style="padding:14px;">No users found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($users as $user): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($user['id']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['full_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['username']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['email']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['role']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['status']); ?></td>
                            <td style="padding:12px;"><?php echo e($user['last_login']); ?></td>
                            <td style="padding:12px;">
                                <a href="edit.php?id=<?php echo e($user['id']); ?>">Edit</a>
                                |
                                <a href="reset-password.php?id=<?php echo e($user['id']); ?>">Reset Password</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this user status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
                                    <button type="submit" style="background:none;border:none;color:#102a43;cursor:pointer;padding:0;font-size:inherit;">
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