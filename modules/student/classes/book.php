<?php
$pageTitle = 'Book a Session';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_permission('create', 'module_classes');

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

// Every weekly session of every ACTIVE class (in-person and online) — a student
// can book any of them for a specific upcoming date, no standing roster required.
$sessionsStmt = $pdo->query("
    SELECT
        cs.id AS class_session_id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        c.subject,
        c.is_online,
        c.capacity,
        b.branch_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE cs.status = 'ACTIVE' AND c.status = 'ACTIVE'
    ORDER BY b.branch_name, c.class_name,
        FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
");
$sessions = $sessionsStmt->fetchAll();

$dayMap = [
    'MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4,
    'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7,
];

// Next occurrence of each weekday, as a sensible default date value.
$today    = new DateTime(app_today());
$todayDow = (int)$today->format('N');
foreach ($sessions as &$s) {
    $targetDow = $dayMap[$s['day_of_week']] ?? $todayDow;
    $diff = ($targetDow - $todayDow + 7) % 7;
    $next = clone $today;
    if ($diff > 0) {
        $next->modify("+{$diff} days");
    }
    $s['next_date'] = $next->format('Y-m-d');
}
unset($s);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Book a Session</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/student/classes/index.php">← My Classes</a>
        </div>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>

        <div class="content-card">
            <h2>Available Sessions</h2>
            <p class="muted-text">Pick a date and book a seat — subject to capacity and any other session you've already booked that day.</p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Weekly Slot</th>
                        <th>Date</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($sessions)): ?>
                        <tr>
                            <td data-label="" colspan="5">No active sessions available right now.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($sessions as $s): ?>
                        <tr>
                            <td data-label="Class">
                                <?php echo e($s['class_name']); ?>
                                <?php if (!empty($s['is_online'])): ?><span class="pill pill-success">Online</span><?php endif; ?>
                                <br><small><?php echo e($s['class_code']); ?><?php echo $s['subject'] ? ' · ' . e($s['subject']) : ''; ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($s['branch_name']); ?></td>
                            <td data-label="Weekly Slot">
                                <?php echo e(ucfirst(strtolower($s['day_of_week']))); ?>
                                <?php echo e(substr($s['start_time'], 0, 5)); ?>–<?php echo e(substr($s['end_time'], 0, 5)); ?>
                            </td>
                            <td data-label="Date">
                                <input type="date" form="book-form-<?php echo (int)$s['class_session_id']; ?>"
                                       name="date" value="<?php echo e($s['next_date']); ?>" min="<?php echo e(app_today()); ?>" class="filter-input">
                            </td>
                            <td data-label="">
                                <form id="book-form-<?php echo (int)$s['class_session_id']; ?>" method="post" action="book-session.php" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="class_session_id" value="<?php echo (int)$s['class_session_id']; ?>">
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
