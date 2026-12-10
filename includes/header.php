<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/functions.php';
require_login();

csrf_token();
enforce_csrf_protection();

// Roles & permissions: a last pass over the page takes out links, buttons and
// forms that lead to pages this person can't open (includes/access.php).
if (function_exists('access_filter_html') && function_exists('access_any_live') && access_any_live()) {
    ob_start('access_filter_html');
}

$pageTitle = $pageTitle ?? 'Dashboard';

$cssVersion = @filemtime(__DIR__ . '/../assets/css/style.css') ?: time();

// Accessibility preferences (text size / high contrast) from cookies, applied
// server-side so there is no flash of unstyled size on load.
$uiClasses = [];
$uiTextSize = $_COOKIE['ui_textsize'] ?? '';
if ($uiTextSize === 'large') {
    $uiClasses[] = 'ui-large';
} elseif ($uiTextSize === 'xlarge') {
    $uiClasses[] = 'ui-xlarge';
}
if (($_COOKIE['ui_contrast'] ?? '') === '1') {
    $uiClasses[] = 'ui-contrast';
}
$bodyClass = implode(' ', $uiClasses);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo e($pageTitle); ?> | <?php echo APP_NAME; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo $cssVersion; ?>">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/redesign.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/redesign.css') ?: time(); ?>">
    <script src="<?php echo BASE_URL; ?>/assets/js/redesign.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/redesign.js') ?: time(); ?>" defer></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/clock-location.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/clock-location.js') ?: time(); ?>" defer></script>

    <script>
        window.CSRF_TOKEN = "<?php echo e(csrf_token()); ?>";
        window.RD_BASE_URL = "<?php echo e(rtrim(BASE_URL, '/')); ?>";

        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('form').forEach(function (form) {
                const method = (form.getAttribute('method') || 'get').toLowerCase();

                if (method === 'post' && !form.querySelector('input[name="csrf_token"]')) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'csrf_token';
                    input.value = window.CSRF_TOKEN;
                    form.appendChild(input);
                }
            });
        });
    </script>
</head>
<body class="<?php echo e($bodyClass); ?>">
<?php echo staging_banner_html(); ?>

<?php if (!empty($_SESSION['impersonator_id'])): ?>
<div style="position:fixed;left:0;right:0;bottom:0;z-index:9999;background:#7a3a12;color:#fff;
            padding:8px 14px;display:flex;flex-wrap:wrap;align-items:center;gap:10px;
            font-size:14px;box-shadow:0 -2px 10px rgba(0,0,0,.25);">
    <span>
        Signed in as <strong><?php echo e($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'User'); ?></strong>
        (<?php echo e($_SESSION['role'] ?? ''); ?>) —
        impersonated by <?php echo e($_SESSION['impersonator_name'] ?? 'Super Admin'); ?>.
    </span>
    <?php if (!empty($_GET['imp_error'])): ?>
        <span style="background:#fff;color:#b00020;padding:2px 8px;border-radius:4px;">
            <?php echo e($_GET['imp_error']); ?>
        </span>
    <?php endif; ?>
    <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php"
          style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0;max-width:100%;">
        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
        <input type="hidden" name="action" value="start">
        <input type="text" name="username" placeholder="Switch to username…" required
               style="flex:1 1 130px;min-width:0;padding:4px 8px;border-radius:4px;border:none;font-size:13px;">
        <input type="password" name="confirm_password" placeholder="Super admin password" required autocomplete="off"
               style="flex:1 1 130px;min-width:0;padding:4px 8px;border-radius:4px;border:none;font-size:13px;">
        <button type="submit" style="padding:4px 10px;border:none;border-radius:4px;cursor:pointer;background:#102a43;color:#fff;">Switch</button>
    </form>
    <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
        <input type="hidden" name="action" value="stop">
        <button type="submit" style="padding:4px 10px;border:none;border-radius:4px;cursor:pointer;background:#fff;color:#7a3a12;font-weight:600;">
            Return to Super Admin
        </button>
    </form>
</div>
<?php endif; ?>

<?php if (function_exists('sim_date') && sim_date() !== ''): ?>
<div style="position:fixed;left:0;right:0;top:0;z-index:9999;background:#8a2b2b;color:#fff;
            padding:7px 14px;display:flex;flex-wrap:wrap;align-items:center;gap:12px;
            font-size:14px;box-shadow:0 2px 10px rgba(0,0,0,.25);">
    <span>⏱ <strong>Simulated date:</strong> <?php echo e(app_today('l, j M Y')); ?> — the app is treating this as today (testing).</span>
    <a href="<?php echo BASE_URL; ?>/modules/admin/time-travel.php"
       style="background:#fff;color:#8a2b2b;padding:2px 10px;border-radius:4px;font-weight:600;text-decoration:none;">Change / reset</a>
</div>
<?php endif; ?>

<div class="app-wrapper">