<?php
$currentRole = current_user_role();
$currentPage = basename($_SERVER['PHP_SELF']);
?>

<aside class="sidebar">
    <div class="sidebar-logo">
        <h2>Mandarin EDU</h2>
        <p><?php echo e($currentRole); ?></p>
    </div>

    <ul class="sidebar-menu">
        <?php if ($currentRole === ROLE_SUPER_ADMIN || $currentRole === ROLE_ADMIN): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php">Users</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/teachers/index.php">Teachers</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php">Students</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/branches/index.php">Branches</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">Classes</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">Attendance</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php">Billing</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/reports/index.php">Reports</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/audit/index.php">Audit Logs</a></li>
        <?php elseif ($currentRole === ROLE_TEACHER): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/teacher/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>
            <li><a href="#">My Profile</a></li>
            <li><a href="#">My Classes</a></li>
            <li><a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php">Attendance</a></li>
        <?php elseif ($currentRole === ROLE_STUDENT): ?>
            <li><a href="<?php echo BASE_URL; ?>/modules/student/dashboard.php" class="<?php echo $currentPage === 'dashboard.php' ? 'active' : ''; ?>">Dashboard</a></li>
            <li><a href="#">My Profile</a></li>
            <li><a href="#">My Classes</a></li>
            <li><a href="#">Payment History</a></li>
        <?php endif; ?>
        <li><a href="<?php echo BASE_URL; ?>/modules/account/profile.php">My Profile</a></li>
        <li><a href="<?php echo BASE_URL; ?>/modules/account/change-password.php">Change Password</a></li>
        <li><a href="<?php echo BASE_URL; ?>/logout.php">Logout</a></li>
    </ul>
</aside>