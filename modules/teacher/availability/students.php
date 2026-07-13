<?php
$pageTitle = 'Online Class Students';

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

$classId = (int)($_GET['id'] ?? 0);

$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id) AND c.is_online = 1
    LIMIT 1
");
$classStmt->execute(['id' => $classId, 'teacher_id' => $teacherId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/teacher/availability/index.php');
}

$rosterStmt = $pdo->prepare("
    SELECT
        s.student_code,
        u.full_name,
        u.email,
        (SELECT h.start_date
         FROM student_enrollment_history h
         WHERE h.student_id = s.id AND h.class_id = :class_id_sub AND h.end_date IS NULL
         ORDER BY h.start_date DESC LIMIT 1) AS joined_date
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u    ON s.user_id = u.id
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");
$rosterStmt->execute(['class_id' => $classId, 'class_id_sub' => $classId]);
$roster = $rosterStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'My Availability', 'href' => BASE_URL . '/modules/teacher/availability/index.php'],
                ['label' => $class['class_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Online Class Students</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2><?php echo e($class['class_name']); ?></h2>
            <p class="muted-text">
                <?php echo e($class['class_code']); ?>
                <?php echo $class['subject'] ? ' · ' . e($class['subject']) : ''; ?>
                &nbsp;·&nbsp; <?php echo e($class['branch_name']); ?>
                &nbsp;·&nbsp; <?php echo count($roster); ?> / <?php echo (int)$class['capacity']; ?> booked
            </p>
        </div>

        <div class="content-card">
            <h2>Booked Students (<?php echo count($roster); ?>)</h2>

            <?php if (empty($roster)): ?>
                <p class="muted-text">No students have booked this class yet.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Booked Since</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($roster as $r): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($r['student_code']); ?></td>
                                <td data-label="Name"><?php echo e($r['full_name']); ?></td>
                                <td data-label="Email"><?php echo e($r['email']); ?></td>
                                <td data-label="Booked Since"><?php echo e($r['joined_date'] ?: '—'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
