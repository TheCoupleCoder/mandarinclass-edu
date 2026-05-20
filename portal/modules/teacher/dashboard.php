<?php
$pageTitle = 'Teacher Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Dashboard</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Teacher'); ?>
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
                <h3>Today Lessons</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Students</h3>
                <div class="number">0</div>
            </div>

            <div class="dashboard-card">
                <h3>Pending Attendance</h3>
                <div class="number">0</div>
            </div>
        </div>

        <div class="content-card">
            <h2>Teacher Overview</h2>
            <p>This dashboard will show assigned classes, schedule, attendance tasks, and profile details.</p>
        </div>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>