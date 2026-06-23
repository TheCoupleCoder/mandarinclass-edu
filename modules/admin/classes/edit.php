<?php
$pageTitle = 'Edit Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');
require_permission('edit', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);     // DDL — outside any transaction
ensure_online_class_columns($pdo); // DDL — outside any transaction
ensure_packages_schema($pdo);      // DDL — levels table for the level selector
ensure_credits_schema($pdo);       // DDL — classes.level_id column

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM classes WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$class = $stmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

$sessionsStmt = $pdo->prepare("
    SELECT *
    FROM class_sessions
    WHERE class_id = :class_id
      AND status = 'ACTIVE'
    ORDER BY FIELD(day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
");
$sessionsStmt->execute(['class_id' => $id]);
$classSessions = $sessionsStmt->fetchAll();

if (empty($classSessions)) {
    $classSessions[] = [
        'day_of_week' => '',
        'start_time' => '',
        'end_time' => ''
    ];
}

$error = '';

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
")->fetchAll();

$teachers = $pdo->query("
    SELECT
        t.id,
        t.employee_code,
        u.full_name
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.status = 'ACTIVE'
    ORDER BY u.full_name
")->fetchAll();

$levelOptions = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' AND p.status = 'ACTIVE'
    ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

// normalizeSessions() lives in includes/functions.php (shared by admin & teacher class forms).

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $classCode = strtoupper(trim($_POST['class_code'] ?? ''));
    $className = trim($_POST['class_name'] ?? '');
    $branchId = (int)($_POST['branch_id'] ?? 0);
    $teacherId = $_POST['teacher_id'] !== '' ? (int)$_POST['teacher_id'] : null;
    $feeType = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;
    $levelId = ($_POST['level_id'] ?? '') !== '' ? (int)$_POST['level_id'] : null;
    $subject = trim($_POST['subject'] ?? '');
    $status = $_POST['status'] ?? 'ACTIVE';
    $startDate = trim($_POST['start_date'] ?? '');
    $endDate = trim($_POST['end_date'] ?? '');

    $sessionDays = $_POST['session_day_of_week'] ?? [];
    $sessionStarts = $_POST['session_start_time'] ?? [];
    $sessionEnds = $_POST['session_end_time'] ?? [];

    $sessions = normalizeSessions($sessionDays, $sessionStarts, $sessionEnds);

    if ($classCode === '' || $className === '' || $branchId <= 0) {
        $error = 'Please fill in class code, class name, and branch.';
    } elseif (!is_valid_fee_type($feeType)) {
        $error = 'Invalid fee type.';
    } elseif ($feeAmount < 0) {
        $error = 'Fee amount cannot be negative.';
    } elseif (($dateError = class_dates_error($startDate, $endDate)) !== '') {
        $error = $dateError;
    } elseif (empty($sessions)) {
        $error = 'Please add at least one class session.';
    } else {
        foreach ($sessions as $session) {
            if (
                !in_array($session['day_of_week'], $days) ||
                $session['start_time'] === '' ||
                $session['end_time'] === ''
            ) {
                $error = 'Please complete all session day/time fields.';
                break;
            }

            if ($session['start_time'] >= $session['end_time']) {
                $error = 'Each session end time must be later than start time.';
                break;
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $firstSession = $sessions[0];

            /*
             * Keep old schedule fields synced during migration phase.
             */
            $stmt = $pdo->prepare("
                UPDATE classes
                SET
                    class_code = :class_code,
                    class_name = :class_name,
                    branch_id = :branch_id,
                    level_id = :level_id,
                    teacher_id = :teacher_id,
                    subject = :subject,
                    fee_type = :fee_type,
                    fee_amount = :fee_amount,
                    start_date = :start_date,
                    end_date = :end_date,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id' => $branchId,
                'level_id' => $levelId,
                'teacher_id' => $teacherId,
                'subject' => $subject !== '' ? $subject : null,
                'fee_type' => $feeType,
                'fee_amount' => $feeAmount,
                'start_date' => $startDate !== '' ? $startDate : null,
                'end_date' => $endDate !== '' ? $endDate : null,
                'status' => $status,
                'id' => $id
            ]);

            // Diff sessions instead of wipe-and-recreate, so kept sessions retain
            // their IDs (and their attendance stays attached). Dropped sessions are
            // soft-deleted (status INACTIVE), never hard-deleted — their history
            // and any "not held" flags survive.
            $existingStmt = $pdo->prepare("
                SELECT id, day_of_week, start_time, end_time
                FROM class_sessions
                WHERE class_id = :class_id
            ");
            $existingStmt->execute(['class_id' => $id]);

            $sigToId = [];
            foreach ($existingStmt->fetchAll() as $row) {
                $sig = $row['day_of_week'] . '|' . substr($row['start_time'], 0, 5) . '|' . substr($row['end_time'], 0, 5);
                if (!isset($sigToId[$sig])) {
                    $sigToId[$sig] = (int)$row['id'];
                }
            }

            $reuseStmt = $pdo->prepare("
                UPDATE class_sessions
                SET status = 'ACTIVE', day_of_week = :day_of_week, start_time = :start_time, end_time = :end_time
                WHERE id = :id
            ");
            $insertSession = $pdo->prepare("
                INSERT INTO class_sessions (class_id, day_of_week, start_time, end_time, status)
                VALUES (:class_id, :day_of_week, :start_time, :end_time, 'ACTIVE')
            ");

            $keepIds = [];
            foreach ($sessions as $session) {
                $sig = $session['day_of_week'] . '|' . substr($session['start_time'], 0, 5) . '|' . substr($session['end_time'], 0, 5);
                if (isset($sigToId[$sig])) {
                    $reuseStmt->execute([
                        'day_of_week' => $session['day_of_week'],
                        'start_time'  => $session['start_time'],
                        'end_time'    => $session['end_time'],
                        'id'          => $sigToId[$sig],
                    ]);
                    $keepIds[] = $sigToId[$sig];
                } else {
                    $insertSession->execute([
                        'class_id'    => $id,
                        'day_of_week' => $session['day_of_week'],
                        'start_time'  => $session['start_time'],
                        'end_time'    => $session['end_time'],
                    ]);
                    $newId = (int)$pdo->lastInsertId();
                    $keepIds[] = $newId;
                    $sigToId[$sig] = $newId;
                }
            }

            $ph = implode(',', array_fill(0, count($keepIds), '?'));
            $deactivateStmt = $pdo->prepare("
                UPDATE class_sessions
                SET status = 'INACTIVE'
                WHERE class_id = ? AND status = 'ACTIVE' AND id NOT IN ($ph)
            ");
            $deactivateStmt->execute(array_merge([$id], $keepIds));

            $pdo->commit();

            audit_log('UPDATE_CLASS', 'CLASSES', 'Updated class ID ' . $id . ' (' . $className . ')');

            redirect('modules/admin/classes/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update class. Class code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Class</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <h3>Class Information</h3>

                <label>Class Code *</label>
                <input name="class_code" value="<?php echo e($class['class_code']); ?>" required
                       class="form-control">

                <label>Class Name *</label>
                <input name="class_name" value="<?php echo e($class['class_name']); ?>" required
                       class="form-control">

                <label>Subject</label>
                <input name="subject" class="form-control" placeholder="optional"
                       value="<?php echo e($class['subject'] ?? ''); ?>">

                <label>Branch *</label>
                <select name="branch_id" required class="form-control">
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>" <?php echo $class['branch_id'] == $branch['id'] ? 'selected' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Level (for credits)</label>
                <select name="level_id" class="form-control">
                    <option value="">-- No level (attendance won't use credits) --</option>
                    <?php
                    $lvlGroup = null;
                    foreach ($levelOptions as $lo):
                        if ($lo['programme_name'] !== $lvlGroup):
                            if ($lvlGroup !== null) echo '</optgroup>';
                            $lvlGroup = $lo['programme_name'];
                            echo '<optgroup label="' . e($lvlGroup) . '">';
                        endif;
                    ?>
                        <option value="<?php echo e($lo['id']); ?>"
                            <?php echo ((int)($class['level_id'] ?? 0) === (int)$lo['id']) ? 'selected' : ''; ?>>
                            <?php echo e($lo['level_name']); ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($lvlGroup !== null) echo '</optgroup>'; ?>
                </select>
                <p class="muted-text">Map this class to a level so attendance deducts 1 credit per session attended.</p>

                <label>Teacher</label>
                <select name="teacher_id" class="form-control-lg">
                    <option value="">-- No Teacher Assigned --</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <option value="<?php echo e($teacher['id']); ?>" <?php echo $class['teacher_id'] == $teacher['id'] ? 'selected' : ''; ?>>
                            <?php echo e($teacher['full_name']); ?> (<?php echo e($teacher['employee_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>Class Period</h3>

                <label>Start Date *</label>
                <input type="date" name="start_date" required class="form-control"
                       value="<?php echo e($class['start_date'] ?? ''); ?>">

                <label>End Date</label>
                <input type="date" name="end_date" class="form-control-lg"
                       value="<?php echo e($class['end_date'] ?? ''); ?>">
                <p class="muted-text">Leave the end date blank for an ongoing class.</p>

                <h3>Weekly Sessions</h3>

                <?php
                $renderSessions = $classSessions;
                require __DIR__ . '/../../../includes/partials/class-session-rows.php';
                ?>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required class="form-control">
                    <?php foreach (fee_type_options() as $ftValue => $ftLabel): ?>
                        <option value="<?php echo $ftValue; ?>" <?php echo $class['fee_type'] === $ftValue ? 'selected' : ''; ?>>
                            <?php echo e($ftLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount"
                       value="<?php echo e(number_format((float)$class['fee_amount'], 2, '.', '')); ?>"
                       required
                       class="form-control-lg">

                <label>Status</label>
                <select name="status" class="form-control-lg">
                    <option value="ACTIVE" <?php echo $class['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $class['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <button type="submit" class="primary-btn">
                    Update Class
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>

            <?php if ($class['status'] === 'ACTIVE'): ?>
            <hr style="margin:24px 0;border:none;border-top:1px solid var(--border-light);">
            <h3>Finished with this class?</h3>
            <p class="muted-text">
                Closing archives the class: it's hidden from active use (attendance, scheduling, enrolment)
                and its end date is set to today if one isn't set. All history is kept, and it can be reopened later.
            </p>
            <form method="post" action="close.php"
                  onsubmit="return confirm('Close and archive this class now? It will be hidden from active use. History is kept.');">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="id" value="<?php echo e($class['id']); ?>">
                <button type="submit" class="btn-dark">Close &amp; Archive Class</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

<script src="<?php echo BASE_URL; ?>/assets/js/class-form.js"></script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>