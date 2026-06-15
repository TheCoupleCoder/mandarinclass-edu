<?php
$pageTitle = 'Book an Online Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_online_classes');
require_permission('create', 'module_online_classes');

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

$flashError   = $_GET['error']   ?? '';
$flashSuccess = $_GET['success'] ?? '';

// Active online classes with a free seat that the student isn't already in.
$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_name,
        c.subject,
        c.capacity,
        c.fee_type,
        c.fee_amount,
        c.start_date,
        c.end_date,
        b.branch_name,
        u.full_name AS teacher_name,
        (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS booked_count,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.is_online = 1
      AND c.status = 'ACTIVE'
      AND c.id NOT IN (
            SELECT class_id FROM student_classes WHERE student_id = :student_id
      )
    GROUP BY c.id, c.class_name, c.subject, c.capacity, c.fee_type, c.fee_amount, c.start_date, c.end_date, b.branch_name, u.full_name
    HAVING booked_count < c.capacity
    ORDER BY c.class_name
");
$classesStmt->execute(['student_id' => $studentId]);
$classes = $classesStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Book an Online Class</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/student/online-classes/index.php">← My Online Classes</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($flashError): ?>
            <div class="alert-error"><?php echo e($flashError); ?></div>
        <?php endif; ?>
        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Available Online Classes</h2>
                    <p class="muted-text">Booking a class reserves your seat for every weekly session until you cancel.</p>
                </div>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Teacher</th>
                        <th>Weekly Sessions</th>
                        <th>Period</th>
                        <th>Fee</th>
                        <th style="text-align:center;">Seats Left</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="7">No available online classes right now.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <?php $seatsLeft = (int)$class['capacity'] - (int)$class['booked_count']; ?>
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
                            <td data-label="Fee">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?><br>
                                <small><?php echo e(fee_type_label($class['fee_type'])); ?></small>
                            </td>
                            <td data-label="Seats Left" style="text-align:center;"><?php echo $seatsLeft; ?></td>
                            <td data-label="" class="no-wrap">
                                <form method="post" action="book.php" style="display:inline;"
                                      onsubmit="return confirm('Book this class every week?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="class_id" value="<?php echo e($class['id']); ?>">
                                    <button type="submit" class="btn-sm btn-sm-enable">Book</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
