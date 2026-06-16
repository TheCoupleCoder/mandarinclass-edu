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

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

function normalizeSessions(array $days, array $starts, array $ends): array
{
    $sessions = [];

    for ($i = 0; $i < count($days); $i++) {
        $day = $days[$i] ?? '';
        $start = $starts[$i] ?? '';
        $end = $ends[$i] ?? '';

        if ($day === '' && $start === '' && $end === '') {
            continue;
        }

        $sessions[] = [
            'day_of_week' => $day,
            'start_time' => $start,
            'end_time' => $end
        ];
    }

    return $sessions;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $classCode = strtoupper(trim($_POST['class_code'] ?? ''));
    $className = trim($_POST['class_name'] ?? '');
    $branchId = (int)($_POST['branch_id'] ?? 0);
    $teacherId = $_POST['teacher_id'] !== '' ? (int)$_POST['teacher_id'] : null;
    $feeType = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;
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
                    teacher_id = :teacher_id,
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
                'teacher_id' => $teacherId,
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

                <label>Branch *</label>
                <select name="branch_id" required class="form-control js-searchable">
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>" <?php echo $class['branch_id'] == $branch['id'] ? 'selected' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Teacher</label>
                <select name="teacher_id" class="form-control-lg js-searchable">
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

                <div id="session-wrapper">
                    <?php foreach ($classSessions as $session): ?>
                        <div class="session-row">
                            <div>
                                <label>Day *</label>
                                <select name="session_day_of_week[]" required class="form-control">
                                    <option value="">-- Select Day --</option>
                                    <?php foreach ($days as $day): ?>
                                        <option value="<?php echo $day; ?>" <?php echo $session['day_of_week'] === $day ? 'selected' : ''; ?>>
                                            <?php echo $day; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div>
                                <label>Start Time *</label>
                                <input type="time" name="session_start_time[]" value="<?php echo e(substr($session['start_time'], 0, 5)); ?>" required class="form-control">
                            </div>

                            <div>
                                <label>End Time *</label>
                                <input type="time" name="session_end_time[]" value="<?php echo e(substr($session['end_time'], 0, 5)); ?>" required class="form-control">
                            </div>

                            <button type="button" onclick="removeSessionRow(this)" class="btn-danger">
                                Remove
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>

                <button type="button" onclick="addSessionRow()" class="btn-dark mb-20">
                    + Add Session
                </button>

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

<script>
    function addSessionRow() {
        const wrapper = document.getElementById('session-wrapper');
        const firstRow = wrapper.querySelector('.session-row');
        const newRow = firstRow.cloneNode(true);

        newRow.querySelectorAll('select, input').forEach(function (field) {
            field.value = '';
        });

        wrapper.appendChild(newRow);
    }

    function removeSessionRow(button) {
        const wrapper = document.getElementById('session-wrapper');
        const rows = wrapper.querySelectorAll('.session-row');

        if (rows.length <= 1) {
            alert('At least one session is required.');
            return;
        }

        button.closest('.session-row').remove();
    }
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>