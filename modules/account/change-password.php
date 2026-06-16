<?php
$pageTitle = 'Change Password';

require_once __DIR__ . '/../../includes/header.php';
require_login();

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';
$success = '';

$userId = $_SESSION['user_id'] ?? 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $currentPassword = $_POST['current_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if ($currentPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $error = 'Please fill in all password fields.';
    } elseif (strlen($newPassword) < 8) {
        $error = 'New password must be at least 8 characters.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'New password and confirm password do not match.';
    } elseif ($currentPassword === $newPassword) {
        $error = 'New password must be different from current password.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, password_hash
            FROM users
            WHERE id = :id
            LIMIT 1
        ");

        $stmt->execute([
            'id' => $userId
        ]);

        $user = $stmt->fetch();

        if (!$user) {
            $error = 'User account not found.';
        } elseif (!password_verify($currentPassword, $user['password_hash'])) {
            $error = 'Current password is incorrect.';
        } else {
            try {
                $newPasswordHash = password_hash($newPassword, PASSWORD_DEFAULT);

                $updateStmt = $pdo->prepare("
                    UPDATE users
                    SET password_hash = :password_hash
                    WHERE id = :id
                ");

                $updateStmt->execute([
                    'password_hash' => $newPasswordHash,
                    'id' => $userId
                ]);

                $success = 'Password changed successfully.';
                audit_log('CHANGE_PASSWORD', 'ACCOUNT', 'User changed own password.');
            } catch (PDOException $e) {
                $error = 'Failed to change password. Please try again.';
            }
        }
    }
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Change Password</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card" style="max-width:650px;">
            <h2>Change Your Password</h2>
            <p class="muted-text">
                Please enter your current password and choose a new password.
            </p>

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

                <label>Current Password *</label>
                <input
                    type="password"
                    name="current_password"
                    required
                    autocomplete="current-password"
                    class="form-control"
                >

                <label>New Password *</label>
                <input
                    type="password"
                    name="new_password"
                    required
                    autocomplete="new-password"
                    minlength="8"
                    class="form-control"
                >

                <label>Confirm New Password *</label>
                <input
                    type="password"
                    name="confirm_password"
                    required
                    autocomplete="new-password"
                    minlength="8"
                    class="form-control-lg"
                >

                <button type="submit" class="primary-btn">
                    Update Password
                </button>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>