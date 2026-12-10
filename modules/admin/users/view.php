<?php
$pageTitle = 'View User';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_user_address_columns($pdo); // city / state address columns

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT users.*, " . access_home_role_sql('users.id') . " AS home_role FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}
$user['role'] = (string)$user['home_role']; // main role (user_roles), phase 5

// Admins may not inspect SUPER_ADMIN accounts
if (current_user_role() === ROLE_ADMIN && $user['role'] === ROLE_SUPER_ADMIN) {
    redirect('modules/admin/users/index.php');
}

// Branch admin: only the teachers and students of their own branch.
require_user_branch_access($pdo, $user);

$avatarFile = get_user_avatar($pdo, (int)$user['id']);

$teacherProfile = null;
$studentProfile = null;

if ($user['role'] === ROLE_TEACHER) {
    $tStmt = $pdo->prepare("
        SELECT t.*, GROUP_CONCAT(b.branch_name SEPARATOR ', ') AS branches
        FROM teachers t
        LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
        LEFT JOIN branches b ON tb.branch_id = b.id
        WHERE t.user_id = :uid
        GROUP BY t.id
        LIMIT 1
    ");
    $tStmt->execute(['uid' => $user['id']]);
    $teacherProfile = $tStmt->fetch();
}

if ($user['role'] === ROLE_STUDENT) {
    $sStmt = $pdo->prepare("
        SELECT s.*,
               GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
               GROUP_CONCAT(DISTINCT c.class_name SEPARATOR ', ')  AS classes
        FROM students s
        LEFT JOIN student_branches sb ON s.id = sb.student_id
        LEFT JOIN branches b ON sb.branch_id = b.id
        LEFT JOIN student_classes sc ON s.id = sc.student_id
        LEFT JOIN classes c ON sc.class_id = c.id
        WHERE s.user_id = :uid
        GROUP BY s.id
        LIMIT 1
    ");
    $sStmt->execute(['uid' => $user['id']]);
    $studentProfile = $sStmt->fetch();
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Users', 'href' => BASE_URL . '/modules/admin/users/index.php'],
                ['label' => $user['full_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>View User</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div class="profile-identity">
                    <?php echo render_avatar($avatarFile, $user['full_name'], 'avatar-lg'); ?>
                    <div>
                        <h2 style="margin-bottom:6px;"><?php echo e($user['full_name']); ?></h2>
                        <span class="pill <?php echo $user['status'] === 'ACTIVE' ? 'pill-success' : 'pill-danger'; ?>">
                            <?php echo e($user['status']); ?>
                        </span>
                        <span class="pill pill-neutral"><?php echo e($user['role']); ?></span>
                    </div>
                </div>

                <a href="edit.php?id=<?php echo e($user['id']); ?>" class="primary-btn">Edit User</a>
            </div>

            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Username</span>
                    <span class="detail-value"><?php echo e($user['username']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Email</span>
                    <span class="detail-value"><?php echo e($user['email']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Mobile Number</span>
                    <span class="detail-value"><?php echo e($user['mobile_number'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Gender</span>
                    <span class="detail-value"><?php echo e($user['gender'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Date of Birth</span>
                    <span class="detail-value"><?php echo e($user['date_of_birth'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">ID Number</span>
                    <span class="detail-value"><?php echo e($user['id_number'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Last Login</span>
                    <span class="detail-value"><?php echo e($user['last_login'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Account Created</span>
                    <span class="detail-value"><?php echo e($user['created_at'] ?: '—'); ?></span>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Address</h2>
            <div class="detail-grid">
                <?php if ($user['address1'] || $user['address2'] || $user['address3'] || $user['address4']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Street Address</span>
                    <span class="detail-value">
                        <?php
                        $lines = array_filter([$user['address1'], $user['address2'], $user['address3'], $user['address4']]);
                        echo e(implode(', ', $lines));
                        ?>
                    </span>
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">City</span>
                    <span class="detail-value"><?php echo e(($user['city'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">State</span>
                    <span class="detail-value"><?php echo e(($user['state'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Postcode</span>
                    <span class="detail-value"><?php echo e($user['postcode'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Country</span>
                    <span class="detail-value"><?php echo e($user['country'] ?: '—'); ?></span>
                </div>
            </div>
        </div>

        <?php if ($teacherProfile): ?>
        <div class="content-card">
            <h2>Teacher Profile</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Employee Code</span>
                    <span class="detail-value"><?php echo e($teacherProfile['employee_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($teacherProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Specialization</span>
                    <span class="detail-value"><?php echo e($teacherProfile['specialization'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Years of Experience</span>
                    <span class="detail-value"><?php echo e($teacherProfile['years_of_experience']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Hourly Rate</span>
                    <span class="detail-value">RM<?php echo number_format((float)$teacherProfile['hourly_rate'], 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Join Date</span>
                    <span class="detail-value"><?php echo e($teacherProfile['join_date'] ?: '—'); ?></span>
                </div>
                <?php if ($teacherProfile['qualifications']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Qualifications</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['qualifications'])); ?></span>
                </div>
                <?php endif; ?>
                <?php if ($teacherProfile['biography']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Biography</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['biography'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Student Profile</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Student Code</span>
                    <span class="detail-value"><?php echo e($studentProfile['student_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Learner Type</span>
                    <span class="detail-value"><?php echo e(learner_type_label($studentProfile['learner_type'] ?? null, '—')); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Enrollment Date</span>
                    <span class="detail-value"><?php echo e($studentProfile['enrollment_date'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($studentProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Classes</span>
                    <span class="detail-value"><?php echo e($studentProfile['classes'] ?: '—'); ?></span>
                </div>
                <?php if ($studentProfile['remarks']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Remarks</span>
                    <span class="detail-value"><?php echo nl2br(e($studentProfile['remarks'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

<?php if (audit_can_read()): ?><div class="page-content"><?php audit_history_panel($pdo, 'user', $id); ?></div><?php endif; ?>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
