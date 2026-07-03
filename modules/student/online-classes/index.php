<?php
$pageTitle = 'My Online Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_online_classes');
require_permission('view', 'module_online_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_name,
        c.subject,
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
      AND c.is_online = 1
      AND c.status = 'ACTIVE'
    GROUP BY c.id, c.class_name, c.subject, c.meeting_link, c.start_date, c.end_date, b.branch_name, u.full_name
    ORDER BY c.class_name
");
$classesStmt->execute(['student_id' => $studentId]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Online Classes</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Student'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>My Weekly Online Classes</h2>
                    <p class="muted-text">Each class repeats every week. Use the same join link each session.</p>
                </div>
                <?php if (can('create', 'module_online_classes')): ?>
                <a href="browse.php" class="primary-btn">+ Book a Class</a>
                <?php endif; ?>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Teacher</th>
                        <th>Weekly Sessions</th>
                        <th>Period</th>
                        <th>Branch</th>
                        <th>Join</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="7">
                                You have no online classes yet. <a href="browse.php">Browse available classes.</a>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Class">
                                <?php echo e($class['class_name']); ?>
                                <?php if ($class['subject']): ?><br><small><?php echo e($class['subject']); ?></small><?php endif; ?>
                            </td>
                            <td data-label="Teacher"><?php echo e($class['teacher_name'] ?? '—'); ?></td>
                            <td data-label="Weekly Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Join">
                                <?php if (!empty($class['meeting_link'])): ?>
                                    <a href="<?php echo e($class['meeting_link']); ?>" target="_blank" rel="noopener" class="btn-sm btn-sm-enable">Join</a>
                                <?php else: ?>
                                    <span class="muted-text">Link coming soon</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="" class="no-wrap">
                                <?php if (can('edit', 'module_online_classes')): ?>
                                <form method="post" action="cancel.php" style="display:inline;"
                                      onsubmit="return confirm('Cancel this weekly online class?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="class_id" value="<?php echo e($class['id']); ?>">
                                    <button type="submit" class="btn-link action-danger">Cancel</button>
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
