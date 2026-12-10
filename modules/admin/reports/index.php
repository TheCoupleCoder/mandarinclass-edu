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
    ['transaction-report.php', 'Money', 'Payments, billing & deposits', 'One report in two tabs. Payments & billing: invoiced, collected, outstanding and overdue, the trend graph, every payment by fee type. Deposits: held, ageing bands and returned. Excel and PDF.'],
    ['attendance-report.php', 'Student Attendance', 'Marks, attending & not attending', 'Every attendance mark, filtered by attending, student, group (kids / adults), branch, teacher and status, plus the students who haven’t come for 30+ days and unmarked attendance. Excel and PDF.'],
    ['teacher-hours.php', 'Teacher Attendance', 'Check-in, hours & classes taught', 'One report in two tabs. Check-in & hours: each teacher’s own check-in and check-out, late starts and missing check-outs. Classes taught: sessions per teacher, month by month, and idle teachers.'],
    ['student-report.php', 'New Enrolment', 'New students by month', 'Who enrolled this month (or any dates you pick), by branch, class, level and kids / adults, the 12-month intake graph, and the full roster with All students. Excel and PDF.'],
];
?>
<main class="main-content">
    <div class="topbar">
        <h1>Reports</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">Pick a report. Every report has its own filters and downloads.</div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(320px,100%),1fr));gap:16px;">
            <?php foreach ($reports as $r): ?>
                <?php if (!can_open('modules/admin/reports/' . $r[0])) continue; // not in their role ?>
                <a class="rd-card rd-stack" href="<?php echo e($r[0]); ?>" style="gap:10px;text-decoration:none;color:var(--text-body);">
                    <h2 class="rd-h2"><?php echo e($r[1]); ?> <?php if ($r[2] === 'New'): ?><span class="rd-tag rd-tag-info" style="font-family:'Inter',Arial,sans-serif;vertical-align:middle;">New</span><?php else: ?><span class="rd-muted" style="font-family:'Inter',Arial,sans-serif;font-size:13px;font-weight:500;"><?php echo e($r[2]); ?></span><?php endif; ?></h2>
                    <div class="rd-small" style="color:var(--rd-neutral-fg);line-height:1.55;"><?php echo e($r[3]); ?></div>
                    <span style="font-weight:700;color:var(--primary);font-size:14px;">Open report →</span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
