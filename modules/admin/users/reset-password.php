<?php
$pageTitle = 'Reset Password';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('edit', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT users.*, " . access_home_role_sql('users.id') . " AS home_role FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}
$user['role'] = (string)$user['home_role']; // main role (user_roles), phase 5

// Branch admin: only the teachers and students of their own branch.
require_user_branch_access($pdo, $user);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($newPassword === '' || $confirmPassword === '') {
        $error = 'Please enter and confirm the new password.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match.';
    } elseif (strlen($newPassword) < 6) {
        $error = 'Password must be at least 6 characters.';
    } else {
        $stmt = $pdo->prepare("
            UPDATE users
            SET password_hash = :password_hash
            WHERE id = :id
        ");

        $stmt->execute([
            'password_hash' => password_hash($newPassword, PASSWORD_DEFAULT),
            'id' => $id
        ]);

        audit_log('RESET_PASSWORD', 'USERS', 'Set a new password for ' . $user['full_name'], [
            'entity' => ['user', $id, $user['full_name']],
        ]);

        $success = 'Password reset successfully.';
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Reset Password</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <p>Reset password for: <strong><?php echo e($user['full_name']); ?></strong></p>

            <?php if ($error): ?>
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-success">
                    <?php echo e($success); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>New Password</label>
                <input type="password" name="new_password" required class="form-control">

                <label>Confirm Password</label>
                <input type="password" name="confirm_password" required class="form-control-lg">

                <button type="submit" class="primary-btn">
                    Reset Password
                </button>

                <a href="index.php" class="ml-10">Back</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>