<?php
$pageTitle = 'My Availability';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_feature('module_online_classes');
require_permission('view', 'module_online_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    render_error_page('Teacher profile not found.', 404);
}
$teacherId = $teacher['id'];

$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.subject,
        c.capacity,
        c.status,
        c.meeting_link,
        c.start_date,
        c.end_date,
        b.branch_name,
        (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS booked_count,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.teacher_id = :teacher_id
      AND c.is_online = 1
    GROUP BY c.id, c.class_code, c.class_name, c.subject, c.capacity, c.status, c.meeting_link, b.branch_name
    ORDER BY FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name
");
$classesStmt->execute(['teacher_id' => $teacherId]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Availability</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Teacher'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>My Online Classes</h2>
                    <p class="muted-text">
                        Online classes students can book. Create one from
                        <a href="<?php echo BASE_URL; ?>/modules/admin/classes/create.php">My Classes → Create Class</a>
                        and choose "Online class".
                    </p>
                </div>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Weekly Sessions</th>
                        <th>Period</th>
                        <th style="text-align:center;">Booked</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="8">
                                No online classes yet.
                                <a href="<?php echo BASE_URL; ?>/modules/admin/classes/create.php">Create one.</a>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($class['class_code']); ?></td>
                            <td data-label="Class">
                                <?php echo e($class['class_name']); ?>
                                <?php if ($class['subject']): ?><br><small><?php echo e($class['subject']); ?></small><?php endif; ?>
                            </td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Weekly Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Booked" style="text-align:center;">
                                <?php echo (int)$class['booked_count']; ?> / <?php echo (int)$class['capacity']; ?>
                            </td>
                            <td data-label="Status">
                                <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                                    <?php echo e($class['status']); ?>
                                </span>
                            </td>
                            <td data-label="" class="no-wrap">
                                <?php $printed = false; ?>
                                <?php if (can('view', 'module_online_classes')): ?>
                                <a href="students.php?id=<?php echo e($class['id']); ?>">Students</a>
                                <?php $printed = true; ?>
                                <?php endif; ?>
                                <?php if (can('edit', 'module_classes')): ?>
                                <?php if ($printed): ?>|<?php endif; ?>
                                <a href="<?php echo BASE_URL; ?>/modules/teacher/classes/edit.php?id=<?php echo e($class['id']); ?>">Edit</a>
                                <?php $printed = true; ?>
                                <?php endif; ?>
                                <?php if (can('edit', 'module_online_classes')): ?>
                                <?php if ($printed): ?>|<?php endif; ?>
                                <form method="post" action="cancel.php" style="display:inline;"
                                      onsubmit="return confirm('<?php echo $class['status'] === 'ACTIVE' ? 'Deactivate this class? Students will no longer be able to book it.' : 'Reactivate this class for bookings?'; ?>');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="action" value="<?php echo $class['status'] === 'ACTIVE' ? 'deactivate' : 'activate'; ?>">
                                    <input type="hidden" name="class_id" value="<?php echo e($class['id']); ?>">
                                    <button type="submit" class="btn-link <?php echo $class['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                        <?php echo $class['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                    </button>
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
