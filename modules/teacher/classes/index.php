<?php
$pageTitle = 'My Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    die('Teacher profile not found.');
}

$teacherId = $teacher['id'];

$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        c.status,
        b.branch_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary,
        COUNT(DISTINCT sc.student_id) AS student_count
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE c.teacher_id = :teacher_id
    GROUP BY c.id, c.class_code, c.class_name, c.fee_type, c.fee_amount, c.status, b.branch_name
    ORDER BY c.id DESC
");
$classesStmt->execute(['teacher_id' => $teacherId]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Classes</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Teacher'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:20px;">
                <div>
                    <h2>Classes</h2>
                    <p class="muted-text">Classes you are assigned to or have created.</p>
                </div>
                <a href="create.php" class="primary-btn">+ Create Class</a>
            </div>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Code</th>
                        <th style="padding:12px;text-align:left;">Class Name</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Sessions</th>
                        <th style="padding:12px;text-align:left;">Fee</th>
                        <th style="padding:12px;text-align:center;">Students</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td colspan="8" style="padding:14px;">No classes found. <a href="create.php">Create your first class.</a></td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($class['class_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['class_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['branch_name']); ?></td>
                            <td style="padding:12px;font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td style="padding:12px;">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?><br>
                                <small><?php echo e($class['fee_type']); ?></small>
                            </td>
                            <td style="padding:12px;text-align:center;"><?php echo e($class['student_count']); ?></td>
                            <td style="padding:12px;">
                                <span style="padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600;
                                    <?php echo $class['status'] === 'ACTIVE' ? 'background:#d1fae5;color:#065f46;' : 'background:#fee2e2;color:#991b1b;'; ?>">
                                    <?php echo e($class['status']); ?>
                                </span>
                            </td>
                            <td style="padding:12px;white-space:nowrap;">
                                <a href="view.php?id=<?php echo e($class['id']); ?>">View</a>
                                |
                                <a href="edit.php?id=<?php echo e($class['id']); ?>">Edit</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
