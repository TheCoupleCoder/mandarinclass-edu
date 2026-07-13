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
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

ensure_enrollment_history_table($pdo); // so past (removed) enrollments stay visible

// Show every class the student is currently rostered in OR has any enrollment
// history for, so a removed/finished student keeps access to classes they
// attended and paid for. `in_roster` distinguishes current from past.
$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.subject,
        c.is_online,
        c.status,
        c.meeting_link,
        c.start_date,
        c.end_date,
        b.branch_name,
        u.full_name AS teacher_name,
        EXISTS(
            SELECT 1 FROM student_classes scx
            WHERE scx.student_id = :sid_roster AND scx.class_id = c.id
        ) AS in_roster,
        (SELECT h.end_date FROM student_enrollment_history h
         WHERE h.student_id = :sid_he AND h.class_id = c.id
         ORDER BY h.start_date DESC LIMIT 1) AS last_end,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM (
        SELECT class_id FROM student_classes           WHERE student_id = :sid_u1
        UNION
        SELECT class_id FROM student_enrollment_history WHERE student_id = :sid_u2
    ) recs
    INNER JOIN classes c  ON recs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    GROUP BY c.id, c.class_code, c.class_name, c.subject, c.is_online, c.status,
             c.meeting_link, c.start_date, c.end_date,
             b.branch_name, u.full_name
    ORDER BY in_roster DESC, FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name
");
$classesStmt->execute([
    'sid_roster' => $studentId,
    'sid_he'     => $studentId,
    'sid_u1'     => $studentId,
    'sid_u2'     => $studentId,
]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>My Classes</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>Enrolled Classes</h2>
                    <p class="muted-text">Your current and past classes. Classes aren't a fixed weekly commitment
                        anymore — book any available session for a specific date.</p>
                </div>
                <?php if (can('create', 'module_classes')): ?>
                <a href="book.php" class="primary-btn">+ Book a Session</a>
                <?php endif; ?>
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
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="8">You have no classes yet.</td>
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
                                <?php if (empty($class['in_roster'])): ?>
                                    <span class="pill" style="background:#eceff1;color:#6b7280;">Past</span>
                                <?php endif; ?>
                                <?php if ($class['subject']): ?><br><small><?php echo e($class['subject']); ?></small><?php endif; ?>
                                <?php if (empty($class['in_roster']) && !empty($class['last_end'])): ?>
                                    <br><small class="muted-text">Left <?php echo e($class['last_end']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Teacher"><?php echo e($class['teacher_name'] ?? '—'); ?></td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Weekly Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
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
