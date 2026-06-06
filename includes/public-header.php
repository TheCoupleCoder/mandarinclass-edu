<?php
/**
 * Public (no-login) page layout. Includes auth.php for the session + config +
 * shared helpers, but never calls require_login(), so these pages are open to
 * the public. Shows a "Login" link, or "My Dashboard" if already signed in.
 */
require_once __DIR__ . '/auth.php';

$pageTitle  = $pageTitle ?? 'EDU Mandarin';
$cssVersion = @filemtime(__DIR__ . '/../assets/css/style.css') ?: time();

$publicLoggedIn = is_logged_in();
$teachersUrl    = BASE_URL . '/modules/public/teachers.php';
$waUrl          = 'https://wa.me/60166228057';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo e($pageTitle); ?> | <?php echo APP_NAME; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="description" content="EDU Mandarin — Malaysia's trusted Mandarin language school since 2005. Qualified native teachers, HSK preparation, online and in-person classes.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo $cssVersion; ?>">
</head>
<body class="public-body">

<header class="pub-nav">
    <a class="pub-brand" href="<?php echo $teachersUrl; ?>">EDU Mandarin</a>
    <nav class="pub-links">
        <a href="<?php echo $teachersUrl; ?>#about">About</a>
        <a href="<?php echo $teachersUrl; ?>#teachers">Our Teachers</a>
        <a href="<?php echo $teachersUrl; ?>#branches">Branches</a>
        <a href="<?php echo $waUrl; ?>" target="_blank" rel="noopener">WhatsApp</a>
        <?php if ($publicLoggedIn): ?>
            <a class="pub-login-btn" href="<?php echo BASE_URL; ?>/<?php echo dashboard_path_by_role(current_user_role()); ?>">My Dashboard</a>
        <?php else: ?>
            <a class="pub-login-btn" href="<?php echo BASE_URL; ?>/login.php">Login</a>
        <?php endif; ?>
    </nav>
</header>
