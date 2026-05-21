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
                    <div class="number" style="font-size:22px;"><?php echo e($user['role']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Status</h3>
                    <div class="number" style="font-size:22px;"><?php echo e($user['status']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Username</h3>
                    <div class="number" style="font-size:22px;"><?php echo e($user['username']); ?></div>
                </div>

                <div class="dashboard-card">
                    <h3>Last Login</h3>
                    <div class="number" style="font-size:18px;">
                        <?php echo e($user['last_login'] ?? '-'); ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Account Details</h2>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <tbody>
                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;width:220px;">Full Name</th>
                            <td style="padding:12px;"><?php echo e($user['full_name']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">Email</th>
                            <td style="padding:12px;"><?php echo e($user['email']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">Mobile Number</th>
                            <td style="padding:12px;"><?php echo e($user['mobile_number']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">Gender</th>
                            <td style="padding:12px;"><?php echo e($user['gender']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">Date of Birth</th>
                            <td style="padding:12px;"><?php echo e($user['date_of_birth']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">ID Number</th>
                            <td style="padding:12px;"><?php echo e($user['id_number']); ?></td>
                        </tr>

                        <tr style="border-bottom:1px solid #eee;">
                            <th style="padding:12px;text-align:left;">Created At</th>
                            <td style="padding:12px;"><?php echo e($user['created_at']); ?></td>
                        </tr>

                        <tr>
                            <th style="padding:12px;text-align:left;">Updated At</th>
                            <td style="padding:12px;"><?php echo e($user['updated_at']); ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="content-card">
            <h2>Address</h2>

            <p>
                <?php echo e($user['address1']); ?><br>
                <?php echo e($user['address2']); ?><br>
                <?php echo e($user['address3']); ?><br>
                <?php echo e($user['address4']); ?><br>
                <?php echo e($user['postcode']); ?><br>
                <?php echo e($user['country']); ?>
            </p>
        </div>

        <?php if ($teacherProfile): ?>
            <div class="content-card">
                <h2>Teacher Profile</h2>

                <p><strong>Employee Code:</strong> <?php echo e($teacherProfile['employee_code']); ?></p>
                <p><strong>Branches:</strong> <?php echo e($teacherProfile['branches']); ?></p>
                <p><strong>Specialization:</strong> <?php echo e($teacherProfile['specialization']); ?></p>
                <p><strong>Years of Experience:</strong> <?php echo e($teacherProfile['years_of_experience']); ?></p>
                <p><strong>Hourly Rate:</strong> RM<?php echo number_format((float)$teacherProfile['hourly_rate'], 2); ?></p>
                <p><strong>Join Date:</strong> <?php echo e($teacherProfile['join_date']); ?></p>
                <p><strong>Status:</strong> <?php echo e($teacherProfile['status']); ?></p>

                <h3>Qualifications</h3>
                <p><?php echo nl2br(e($teacherProfile['qualifications'])); ?></p>

                <h3>Biography</h3>
                <p><?php echo nl2br(e($teacherProfile['biography'])); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
            <div class="content-card">
                <h2>Student Profile</h2>

                <p><strong>Student Code:</strong> <?php echo e($studentProfile['student_code']); ?></p>
                <p><strong>Branches:</strong> <?php echo e($studentProfile['branches']); ?></p>
                <p><strong>Classes:</strong> <?php echo e($studentProfile['classes']); ?></p>
                <p><strong>Enrollment Date:</strong> <?php echo e($studentProfile['enrollment_date']); ?></p>
                <p><strong>Status:</strong> <?php echo e($studentProfile['status']); ?></p>

                <h3>Remarks</h3>
                <p><?php echo nl2br(e($studentProfile['remarks'])); ?></p>
            </div>
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>