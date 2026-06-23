<?php
$pageTitle = 'My Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('view', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction
ensure_packages_schema($pdo);      // DDL — levels/programmes for the Level column
ensure_credits_schema($pdo);       // DDL — classes.level_id column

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
        c.is_online,
        c.start_date,
        c.end_date,
        b.branch_name,
        lv.name AS level_name,
        pr.name AS programme_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary,
        COUNT(DISTINCT sc.student_id) AS student_count
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN levels lv ON c.level_id = lv.id
    LEFT JOIN programmes pr ON lv.programme_id = pr.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE c.teacher_id = :teacher_id
    GROUP BY c.id, c.class_code, c.class_name, c.fee_type, c.fee_amount, c.status, b.branch_name, lv.name, pr.name
    ORDER BY c.id DESC
");
$classesStmt->execute(['teacher_id' => $teacherId]);
$classes = $classesStmt->fetchAll();

$flashSuccess = isset($_GET['deleted']) ? 'Class deleted successfully.'
    : (isset($_GET['closed']) ? 'Class closed and archived.' : '');
$flashError   = isset($_GET['error'])   ? urldecode($_GET['error'])     : '';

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
        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>
        <?php if ($flashError): ?>
            <div class="alert-error"><?php echo e($flashError); ?></div>
        <?php endif; ?>
        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>Classes</h2>
                    <p class="muted-text">Classes you are assigned to or have created.</p>
                </div>
                <?php if (can('create', 'module_classes')): ?>
                <a href="<?php echo BASE_URL; ?>/modules/admin/classes/create.php" class="primary-btn">+ Create Class</a>
                <?php endif; ?>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Class Name</th>
                        <th>Branch</th>
                        <th>Level</th>
                        <th>Sessions</th>
                        <th>Period</th>
                        <th>Fee</th>
                        <th style="text-align:center;">Students</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="10">No classes found. <a href="<?php echo BASE_URL; ?>/modules/admin/classes/create.php">Create your first class.</a></td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($class['class_code']); ?></td>
                            <td data-label="Class Name">
                                <?php echo e($class['class_name']); ?>
                                <?php if (!empty($class['is_online'])): ?>
                                    <span class="pill pill-success">Online</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Level">
                                <?php if (!empty($class['level_name'])): ?>
                                    <?php echo e($class['level_name']); ?>
                                    <br><small class="muted-text"><?php echo e($class['programme_name']); ?></small>
                                <?php else: ?>
                                    <span class="muted-text">—</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Fee">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?><br>
                                <small><?php echo e(fee_type_label($class['fee_type'])); ?></small>
                            </td>
                            <td data-label="Students" style="text-align:center;"><?php echo e($class['student_count']); ?></td>
                            <td data-label="Status">
                                <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                                    <?php echo e($class['status']); ?>
                                </span>
                            </td>
                            <td data-label="" class="no-wrap">
                                <a href="view.php?id=<?php echo e($class['id']); ?>">View</a>
                                <?php if (can('edit', 'module_classes')): ?>
                                |
                                <a href="edit.php?id=<?php echo e($class['id']); ?>">Edit</a>
                                <?php endif; ?>
                                <?php if (can('delete', 'module_classes')): ?>
                                |
                                <form method="post" action="delete.php" style="display:inline;"
                                      onsubmit="return confirm('Permanently delete &quot;<?php echo e($class['class_name']); ?>&quot;? This also removes its sessions and enrollment history. This cannot be undone.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($class['id']); ?>">
                                    <button type="submit" class="btn-link action-danger">Delete</button>
                                </form>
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
