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
        <div><a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="rd-back">← My profile</a><h1>Change password</h1></div>
    </div>

    <div class="page-content">
        <div class="rd-card" style="max-width:560px;">
            <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>
            <?php if ($success): ?><div class="alert-success"><?php echo e($success); ?> Use it next time you sign in.</div><?php endif; ?>

            <form method="post" class="rd-stack" style="gap:16px;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <div class="rd-field"><label for="cur">Current password</label>
                    <input id="cur" type="password" name="current_password" required autocomplete="current-password" class="rd-input js-pw"></div>
                <div class="rd-field"><label for="np">New password</label>
                    <input id="np" type="password" name="new_password" required minlength="8" autocomplete="new-password" class="rd-input js-pw"></div>
                <div class="rd-field"><label for="cp">Confirm new password</label>
                    <input id="cp" type="password" name="confirm_password" required minlength="8" autocomplete="new-password" class="rd-input js-pw"></div>
                <label class="rd-check"><input type="checkbox" id="showPw"> Show passwords</label>
                <div class="rd-stack" style="gap:6px;font-size:13px;">
                    <div><span class="js-r-len" aria-hidden="true">○</span> At least 8 characters</div>
                    <div><span class="js-r-match" aria-hidden="true">○</span> Both new passwords match</div>
                </div>
                <div class="rd-row" style="justify-content:flex-end;border-top:1px solid var(--border-light);padding-top:16px;">
                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="rd-btn rd-btn-dark">Cancel</a>
                    <button type="submit" class="rd-btn rd-btn-primary">Change password</button>
                </div>
                <div class="rd-muted rd-small">Forgot your current password? Ask the office to reset it.</div>
            </form>
        </div>
    </div>
<script>
(function () {
    var np = document.getElementById('np'), cp = document.getElementById('cp');
    function tick(el, ok) { el.textContent = ok ? '✓' : '○'; el.style.color = ok ? 'var(--rd-ok-fg)' : 'var(--text-muted)'; el.style.fontWeight = ok ? '700' : '400'; }
    function check() { tick(document.querySelector('.js-r-len'), np.value.length >= 8); tick(document.querySelector('.js-r-match'), np.value.length > 0 && np.value === cp.value); }
    np.addEventListener('input', check); cp.addEventListener('input', check);
    document.getElementById('showPw').addEventListener('change', function (e) {
        document.querySelectorAll('.js-pw').forEach(function (i) { i.type = e.target.checked ? 'text' : 'password'; });
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
