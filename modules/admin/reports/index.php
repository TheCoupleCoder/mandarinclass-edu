<?php
$pageTitle = 'Reports';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Reports</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Report Center</h2>
            <p class="muted-text">Four reports, one per subject area. Each exports to Excel and PDF.</p>

            <div class="dashboard-grid mt-20">
                <a href="transaction-report.php" class="dashboard-card">
                    <h3>Billing &amp; Transactions</h3>
                    <div class="number number-md">Money</div>
                    <p class="muted-text">Invoiced, collected, outstanding and overdue — plus every payment received, split by fee category.</p>
                </a>

                <a href="deposit-report.php" class="dashboard-card">
                    <h3>Deposit Report</h3>
                    <div class="number number-md">Deposits</div>
                    <p class="muted-text">Deposits still held, how long they've been held, and what's been returned.</p>
                </a>

                <a href="attendance-report.php" class="dashboard-card">
                    <h3>Attendance &amp; Teachers</h3>
                    <div class="number number-md">Attendance</div>
                    <p class="muted-text">Attendance by date, class and status, with a per-teacher summary that flags idle teachers.</p>
                </a>

                <a href="student-report.php" class="dashboard-card">
                    <h3>Students &amp; Intake</h3>
                    <div class="number number-md">Students</div>
                    <p class="muted-text">Roster by branch, class, level and status — set an enrolment date range for new-student intake.</p>
                </a>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>