<?php
$currentRole = current_user_role();
$currentPage = basename($_SERVER['PHP_SELF']);
?>

<button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
    <span></span><span></span><span></span>
</button>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="sidebar" id="appSidebar">
    <button class="sidebar-close" id="sidebarClose" aria-label="Close menu">&times;</button>

    <div class="sidebar-logo">
        <h2>Mandarin EDU</h2>
        <p><?php echo e($currentRole); ?></p>
    </div>

    <ul class="sidebar-menu">
        <?php if ($currentRole === ROLE_SUPER_ADMIN || $currentRole === ROLE_ADMIN): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_users')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php">Users</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_teachers')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/teachers/index.php">Teachers</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_students')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php">Students</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_branches')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/branches/index.php">Branches</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_classes')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">Classes</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_attendance')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">Attendance</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_billing')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php">Billing</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_reports')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/reports/index.php">Reports</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_audit')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/audit/index.php">Audit Logs</a></li>
            <?php endif; ?>

            <?php if ($currentRole === ROLE_SUPER_ADMIN): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/backup/index.php">Backup</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/features/index.php" class="<?php echo $currentPage === 'index.php' && strpos($_SERVER['PHP_SELF'], 'features') !== false ? 'active' : ''; ?>">Feature Flags</a></li>
            <?php endif; ?>

        <?php elseif ($currentRole === ROLE_TEACHER): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php">My Classes</a></li>
            <?php if ($currentRole === ROLE_SUPER_ADMIN || is_feature_enabled('module_attendance')): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">Attendance</a></li>
            <?php endif; ?>

        <?php elseif ($currentRole === ROLE_STUDENT): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>
            <li><a href="#">My Classes</a></li>
            <li><a href="#">Payment History</a></li>
        <?php endif; ?>

        <li><a href="<?php echo BASE_URL; ?>/modules/account/profile.php">My Profile</a></li>
        <li><a href="<?php echo BASE_URL; ?>/modules/account/change-password.php">Change Password</a></li>
        <li><a href="<?php echo BASE_URL; ?>/logout.php">Logout</a></li>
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
</script>
