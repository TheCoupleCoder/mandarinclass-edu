<?php
$pageTitle = 'Reports';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_reports');

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Reports</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Report Center</h2>
            <p class="muted-text">View attendance, billing, and student reports.</p>

            <div class="dashboard-grid" style="margin-top:24px;">
                <a href="billing-report.php" class="dashboard-card" style="text-decoration:none;">
                    <h3>Billing Report</h3>
                    <div class="number" style="font-size:22px;">Payments</div>
                    <p class="muted-text">View unpaid, partial, paid, and waived records.</p>
                </a>

                <a href="attendance-report.php" class="dashboard-card" style="text-decoration:none;">
                    <h3>Attendance Report</h3>
                    <div class="number" style="font-size:22px;">Attendance</div>
                    <p class="muted-text">Track student attendance by date, class, and status.</p>
                </a>

                <a href="student-report.php" class="dashboard-card" style="text-decoration:none;">
                    <h3>Student Report</h3>
                    <div class="number" style="font-size:22px;">Students</div>
                    <p class="muted-text">View students by branch, class, and status.</p>
                </a>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>