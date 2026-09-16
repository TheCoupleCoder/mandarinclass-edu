<?php
$currentRole = current_user_role();
$currentPage = basename($_SERVER['PHP_SELF']);
$isSuper     = $currentRole === ROLE_SUPER_ADMIN;
$isBranchAdmin = $currentRole === ROLE_BRANCH_ADMIN;

/**
 * Returns 'active' when the current request path contains $needle.
 * Path-substring match so it ignores any base-path prefix (e.g. /portal)
 * and highlights the menu item for every page within a module folder.
 */
if (!function_exists('nav_active')) {
    function nav_active(string $needle): string
    {
        return strpos($_SERVER['PHP_SELF'] ?? '', $needle) !== false ? 'active' : '';
    }
}

/** Build one menu <li>. $match defaults to $href (substring matched for highlight). */
if (!function_exists('nav_li')) {
    function nav_li(string $label, string $href, ?string $match = null): string
    {
        $cls = nav_active($match ?? $href);
        return '<li><a href="' . BASE_URL . $href . '" class="' . $cls . '">' . $label . '</a></li>';
    }
}

// ── Build the menu as labelled groups. Groups with no visible items (e.g. when a
//    feature flag hides every link inside) are skipped at render time. ───────────
$groups = []; // each: ['label' => string, 'items' => string[] of <li>]

if (is_admin_role($currentRole)) {

    $groups[] = ['label' => '', 'items' => [
        nav_li('Dashboard', '/modules/admin/dashboard.php'),
    ]];

    $people = [];
    if (can('view', 'module_users'))    $people[] = nav_li('Users', '/modules/admin/users/index.php', '/modules/admin/users/');
    if (can('view', 'module_teachers')) $people[] = nav_li('Teachers', '/modules/admin/teachers/index.php', '/modules/admin/teachers/');
    if (can('view', 'module_students')) $people[] = nav_li('Students', '/modules/admin/students/index.php', '/modules/admin/students/');
    // Public registrations share module_students: approving one creates a
    // student, so the same permission governs both. No queue badge here on
    // purpose — it would cost a COUNT(*) on every admin page render, and the
    // Registrations page already shows the counts on its tabs.
    if (can('view', 'module_students')) $people[] = nav_li('Registrations', '/modules/admin/enrolments/index.php', '/modules/admin/enrolments/');
    $groups[] = ['label' => 'People', 'items' => $people];

    $teaching = [];
    if (can('view', 'module_branches'))       $teaching[] = nav_li('Branches', '/modules/admin/branches/index.php', '/modules/admin/branches/');
    if (can('view', 'module_classes'))        $teaching[] = nav_li('Classes', '/modules/admin/classes/index.php', '/modules/admin/classes/');
    if (can('view', 'module_online_classes')) $teaching[] = nav_li('Online Classes', '/modules/admin/online-classes/index.php', '/modules/admin/online-classes/');
    if (can('view', 'module_attendance'))     $teaching[] = nav_li('Attendance', '/modules/admin/attendance/index.php', '/modules/admin/attendance/');
    $groups[] = ['label' => 'Classes & Scheduling', 'items' => $teaching];

    $finance = [];
    if (can('view', 'module_packages')) {
        $pkgMatch = nav_active('/modules/admin/packages/index.php')
            ?: nav_active('/modules/admin/packages/programmes.php')
            ?: nav_active('/modules/admin/packages/levels.php')
            ?: nav_active('/modules/admin/packages/create.php')
            ?: nav_active('/modules/admin/packages/edit.php');
        $finance[] = '<li><a href="' . BASE_URL . '/modules/admin/packages/index.php" class="' . $pkgMatch . '">Packages</a></li>';
        $finance[] = nav_li('Student Credits', '/modules/admin/packages/credits.php', '/modules/admin/packages/credit');
    }
    if (can('view', 'module_billing')) $finance[] = nav_li('Billing', '/modules/admin/billing/index.php', '/modules/admin/billing/');
    $groups[] = ['label' => 'Finance', 'items' => $finance];

    $insights = [];
    if (can('view', 'module_reports')) $insights[] = nav_li('Reports', '/modules/admin/reports/index.php', '/modules/admin/reports/');
    if (can('view', 'module_audit'))   $insights[] = nav_li('Audit Logs', '/modules/admin/audit/index.php', '/modules/admin/audit/');
    $groups[] = ['label' => 'Reports & Logs', 'items' => $insights];

    $system = [];
    // Head-office tools — a branch admin has no business in the security
    // dashboard, the backup tool, release control or time travel.
    if (!$isBranchAdmin) {
        $system[] = nav_li('Security', '/modules/admin/security/index.php', '/modules/admin/security/');
    }
    if ($isSuper && sim_date_enabled()) $system[] = nav_li('⏱ Time Travel', '/modules/admin/time-travel.php');
    if ($isSuper) {
        $system[] = nav_li('Backup', '/modules/admin/backup/index.php', '/modules/admin/backup/');
        $system[] = nav_li('Feature Flags', '/modules/admin/features/index.php', '/modules/admin/features/');
        $system[] = nav_li('Email Test', '/modules/admin/email-test.php');
    }
    $groups[] = ['label' => 'System', 'items' => $system];

} elseif ($currentRole === ROLE_TEACHER) {

    $groups[] = ['label' => '', 'items' => [
        nav_li('Dashboard', '/modules/teacher/dashboard.php'),
    ]];

    $teach = [];
    if (can('view', 'module_classes'))        $teach[] = nav_li('My Classes', '/modules/teacher/classes/index.php', '/modules/teacher/classes/');
    if (can('view', 'module_online_classes')) $teach[] = nav_li('My Availability', '/modules/teacher/availability/index.php', '/modules/teacher/availability/');
    if (can('view', 'module_attendance'))     $teach[] = nav_li('Attendance', '/modules/admin/attendance/index.php', '/modules/admin/attendance/');
    $groups[] = ['label' => 'Teaching', 'items' => $teach];

    $people = [];
    if (can('view', 'module_students')) $people[] = nav_li('Students', '/modules/admin/students/index.php', '/modules/admin/students/');
    $groups[] = ['label' => 'People', 'items' => $people];

} elseif ($currentRole === ROLE_STUDENT) {

    $groups[] = ['label' => '', 'items' => [
        nav_li('Dashboard', '/modules/student/dashboard.php'),
    ]];

    $learn = [];
    if (can('view', 'module_classes'))        $learn[] = nav_li('My Classes', '/modules/student/classes/index.php', '/modules/student/classes/');
    if (can('view', 'module_online_classes')) $learn[] = nav_li('Online Classes', '/modules/student/online-classes/index.php', '/modules/student/online-classes/');
    if (can('view', 'module_billing'))        $learn[] = nav_li('Payment History', '/modules/student/payments/index.php', '/modules/student/payments/');
    $groups[] = ['label' => 'My Learning', 'items' => $learn];
}

// Account group — shown to everyone, always last.
$groups[] = ['label' => 'Account', 'items' => [
    nav_li('My Profile', '/modules/account/profile.php'),
    nav_li('Change Password', '/modules/account/change-password.php'),
    '<li><a href="' . BASE_URL . '/logout.php">Logout</a></li>',
]];
?>

<button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
    <span></span><span></span><span></span>
</button>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="sidebar" id="appSidebar">
    <button class="sidebar-close" id="sidebarClose" aria-label="Close menu">&times;</button>

    <div class="sidebar-logo">
        <h2>EDU Mandarin (KL) 吉隆坡卓越汉语</h2>
        <p>
            <?php echo e(role_label((string)$currentRole)); ?>
            <?php if ($isBranchAdmin): ?>
                <?php $scopeName = current_branch_name(); ?>
                <br><span class="sidebar-branch-scope"><?php echo e($scopeName ?? 'No branch assigned'); ?></span>
            <?php endif; ?>
        </p>
    </div>

    <ul class="sidebar-menu">
        <?php foreach ($groups as $group): ?>
            <?php $items = array_filter($group['items']); ?>
            <?php if (empty($items)) continue; ?>
            <?php if ($group['label'] === ''): ?>
                <?php echo implode("\n            ", $items); ?>
            <?php else: ?>
                <?php $sectionOpen = strpos(implode('', $items), 'class="active"') !== false; ?>
                <li class="sidebar-section-wrap">
                    <details class="sidebar-section" data-section="<?php echo e($group['label']); ?>"<?php echo $sectionOpen ? ' open' : ''; ?>>
                        <summary class="sidebar-group"><?php echo e($group['label']); ?></summary>
                        <ul class="sidebar-sublist">
                            <?php echo implode("\n                            ", $items); ?>
                        </ul>
                    </details>
                </li>
            <?php endif; ?>
        <?php endforeach; ?>

        <li class="sidebar-a11y">
            <div class="a11y-title">Text size</div>
            <div class="a11y-row">
                <button type="button" class="a11y-s1" onclick="uiSetTextSize('normal')" aria-label="Normal text size">A</button>
                <button type="button" class="a11y-s2" onclick="uiSetTextSize('large')" aria-label="Large text size">A+</button>
                <button type="button" class="a11y-s3" onclick="uiSetTextSize('xlarge')" aria-label="Extra large text size">A++</button>
            </div>
            <button type="button" onclick="uiToggleContrast()">High contrast</button>
        </li>
    </ul>
</aside>

<script>
(function () {
    var body     = document.body;
    var toggle   = document.getElementById('sidebarToggle');
    var closeBtn = document.getElementById('sidebarClose');
    var backdrop = document.getElementById('sidebarBackdrop');

    function openMenu()  { body.classList.add('sidebar-open'); }
    function closeMenu() { body.classList.remove('sidebar-open'); }

    if (toggle)   toggle.addEventListener('click', openMenu);
    if (closeBtn) closeBtn.addEventListener('click', closeMenu);
    if (backdrop) backdrop.addEventListener('click', closeMenu);

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeMenu();
    });

    // Reset state if resized back to desktop
    window.addEventListener('resize', function () {
        if (window.innerWidth > 900) closeMenu();
    });
})();

// Accessibility: text size & high contrast (persisted in a cookie for 1 year)
function uiSetCookie(name, value) {
    document.cookie = name + '=' + value + ';path=/;max-age=31536000;samesite=Lax';
}
function uiSetTextSize(size) {
    document.body.classList.remove('ui-large', 'ui-xlarge');
    if (size === 'large')  document.body.classList.add('ui-large');
    if (size === 'xlarge') document.body.classList.add('ui-xlarge');
    uiSetCookie('ui_textsize', size);
}
function uiToggleContrast() {
    var on = document.body.classList.toggle('ui-contrast');
    uiSetCookie('ui_contrast', on ? '1' : '0');
}
</script>
