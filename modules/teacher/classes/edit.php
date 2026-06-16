<?php
$pageTitle = 'Edit Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_permission('edit', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction
ensure_fee_type_options($pdo);     // DDL — outside any transaction

$teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
$teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    die('Teacher profile not found.');
}

$teacherId = $teacher['id'];

$classId = (int)($_GET['id'] ?? 0);

// Verify this class belongs to the teacher
$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id AND c.teacher_id = :teacher_id
    LIMIT 1
");
$classStmt->execute(['id' => $classId, 'teacher_id' => $teacherId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/teacher/classes/index.php');
}

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
")->fetchAll();

$existingSessionsStmt = $pdo->prepare("
    SELECT * FROM class_sessions WHERE class_id = :class_id ORDER BY
    FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
");
$existingSessionsStmt->execute(['class_id' => $classId]);
$existingSessions = $existingSessionsStmt->fetchAll();

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$error   = '';
$success = '';

function normalizeSessionsEdit(array $days, array $starts, array $ends): array
{
    $sessions = [];
    for ($i = 0; $i < count($days); $i++) {
        $day   = $days[$i]   ?? '';
        $start = $starts[$i] ?? '';
        $end   = $ends[$i]   ?? '';
        if ($day === '' && $start === '' && $end === '') continue;
        $sessions[] = ['day_of_week' => $day, 'start_time' => $start, 'end_time' => $end];
    }
    return $sessions;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $className = trim($_POST['class_name'] ?? '');
    $branchId  = (int)($_POST['branch_id'] ?? 0);
    $feeType   = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;

    $isOnline = (int)($class['is_online'] ?? 0) === 1;
    $subject  = $isOnline ? trim($_POST['subject'] ?? '') : '';
    $capacity = $isOnline ? (int)($_POST['capacity'] ?? 0) : null;
    $startDate = trim($_POST['start_date'] ?? '');
    $endDate   = trim($_POST['end_date'] ?? '');

    // Online capacity can't drop below the number already enrolled.
    $enrolledCount = 0;
    if ($isOnline) {
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM student_classes WHERE class_id = :id");
        $cnt->execute(['id' => $classId]);
        $enrolledCount = (int)$cnt->fetchColumn();
    }

    $sessions = normalizeSessionsEdit(
        $_POST['session_day_of_week'] ?? [],
        $_POST['session_start_time']  ?? [],
        $_POST['session_end_time']    ?? []
    );

    if ($className === '' || $branchId <= 0) {
        $error = 'Please fill in class name and branch.';
    } elseif (!is_valid_fee_type($feeType)) {
        $error = 'Invalid fee type.';
    } elseif ($feeAmount < 0) {
        $error = 'Fee amount cannot be negative.';
    } elseif ($isOnline && $capacity < 1) {
        $error = 'Online classes need a capacity of at least 1 student.';
    } elseif ($isOnline && $capacity < $enrolledCount) {
        $error = 'Capacity cannot be lower than the ' . $enrolledCount . ' student(s) already booked.';
    } elseif (($dateError = class_dates_error($startDate, $endDate)) !== '') {
        $error = $dateError;
    } elseif (empty($sessions)) {
        $error = 'Please add at least one class session.';
    } else {
        foreach ($sessions as $s) {
            if (!in_array($s['day_of_week'], $days, true) || $s['start_time'] === '' || $s['end_time'] === '') {
                $error = 'Please complete all session day/time fields.';
                break;
            }
            if ($s['start_time'] >= $s['end_time']) {
                $error = 'Each session end time must be later than start time.';
                break;
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $pdo->prepare("
                UPDATE classes
                SET class_name = :class_name, branch_id = :branch_id,
                    fee_type = :fee_type, fee_amount = :fee_amount,
                    subject = :subject, capacity = :capacity,
                    start_date = :start_date, end_date = :end_date
                WHERE id = :id AND teacher_id = :teacher_id
            ")->execute([
                'class_name' => $className,
                'branch_id'  => $branchId,
                'fee_type'   => $feeType,
                'fee_amount' => $feeAmount,
                'subject'    => ($isOnline && $subject !== '') ? $subject : null,
                'capacity'   => $isOnline ? $capacity : null,
                'start_date' => $startDate !== '' ? $startDate : null,
                'end_date'   => $endDate !== '' ? $endDate : null,
                'id'         => $classId,
                'teacher_id' => $teacherId,
            ]);

            // Diff sessions instead of wipe-and-recreate, so kept sessions retain
            // their IDs (and their attendance stays attached). Dropped sessions are
            // soft-deleted (status INACTIVE), never hard-deleted.
            $existingStmt = $pdo->prepare("
                SELECT id, day_of_week, start_time, end_time
                FROM class_sessions
                WHERE class_id = :class_id
            ");
            $existingStmt->execute(['class_id' => $classId]);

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
            foreach ($sessions as $s) {
                $sig = $s['day_of_week'] . '|' . substr($s['start_time'], 0, 5) . '|' . substr($s['end_time'], 0, 5);
                if (isset($sigToId[$sig])) {
                    $reuseStmt->execute([
                        'day_of_week' => $s['day_of_week'],
                        'start_time'  => $s['start_time'],
                        'end_time'    => $s['end_time'],
                        'id'          => $sigToId[$sig],
                    ]);
                    $keepIds[] = $sigToId[$sig];
                } else {
                    $insertSession->execute([
                        'class_id'    => $classId,
                        'day_of_week' => $s['day_of_week'],
                        'start_time'  => $s['start_time'],
                        'end_time'    => $s['end_time'],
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
            $deactivateStmt->execute(array_merge([$classId], $keepIds));

            $pdo->commit();

            audit_log('EDIT_CLASS', 'TEACHER_CLASSES', 'Teacher updated class ID: ' . $classId);

            $success = 'Class updated successfully.';

            // Refresh class and sessions data after save
            $classStmt->execute(['id' => $classId, 'teacher_id' => $teacherId]);
            $class = $classStmt->fetch();

            $existingSessionsStmt->execute(['class_id' => $classId]);
            $existingSessions = $existingSessionsStmt->fetchAll();
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update class.';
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
            <?php if ($success): ?>
                <div class="alert-success"><?php echo e($success); ?></div>
            <?php endif; ?>

            <?php $isOnlineClass = (int)($class['is_online'] ?? 0) === 1; ?>

            <p class="muted-text" style="margin-bottom:20px;">
                Class Code: <strong><?php echo e($class['class_code']); ?></strong>
                &nbsp;|&nbsp; Status: <strong><?php echo e($class['status']); ?></strong>
                &nbsp;|&nbsp; Type: <strong><?php echo $isOnlineClass ? 'Online' : 'In-person'; ?></strong>
            </p>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <h3>Class Information</h3>

                <label>Class Name *</label>
                <input name="class_name" required
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['class_name'] ?? '') : $class['class_name']); ?>"
                       class="form-control">

                <?php if ($isOnlineClass): ?>
                    <label>Subject</label>
                    <input name="subject" class="form-control"
                           value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['subject'] ?? '') : ($class['subject'] ?? '')); ?>">

                    <label>Capacity (max students) *</label>
                    <input type="number" name="capacity" min="1" step="1" required class="form-control"
                           value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['capacity'] ?? '') : ($class['capacity'] ?? '1')); ?>">
                <?php endif; ?>

                <label>Branch *</label>
                <select name="branch_id" required class="form-control-lg">
                    <option value="">-- Select Branch --</option>
                    <?php
                    $selectedBranch = $_SERVER['REQUEST_METHOD'] === 'POST' ? (int)($_POST['branch_id'] ?? 0) : (int)$class['branch_id'];
                    foreach ($branches as $branch):
                    ?>
                        <option value="<?php echo e($branch['id']); ?>" <?php echo $selectedBranch === (int)$branch['id'] ? 'selected' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>Class Period</h3>

                <label>Start Date *</label>
                <input type="date" name="start_date" required class="form-control"
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['start_date'] ?? '') : ($class['start_date'] ?? '')); ?>">

                <label>End Date</label>
                <input type="date" name="end_date" class="form-control-lg"
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['end_date'] ?? '') : ($class['end_date'] ?? '')); ?>">
                <p class="muted-text">Leave the end date blank for an ongoing class.</p>

                <h3>Weekly Sessions</h3>

                <div id="session-wrapper">
                    <?php
                    $renderSessions = $_SERVER['REQUEST_METHOD'] === 'POST'
                        ? array_map(fn($i) => [
                            'day_of_week' => $_POST['session_day_of_week'][$i] ?? '',
                            'start_time'  => $_POST['session_start_time'][$i] ?? '',
                            'end_time'    => $_POST['session_end_time'][$i] ?? '',
                          ], range(0, max(0, count($_POST['session_day_of_week'] ?? []) - 1)))
                        : $existingSessions;

                    foreach ($renderSessions as $s):
                    ?>
                    <div class="session-row">
                        <div>
                            <label>Day *</label>
                            <select name="session_day_of_week[]" required class="form-control">
                                <option value="">-- Select Day --</option>
                                <?php foreach ($days as $day): ?>
                                    <option value="<?php echo $day; ?>" <?php echo ($s['day_of_week'] ?? '') === $day ? 'selected' : ''; ?>>
                                        <?php echo $day; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label>Start Time *</label>
                            <input type="time" name="session_start_time[]" required
                                   value="<?php echo e(substr($s['start_time'] ?? '', 0, 5)); ?>"
                                   class="form-control">
                        </div>
                        <div>
                            <label>End Time *</label>
                            <input type="time" name="session_end_time[]" required
                                   value="<?php echo e(substr($s['end_time'] ?? '', 0, 5)); ?>"
                                   class="form-control">
                        </div>
                        <button type="button" onclick="removeSessionRow(this)"
                                class="btn-danger">
                            Remove
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>

                <button type="button" onclick="addSessionRow()"
                        class="btn-dark mb-20">
                    + Add Session
                </button>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required class="form-control">
                    <?php
                    $selectedFeeType = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['fee_type'] ?? '') : $class['fee_type'];
                    foreach (fee_type_options() as $ftValue => $ftLabel):
                    ?>
                        <option value="<?php echo $ftValue; ?>" <?php echo $selectedFeeType === $ftValue ? 'selected' : ''; ?>>
                            <?php echo e($ftLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount" required
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['fee_amount'] ?? '') : number_format((float)$class['fee_amount'], 2)); ?>"
                       class="form-control-lg">

                <button type="submit" class="primary-btn">Update Class</button>
                <a href="index.php" class="ml-10">Cancel</a>
            </form>

            <?php if ($class['status'] === 'ACTIVE'): ?>
            <hr style="margin:24px 0;border:none;border-top:1px solid var(--border-light);">
            <h3>Finished with this class?</h3>
            <p class="muted-text">
                Closing archives the class: it's hidden from active use (attendance, scheduling, enrolment)
                and its end date is set to today if one isn't set. All history is kept; an admin can reopen it.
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

<script>
    function addSessionRow() {
        const wrapper = document.getElementById('session-wrapper');
        const newRow  = wrapper.querySelector('.session-row').cloneNode(true);
        newRow.querySelectorAll('select, input').forEach(f => f.value = '');
        wrapper.appendChild(newRow);
    }

    function removeSessionRow(btn) {
        const wrapper = document.getElementById('session-wrapper');
        if (wrapper.querySelectorAll('.session-row').length <= 1) {
            alert('At least one session is required.');
            return;
        }
        btn.closest('.session-row').remove();
    }
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
