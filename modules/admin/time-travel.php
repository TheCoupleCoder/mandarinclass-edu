<?php
$pageTitle = 'Time Travel (Testing)';

require_once __DIR__ . '/../../includes/header.php';

// SUPER_ADMIN only, and only where simulation is permitted (localhost).
if (!access_gate('@system.time_travel', current_user_role() === ROLE_SUPER_ADMIN) || !sim_date_enabled()) {
    redirect('index.php');
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $action = $_POST['action'] ?? '';

    if ($action === 'set') {
        $date = trim($_POST['sim_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $error = 'Please choose a valid date.';
        } else {
            $_SESSION['sim_date'] = $date;
            audit_log('SET_SIM_DATE', 'SYSTEM', 'Pretended today is ' . $date . ' (this browser only)');
            $success = 'Simulated date set to ' . $date . '. The whole app now treats this as "today".';
        }
    } elseif ($action === 'clear') {
        unset($_SESSION['sim_date']);
        audit_log('CLEAR_SIM_DATE', 'SYSTEM', 'Simulated date cleared');
        $success = 'Back to the real clock.';
    }
}

$active  = sim_date();                 // '' when off
$realNow = date('Y-m-d H:i');
$effToday = app_today('l, j M Y');     // reflects any active simulation

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Time Travel <span class="pill pill-warning">Testing</span></h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/dashboard.php">← Dashboard</a>
        </div>
    </div>

    <div class="page-content">
        <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert-success"><?php echo e($success); ?></div><?php endif; ?>

        <div class="content-card">
            <h2>Simulated date</h2>
            <p class="muted-text">
                Overrides what the app considers <strong>today</strong> — for enrollment dates,
                the attendance window, billing months and class closing — without changing the
                computer's clock. Affects only your session (and any account you impersonate).
                Database <em>created/updated</em> timestamps still use the real clock.
            </p>

            <p>
                <strong>Real clock:</strong> <?php echo e($realNow); ?><br>
                <strong>App sees today as:</strong>
                <?php if ($active !== ''): ?>
                    <span class="pill pill-danger"><?php echo e($effToday); ?> (simulated)</span>
                <?php else: ?>
                    <span class="pill pill-success"><?php echo e($effToday); ?> (real)</span>
                <?php endif; ?>
            </p>

            <form method="post" style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="set">
                <div>
                    <label>Jump to date</label>
                    <input type="date" name="sim_date" required class="form-control" style="margin-bottom:0;"
                           value="<?php echo e($active !== '' ? $active : date('Y-m-d')); ?>">
                </div>
                <button type="submit" class="primary-btn">Set simulated date</button>
            </form>

            <?php if ($active !== ''): ?>
            <form method="post" style="margin-top:10px;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="clear">
                <button type="submit" class="btn-dark">Reset to real clock</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
