<?php
$pageTitle = 'Student Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Student'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>My Classes</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Attendance Rate</h3>
                <div class="number">0%</div>
            </div>

            <div class="dashboard-card">
                <h3>Outstanding Payment</h3>
                <div class="number">RM0</div>
            </div>

            <div class="dashboard-card">
                <h3>Completed Lessons</h3>
                <div class="number">0</div>
            </div>
        </div>

        <div class="content-card">
            <h2>Student Overview</h2>
            <p>This dashboard will show enrolled classes, attendance, payment history, and progress.</p>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>