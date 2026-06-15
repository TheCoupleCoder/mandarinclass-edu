<?php
$pageTitle = 'My Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_permission('view', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    die('Student profile not found.');
}
$studentId = $student['id'];

$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.subject,
        c.is_online,
        c.status,
        c.fee_type,
        c.fee_amount,
        c.meeting_link,
        c.start_date,
        c.end_date,
        b.branch_name,
        u.full_name AS teacher_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM student_classes sc
    INNER JOIN classes c  ON sc.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE sc.student_id = :student_id
    GROUP BY c.id, c.class_code, c.class_name, c.subject, c.is_online, c.status,
             c.fee_type, c.fee_amount, c.meeting_link, c.start_date, c.end_date,
             b.branch_name, u.full_name
    ORDER BY FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name
");
$classesStmt->execute(['student_id' => $studentId]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Classes</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Student'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>Enrolled Classes</h2>
                    <p class="muted-text">All the classes you are currently enrolled in.</p>
                </div>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Class</th>
                        <th>Teacher</th>
                        <th>Branch</th>
                        <th>Weekly Sessions</th>
                        <th>Period</th>
                        <th>Fee</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="9">You are not enrolled in any classes yet.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($class['class_code']); ?></td>
                            <td data-label="Class">
                                <?php echo e($class['class_name']); ?>
                                <?php if (!empty($class['is_online'])): ?>
                                    <span class="pill pill-success">Online</span>
                                <?php endif; ?>
                                <?php if ($class['subject']): ?><br><small><?php echo e($class['subject']); ?></small><?php endif; ?>
                            </td>
                            <td data-label="Teacher"><?php echo e($class['teacher_name'] ?? '—'); ?></td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Weekly Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Fee">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?><br>
                                <small><?php echo e(fee_type_label($class['fee_type'])); ?></small>
                            </td>
                            <td data-label="Status">
                                <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                                    <?php echo e($class['status']); ?>
                                </span>
                            </td>
                            <td data-label="" class="no-wrap">
                                <a href="view.php?id=<?php echo e($class['id']); ?>">View</a>
                                <?php if (!empty($class['is_online']) && !empty($class['meeting_link'])): ?>
                                    | <a href="<?php echo e($class['meeting_link']); ?>" target="_blank" rel="noopener">Join</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
