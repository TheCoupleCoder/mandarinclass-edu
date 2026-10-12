<?php
$pageTitle = 'Reports';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../includes/sidebar.php';

$reports = [
    ['transaction-report.php', 'Money', 'Billing & transactions', 'Invoiced, collected, outstanding and overdue, the trend graph by week / month / year, and every payment split by fee type. Excel, PDF and CSV.'],
    ['deposit-report.php', 'Deposits', 'Deposit report', 'Deposits held, how long they\'ve been held (ageing bands), and what\'s been returned. Excel and PDF.'],
    ['attendance-report.php', 'Attendance', 'Attendance & teachers', 'Attendance by date, class and status, per-teacher summary or month by month, idle teachers, and unmarked / missing attendance. Excel and PDF.'],
    ['student-report.php', 'Students', 'Students & intake', 'Roster by branch, class, level, kids / adults and status, the 12-month intake graph, and new students by enrolment date. Excel and PDF.'],
    ['teacher-hours.php', 'Teacher hours', 'New', 'Classes and hours per teacher from their own check-in and check-out, late starts and missing check-outs. CSV and print.'],
];
?>
<main class="main-content">
    <div class="topbar">
        <h1>Reports</h1>
        <div class="user-info"><?php echo e($_SESSION['full_name'] ?? ''); ?></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">Pick a report. Every report has its own filters and downloads.</div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(320px,100%),1fr));gap:16px;">
            <?php foreach ($reports as $r): ?>
                <a class="rd-card rd-stack" href="<?php echo e($r[0]); ?>" style="gap:10px;text-decoration:none;color:var(--text-body);">
                    <h2 class="rd-h2"><?php echo e($r[1]); ?> <?php if ($r[2] === 'New'): ?><span class="rd-tag rd-tag-info" style="font-family:'Inter',Arial,sans-serif;vertical-align:middle;">New</span><?php else: ?><span class="rd-muted" style="font-family:'Inter',Arial,sans-serif;font-size:13px;font-weight:500;"><?php echo e($r[2]); ?></span><?php endif; ?></h2>
                    <div class="rd-small" style="color:var(--rd-neutral-fg);line-height:1.55;"><?php echo e($r[3]); ?></div>
                    <span style="font-weight:700;color:var(--primary);font-size:14px;">Open report →</span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
