<?php
$currentRole = current_user_role();
$currentPage = basename($_SERVER['PHP_SELF']);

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
?>

<button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
    <span></span><span></span><span></span>
</button>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="sidebar" id="appSidebar">
    <button class="sidebar-close" id="sidebarClose" aria-label="Close menu">&times;</button>

    <div class="sidebar-logo">
        <h2>EDU Mandarin (KL) 吉隆坡卓越汉语</h2>
        <p><?php echo e($currentRole); ?></p>
    </div>

    <ul class="sidebar-menu">
        <?php if ($currentRole === ROLE_SUPER_ADMIN || $currentRole === ROLE_ADMIN): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/dashboard.php" class="<?php echo nav_active('/modules/admin/dashboard.php'); ?>">Dashboard</a></li>

            <?php if ($currentRole === ROLE_SUPER_ADMIN && sim_date_enabled()): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/time-travel.php" class="<?php echo nav_active('/modules/admin/time-travel.php'); ?>">⏱ Time Travel</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_users')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php" class="<?php echo nav_active('/modules/admin/users/'); ?>">Users</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_teachers')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/teachers/index.php" class="<?php echo nav_active('/modules/admin/teachers/'); ?>">Teachers</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_students')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="<?php echo nav_active('/modules/admin/students/'); ?>">Students</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_branches')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/branches/index.php" class="<?php echo nav_active('/modules/admin/branches/'); ?>">Branches</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php" class="<?php echo nav_active('/modules/admin/classes/'); ?>">Classes</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_online_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/online-classes/index.php" class="<?php echo nav_active('/modules/admin/online-classes/'); ?>">Online Classes</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_packages')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/packages/index.php" class="<?php echo nav_active('/modules/admin/packages/index.php') ?: nav_active('/modules/admin/packages/programmes.php') ?: nav_active('/modules/admin/packages/levels.php') ?: nav_active('/modules/admin/packages/create.php') ?: nav_active('/modules/admin/packages/edit.php'); ?>">Packages</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/packages/credits.php" class="<?php echo nav_active('/modules/admin/packages/credit'); ?>">Student Credits</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_attendance')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" class="<?php echo nav_active('/modules/admin/attendance/'); ?>">Attendance</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_billing')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php" class="<?php echo nav_active('/modules/admin/billing/'); ?>">Billing</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_reports')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/reports/index.php" class="<?php echo nav_active('/modules/admin/reports/'); ?>">Reports</a></li>
            <?php endif; ?>

            <?php if (can('view', 'module_audit')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/audit/index.php" class="<?php echo nav_active('/modules/admin/audit/'); ?>">Audit Logs</a></li>
            <?php endif; ?>

            <li><a href="<?php echo BASE_URL; ?>/modules/admin/security/index.php" class="<?php echo nav_active('/modules/admin/security/'); ?>">Security</a></li>

            <?php if ($currentRole === ROLE_SUPER_ADMIN): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/backup/index.php" class="<?php echo nav_active('/modules/admin/backup/'); ?>">Backup</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/features/index.php" class="<?php echo nav_active('/modules/admin/features/'); ?>">Feature Flags</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/email-test.php" class="<?php echo nav_active('/modules/admin/email-test.php'); ?>">Email Test</a></li>
            <?php endif; ?>

        <?php elseif ($currentRole === ROLE_TEACHER): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php" class="<?php echo nav_active('/modules/teacher/dashboard.php'); ?>">Dashboard</a></li>
            <?php if (can('view', 'module_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php" class="<?php echo nav_active('/modules/teacher/classes/'); ?>">My Classes</a></li>
            <?php endif; ?>
            <?php if (can('view', 'module_online_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/availability/index.php" class="<?php echo nav_active('/modules/teacher/availability/'); ?>">My Availability</a></li>
            <?php endif; ?>
            <?php if (can('view', 'module_attendance')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" class="<?php echo nav_active('/modules/admin/attendance/'); ?>">Attendance</a></li>
            <?php endif; ?>

        <?php elseif ($currentRole === ROLE_STUDENT): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/dashboard.php" class="<?php echo nav_active('/modules/student/dashboard.php'); ?>">Dashboard</a></li>
            <?php if (can('view', 'module_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/classes/index.php" class="<?php echo nav_active('/modules/student/classes/'); ?>">My Classes</a></li>
            <?php endif; ?>
            <?php if (can('view', 'module_online_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/online-classes/index.php" class="<?php echo nav_active('/modules/student/online-classes/'); ?>">Online Classes</a></li>
            <?php endif; ?>
            <?php if (can('view', 'module_billing')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/payments/index.php" class="<?php echo nav_active('/modules/student/payments/'); ?>">Payment History</a></li>
            <?php endif; ?>
        <?php endif; ?>

        <li><a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="<?php echo nav_active('/modules/account/profile.php'); ?>">My Profile</a></li>
        <li><a href="<?php echo BASE_URL; ?>/modules/account/change-password.php" class="<?php echo nav_active('/modules/account/change-password.php'); ?>">Change Password</a></li>
        <li><a href="<?php echo BASE_URL; ?>/logout.php">Logout</a></li>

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
