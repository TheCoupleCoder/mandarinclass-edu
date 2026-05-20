<?php
$pageTitle = 'Admin Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Admin Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Students</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Total Teachers</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Active Classes</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Pending Payments</h3>
                <div class="number">0</div>
            </div>
        </div>

        <div class="content-card">
            <h2>System Overview</h2>
            <p>This dashboard will show student, teacher, class, attendance, billing, and report summaries.</p>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>