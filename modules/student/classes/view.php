<?php
$pageTitle = 'Class Details';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_permission('view', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo);     // DDL — outside any transaction
ensure_enrollment_history_table($pdo); // so past (removed) enrollments stay viewable

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

$classId = (int)($_GET['id'] ?? 0);

// A class the student is currently rostered in OR has any enrollment history for,
// so past (removed) classes shown in "My Classes" remain viewable.
$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name, u.full_name AS teacher_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    WHERE c.id = :class_id
      AND (
          EXISTS(SELECT 1 FROM student_classes sc
                 WHERE sc.student_id = :sid_roster AND sc.class_id = c.id)
          OR EXISTS(SELECT 1 FROM student_enrollment_history h
                    WHERE h.student_id = :sid_hist AND h.class_id = c.id)
      )
    LIMIT 1
");
$classStmt->execute([
    'class_id'   => $classId,
    'sid_roster' => $studentId,
    'sid_hist'   => $studentId,
]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/student/classes/index.php');
}

$sessionsStmt = $pdo->prepare("
    SELECT day_of_week, start_time, end_time, status
    FROM class_sessions
    WHERE class_id = :class_id
    ORDER BY FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
");
$sessionsStmt->execute(['class_id' => $classId]);
$sessions = $sessionsStmt->fetchAll();

$attendanceStmt = $pdo->prepare("
    SELECT a.attendance_date, a.status, a.remarks,
           cs.day_of_week, cs.start_time, cs.end_time
    FROM attendance a
    LEFT JOIN class_sessions cs ON a.class_session_id = cs.id
    WHERE a.student_id = :student_id AND a.class_id = :class_id
    ORDER BY a.attendance_date DESC, a.id DESC
");
$attendanceStmt->execute(['student_id' => $studentId, 'class_id' => $classId]);
$attendance = $attendanceStmt->fetchAll();

$isOnline = !empty($class['is_online']);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'My Classes', 'href' => BASE_URL . '/modules/student/classes/index.php'],
                ['label' => $class['class_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Class Details</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>
                        <?php echo e($class['class_name']); ?>
                        <?php if ($isOnline): ?><span class="pill pill-success">Online</span><?php endif; ?>
                    </h2>
                    <p class="muted-text">
                        Code: <strong><?php echo e($class['class_code']); ?></strong>
                        <?php if ($class['subject']): ?>&nbsp;|&nbsp; <?php echo e($class['subject']); ?><?php endif; ?>
                        &nbsp;|&nbsp; Status:
                        <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                            <?php echo e($class['status']); ?>
                        </span>
                    </p>
                </div>
                <?php if ($isOnline && !empty($class['meeting_link'])): ?>
                    <a href="<?php echo e($class['meeting_link']); ?>" target="_blank" rel="noopener" class="primary-btn">Join Class</a>
                <?php endif; ?>
            </div>

            <div class="info-grid">
                <div>
                    <p><strong>Teacher:</strong> <?php echo e($class['teacher_name'] ?? '—'); ?></p>
                    <p><strong>Branch:</strong> <?php echo e($class['branch_name']); ?></p>
                    <p><strong>Period:</strong> <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?></p>
                </div>
                <div>
                    <p><strong>Format:</strong> <?php echo $isOnline ? 'Online class' : 'In-person class'; ?></p>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Weekly Sessions</h2>
            <?php if (empty($sessions)): ?>
                <p class="muted-text">No sessions configured.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Day</th>
                            <th>Start Time</th>
                            <th>End Time</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($sessions as $s): ?>
                            <?php if ($s['status'] !== 'ACTIVE') continue; ?>
                            <tr>
                                <td data-label="Day"><?php echo e(ucfirst(strtolower($s['day_of_week']))); ?></td>
                                <td data-label="Start Time"><?php echo e(substr($s['start_time'], 0, 5)); ?></td>
                                <td data-label="End Time"><?php echo e(substr($s['end_time'], 0, 5)); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>My Attendance</h2>
            <?php if (empty($attendance)): ?>
                <p class="muted-text">No attendance records for this class yet.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Session</th>
                            <th>Status</th>
                            <th>Remarks</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($attendance as $a): ?>
                            <tr>
                                <td data-label="Date"><?php echo e($a['attendance_date']); ?></td>
                                <td data-label="Session">
                                    <?php if ($a['day_of_week']): ?>
                                        <?php echo e(ucfirst(strtolower($a['day_of_week']))); ?>
                                        <?php echo e(substr($a['start_time'], 0, 5)); ?>-<?php echo e(substr($a['end_time'], 0, 5)); ?>
                                    <?php else: ?>
                                        <span class="muted-text">—</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Status"><?php echo e($a['status']); ?></td>
                                <td data-label="Remarks"><?php echo e($a['remarks']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
