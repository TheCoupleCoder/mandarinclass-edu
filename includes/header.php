<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_login();

csrf_token();
enforce_csrf_protection();

$pageTitle = $pageTitle ?? 'Dashboard';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo e($pageTitle); ?> | <?php echo APP_NAME; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css">

    <script>
        window.CSRF_TOKEN = "<?php echo e(csrf_token()); ?>";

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
<body>

<div class="app-wrapper">