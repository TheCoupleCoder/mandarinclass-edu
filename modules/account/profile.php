<?php
$pageTitle = 'My Profile';

require_once __DIR__ . '/../../includes/header.php';
require_login();

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$userId = $_SESSION['user_id'] ?? 0;

$stmt = $pdo->prepare("
    SELECT 
        id,
        username,
        full_name,
        email,
        role,
        country,
        address1,
        address2,
        address3,
        address4,
        postcode,
        id_number,
        gender,
        mobile_number,
        date_of_birth,
        status,
        last_login,
        created_at,
        updated_at
    FROM users
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([
    'id' => $userId
]);

$user = $stmt->fetch();

if (!$user) {
    die('User profile not found.');
}

$teacherProfile = null;
$studentProfile = null;

if ($user['role'] === ROLE_TEACHER) {
    $teacherStmt = $pdo->prepare("
        SELECT 
            t.*,
            GROUP_CONCAT(b.branch_name SEPARATOR ', ') AS branches
        FROM teachers t
        LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
        LEFT JOIN branches b ON tb.branch_id = b.id
        WHERE t.user_id = :user_id
        GROUP BY t.id
        LIMIT 1
    ");

    $teacherStmt->execute([
        'user_id' => $userId
    ]);

    $teacherProfile = $teacherStmt->fetch();
}

if ($user['role'] === ROLE_STUDENT) {
    $studentStmt = $pdo->prepare("
        SELECT 
            s.*,
            GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
            GROUP_CONCAT(DISTINCT c.class_name SEPARATOR ', ') AS classes
        FROM students s
        LEFT JOIN student_branches sb ON s.id = sb.student_id
        LEFT JOIN branches b ON sb.branch_id = b.id
        LEFT JOIN student_classes sc ON s.id = sc.student_id
        LEFT JOIN classes c ON sc.class_id = c.id
        WHERE s.user_id = :user_id
        GROUP BY s.id
        LIMIT 1
    ");

    $studentStmt->execute([
        'user_id' => $userId
    ]);

    $studentProfile = $studentStmt->fetch();
}

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Profile</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($user['full_name']); ?></h2>
                    <p class="muted-text">
                        <?php echo e($user['role']); ?> account profile
                    </p>
                </div>

                <a href="<?php echo BASE_URL; ?>/modules/account/change-password.php" class="primary-btn">
                    Change Password
                </a>
            </div>

            <div class="dashboard-grid">
                <div class="dashboard-card">
                    <h3>Role</h3>
                    <div class="number number-md"><?php echo e($user['role']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Status</h3>
                    <div class="number number-md"><?php echo e($user['status']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Username</h3>
                    <div class="number number-md"><?php echo e($user['username']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Last Login</h3>
                    <div class="number number-sm">
                        <?php echo e($user['last_login'] ?? '-'); ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Account Details</h2>

            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Full Name</span>
                    <span class="detail-value"><?php echo e($user['full_name']); ?></span>
                </div>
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
                    <span class="detail-label">Account Created</span>
                    <span class="detail-value"><?php echo e($user['created_at'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Last Updated</span>
                    <span class="detail-value"><?php echo e($user['updated_at'] ?: '—'); ?></span>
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

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>