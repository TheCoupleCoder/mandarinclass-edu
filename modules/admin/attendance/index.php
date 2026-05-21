<?php
$pageTitle = 'Attendance Management';

require_once __DIR__ . '/../../../includes/header.php';

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacherId = null;

if ($isTeacher) {
    $stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $stmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $stmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $teacherId = $teacher['id'];
}

if ($isTeacher) {
    $stmt = $pdo->prepare("
        SELECT 
            c.*,
            b.branch_name,
            u.full_name AS teacher_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.teacher_id = :teacher_id
          AND c.status = 'ACTIVE'
        ORDER BY c.day_of_week, c.start_time
    ");
    $stmt->execute(['teacher_id' => $teacherId]);
} else {
    $stmt = $pdo->query("
        SELECT 
            c.*,
            b.branch_name,
            u.full_name AS teacher_name
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.status = 'ACTIVE'
        ORDER BY c.day_of_week, c.start_time
    ");
}

$classes = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Classes</h2>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Class</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Teacher</th>
                        <th style="padding:12px;text-align:left;">Schedule</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td colspan="5" style="padding:14px;">No classes available.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;">
                                <?php echo e($class['class_name']); ?>
                                <br>
                                <small><?php echo e($class['class_code']); ?></small>
                            </td>
                            <td style="padding:12px;"><?php echo e($class['branch_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['teacher_name'] ?? '-'); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($class['day_of_week']); ?>
                                <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($class['end_time'], 0, 5)); ?>
                            </td>
                            <td style="padding:12px;">
                                <a href="take.php?class_id=<?php echo e($class['id']); ?>">Take Attendance</a>
                                |
                                <a href="view.php?class_id=<?php echo e($class['id']); ?>">View Records</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>