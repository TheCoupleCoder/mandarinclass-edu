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

$teacherProfile  = null;
$studentProfile  = null;
$teacherSessions = [];
$sessionsByDay   = [];

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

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

    $teacherStmt->execute(['user_id' => $userId]);
    $teacherProfile = $teacherStmt->fetch();

    if ($teacherProfile) {
        $sessionsStmt = $pdo->prepare("
            SELECT
                cs.id          AS session_id,
                cs.day_of_week,
                cs.start_time,
                cs.end_time,
                c.id           AS class_id,
                c.class_name,
                c.class_code,
                b.branch_name,
                COUNT(sc.student_id) AS student_count
            FROM class_sessions cs
            INNER JOIN classes c  ON cs.class_id  = c.id
            INNER JOIN branches b ON c.branch_id   = b.id
            LEFT  JOIN student_classes sc ON c.id  = sc.class_id
            WHERE c.teacher_id  = :teacher_id
              AND c.status       = 'ACTIVE'
              AND cs.status      = 'ACTIVE'
            GROUP BY cs.id, cs.day_of_week, cs.start_time, cs.end_time,
                     c.id, c.class_name, c.class_code, b.branch_name
            ORDER BY FIELD(cs.day_of_week,
                'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                cs.start_time ASC
        ");
        $sessionsStmt->execute(['teacher_id' => $teacherProfile['id']]);
        $teacherSessions = $sessionsStmt->fetchAll();

        foreach ($days as $day) {
            $sessionsByDay[$day] = [];
        }
        foreach ($teacherSessions as $s) {
            $sessionsByDay[$s['day_of_week']][] = $s;
        }
    }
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

$avatarFile   = get_user_avatar($pdo, (int)$userId);
$flashSuccess = isset($_GET['uploaded']) ? 'Profile picture updated successfully.' : '';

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

        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div class="profile-identity">
                    <?php echo render_avatar($avatarFile, $user['full_name'], 'avatar-lg'); ?>
                    <div>
                        <h2 style="margin-bottom:4px;"><?php echo e($user['full_name']); ?></h2>
                        <p class="muted-text" style="margin:0 0 10px;">
                            <?php echo e($user['role']); ?> account profile
                        </p>
                        <a href="<?php echo BASE_URL; ?>/modules/account/upload-avatar.php" class="btn-link">
                            <?php echo $avatarFile ? 'Change Photo' : 'Upload Photo'; ?>
                        </a>
                    </div>
                </div>

                <div style="display:flex;gap:10px;">
                    <?php if (current_user_role() === ROLE_TEACHER): ?>
                    <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php" class="btn-dark">
                        Edit Profile
                    </a>
                    <?php endif; ?>
                    <a href="<?php echo BASE_URL; ?>/modules/account/change-password.php" class="primary-btn">
                        Change Password
                    </a>
                </div>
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

        <?php if ($teacherProfile && !empty($teacherSessions)): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>My Weekly Schedule</h2>
                    <p class="muted-text">Active class sessions assigned to you this week.</p>
                </div>
                <span class="pill pill-success"><?php echo count($teacherSessions); ?> session<?php echo count($teacherSessions) !== 1 ? 's' : ''; ?></span>
            </div>

            <?php
            $cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];
            $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s));
            ?>

            <div class="kanban-board">
                <?php foreach ($activeDays as $day => $sessions): ?>
                <div class="kanban-col">
                    <div class="kanban-col-header">
                        <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                        <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                    </div>

                    <?php foreach ($sessions as $s): ?>
                    <?php $accentColor = $cardColors[$s['class_id'] % count($cardColors)]; ?>
                    <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                        <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                        <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                        <div class="kanban-card-meta">
                            <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                            <?php echo e($s['branch_name']); ?>
                        </div>
                        <div class="kanban-card-footer">
                            <span class="kanban-card-time">
                                <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                            </span>
                            <span class="kanban-card-students">
                                <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                            </span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php elseif ($teacherProfile): ?>
        <div class="content-card">
            <h2>My Weekly Schedule</h2>
            <div class="kanban-empty">No active class sessions assigned yet.</div>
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