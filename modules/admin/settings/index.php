<?php
/**
 * Settings (portal redesign) — the things set up once and changed rarely, which
 * used to be spread across the People / Classes / Finance / System menus. Every
 * card opens the existing page; each one is shown only to roles allowed to use
 * it (same can() / role checks as before).
 */
$pageTitle = 'Settings';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/enrolment.php';
$settingsPdo = (new Database())->connect();

$isSuper = current_user_role() === ROLE_SUPER_ADMIN;
$isBranchAdmin = current_user_role() === ROLE_BRANCH_ADMIN;
// Permission redesign: once every area is on the new rules (the phase 5 lock)
// these cards follow the role's ticks instead of the hard-coded role checks.
$locked5 = access_phase5_active();
$mailOk = function_exists('mail_is_configured') && mail_is_configured();
$mailOn = function_exists('email_notifications_enabled') && email_notifications_enabled();
$adminBase = BASE_URL . '/modules/admin/';

$settingGroups = [
    'Centre setup' => [
        can('view', 'module_packages') ? ['Prices & packages', 'Programme → level → monthly packages. One price list for every branch.', $adminBase . 'packages/index.php', null] : null,
        can('view', 'module_packages') ? ['Programmes & levels', 'Course families and the order of their levels.', $adminBase . 'packages/levels.php', null] : null,
        can('view', 'module_packages') ? ['One-time fees', 'Registration, materials, refundable deposit, HSK / HSKK exam fees.', $adminBase . 'packages/fees.php', null] : null,
        can('view', 'module_packages') ? ['Student credit balances', 'Every student\'s credits per level, and who owes classes.', $adminBase . 'packages/credits.php', null] : null,
        can('view', 'module_branches') ? ['Branches', 'Add, edit or close a branch. Branch location and whether teachers\' check-in location is checked.', $adminBase . 'branches/index.php', null] : null,
        access_gate('setup:edit', !$isBranchAdmin) ? ['Teaching rules', 'How many teachers can co-teach one class date (now: ' . max_teachers_per_class($settingsPdo) . ').', $adminBase . 'settings/teaching.php', null] : null,
        access_gate('prices:edit', !$isBranchAdmin) ? ['Online registration', 'Registration fee for the public sign-up form on the website (now: RM ' . number_format(enrolment_registration_fee($settingsPdo), 2) . ').', $adminBase . 'settings/registration.php', null] : null,
    ],
    'People & access' => [
        can('view', 'module_users') ? ['All user accounts', 'Every login — admins, branch admins, teachers and students. Add, edit, reset password, deactivate.', $adminBase . 'users/index.php', null] : null,
        access_roles_editor_allowed() ? ['Roles & permissions', 'What each role can open and do, and who has which role.', $adminBase . 'roles/index.php',
            $locked5 ? null : (access_rollout_state() === 'off' ? ['Not switched on', 'rd-tag-warn'] : ['Partly switched on', 'rd-tag-warn'])] : null,
        ($isSuper && !$locked5) ? ['Old permission table', 'The old view / create / edit / delete grid. Still used for areas not yet switched over.', $adminBase . 'features/index.php#permissions', null] : null,
    ],
    'System' => [
        access_gate('@system.switches', $isSuper) ? ['Feature switches', 'Turn whole features on or off (online classes, enrol online, portals, emails…).', $adminBase . 'features/index.php', null] : null,
        access_gate('@system.email', $isSuper) ? ['Email', 'Check email is set up, send a test, see recent emails.', $adminBase . 'email-test.php', $mailOk ? ($mailOn ? ['Connected', 'rd-tag-ok'] : ['Connected · notifications off', 'rd-tag-warn']) : ['Not set up', 'rd-tag-bad']] : null,
        access_gate('@system.backup', $isSuper) ? ['Backup', 'Download a copy of the whole database.', $adminBase . 'backup/index.php', null] : null,
        access_gate('@system.backup', $isSuper) && app_is_staging() && empty($_SESSION['impersonator_id'])
            ? ['Load production copy', 'Replace this staging site\'s data with a backup from the live portal.', $adminBase . 'staging/index.php', null] : null,
        access_gate('@system.security', !$isBranchAdmin) ? ['Website security', 'File-integrity check for the website.', $adminBase . 'security/index.php', null] : null,
        audit_can_read() ? ['Activity log', 'Who did what, to which record, and what changed (owner only).', $adminBase . 'audit/index.php', null] : null,
        (access_gate('@system.time_travel', $isSuper) && sim_date_enabled()) ? ['Time travel', 'Pretend today is another date, for testing. Test site only.', $adminBase . 'time-travel.php', ['Test only', 'rd-tag-warn']] : null,
    ],
];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Settings</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">Things you set up once and change rarely.</div>
        <?php foreach ($settingGroups as $label => $items):
            // Only what their role can open (roles & permissions).
            $items = array_values(array_filter($items, fn($it) => $it && can_open($it[2])));
            if (!$items) {
                continue;
            } ?>
            <section class="rd-stack" style="gap:10px;">
                <div class="rd-group-label" style="padding:0;"><?php echo e($label); ?></div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(280px,100%),1fr));gap:14px;">
                    <?php foreach ($items as $it): ?>
                        <a class="rd-card" href="<?php echo e($it[2]); ?>" style="text-decoration:none;color:var(--text-body);padding:18px 20px;display:flex;flex-direction:column;gap:6px;">
                            <span class="rd-row rd-between" style="flex-wrap:nowrap;"><strong style="color:var(--text-main);font-size:16px;"><?php echo e($it[0]); ?></strong>
                                <?php if ($it[3]): ?><span class="rd-tag <?php echo e($it[3][1]); ?>"><?php echo e($it[3][0]); ?></span><?php endif; ?></span>
                            <span class="rd-muted rd-small"><?php echo e($it[1]); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
