<?php
/**
 * "More" (simplified branch admin menu) — everything a branch admin uses less
 * often than the five daily menu items, one big card each. Every card opens
 * the existing page and is shown only when the role may use it.
 */
$pageTitle = 'More';
require_once __DIR__ . '/../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}

require_once __DIR__ . '/../../config/database.php';
$morePdo = (new Database())->connect();

$regWaiting = 0;
if (can('view', 'module_students')) {
    try {
        $p = [];
        $q = $morePdo->prepare("SELECT COUNT(*) FROM enrolment_submissions WHERE status IN ('PAID', 'AMEND')" . branch_scope_sql('branch_id', $p));
        $q->execute($p);
        $regWaiting = (int)$q->fetchColumn();
    } catch (Throwable $e) {
        $regWaiting = 0;
    }
}

$a = BASE_URL . '/modules/admin/';
$branchName = current_branch_name() ?? 'your branch';

// [title, description, href, tag|null]
$moreGroups = [
    'Students & classes' => [
        can('view', 'module_students') ? ['Online registrations', 'Sign-ups from the website waiting for you to check and accept.', $a . 'enrolments/index.php', $regWaiting ? [$regWaiting . ' waiting', 'rd-tag-warn'] : null] : null,
        can('view', 'module_classes') ? ['Class timetable', 'The weekly class slots at ' . $branchName . ' — days, times and levels.', $a . 'classes/index.php', null] : null,
        can('view', 'module_packages') ? ['Student credit balances', 'Every student\'s credits per level, and who owes classes.', $a . 'packages/credits.php', null] : null,
    ],
    'Money & reports' => [
        can('view', 'module_reports') ? ['Reports', 'Money, attendance, teacher hours and new enrolments.', $a . 'reports/index.php', null] : null,
        can('view', 'module_billing') ? ['Blank official receipt', 'Print a receipt and fill in the details by hand.', $a . 'billing/official-receipt.php', null] : null,
        can('view', 'module_packages') ? ['Prices & packages', 'View only — prices are set by head office.', $a . 'packages/index.php', null] : null,
        can('view', 'module_packages') ? ['One-time fees', 'Registration, materials, deposit and exam fees.', $a . 'packages/fees.php', null] : null,
    ],
    'Branch & account' => [
        can('view', 'module_branches') ? ['Branch details', $branchName . ' — address and teacher check-in location.', $a . 'branches/index.php', null] : null,
        audit_can_read() ? ['Activity log', 'Who did what and when (owner only).', $a . 'audit/index.php', null] : null,
        ['Feedback', 'Tell head office what is not working or what you need.', BASE_URL . '/modules/account/feedback.php', null],
        ['My profile & password', 'Your name, photo and password.', BASE_URL . '/modules/account/profile.php', null],
    ],
];

require_once __DIR__ . '/../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>More</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack" style="max-width:900px;">
        <?php foreach ($moreGroups as $label => $items):
            // Only what their role can open (roles & permissions).
            $items = array_values(array_filter($items, fn($it) => $it && can_open($it[2])));
            if (!$items) {
                continue;
            } ?>
            <section class="rd-stack" style="gap:10px;">
                <div class="rd-group-label" style="padding:0;"><?php echo e($label); ?></div>
                <div class="ba-more-grid">
                    <?php foreach ($items as $it): ?>
                        <a class="rd-card ba-more-card" href="<?php echo e($it[2]); ?>">
                            <span class="rd-row rd-between" style="flex-wrap:nowrap;"><strong><?php echo e($it[0]); ?></strong>
                                <?php if ($it[3]): ?><span class="rd-tag <?php echo e($it[3][1]); ?>"><?php echo e($it[3][0]); ?></span><?php endif; ?></span>
                            <span class="rd-muted rd-small"><?php echo e($it[1]); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
