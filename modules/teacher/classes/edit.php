<?php
$pageTitle = 'Edit Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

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

    $sessions = normalizeSessionsEdit(
        $_POST['session_day_of_week'] ?? [],
        $_POST['session_start_time']  ?? [],
        $_POST['session_end_time']    ?? []
    );

    if ($className === '' || $branchId <= 0) {
        $error = 'Please fill in class name and branch.';
    } elseif (!in_array($feeType, ['DAILY', 'WEEKLY', 'MONTHLY'], true)) {
        $error = 'Invalid fee type.';
    } elseif ($feeAmount < 0) {
        $error = 'Fee amount cannot be negative.';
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
                    fee_type = :fee_type, fee_amount = :fee_amount
                WHERE id = :id AND teacher_id = :teacher_id
            ")->execute([
                'class_name' => $className,
                'branch_id'  => $branchId,
                'fee_type'   => $feeType,
                'fee_amount' => $feeAmount,
                'id'         => $classId,
                'teacher_id' => $teacherId,
            ]);

            $pdo->prepare("DELETE FROM class_sessions WHERE class_id = :class_id")
                ->execute(['class_id' => $classId]);

            $sessionStmt = $pdo->prepare("
                INSERT INTO class_sessions (class_id, day_of_week, start_time, end_time, status)
                VALUES (:class_id, :day_of_week, :start_time, :end_time, 'ACTIVE')
            ");
            foreach ($sessions as $s) {
                $sessionStmt->execute([
                    'class_id'    => $classId,
                    'day_of_week' => $s['day_of_week'],
                    'start_time'  => $s['start_time'],
                    'end_time'    => $s['end_time'],
                ]);
            }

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

            <p class="muted-text" style="margin-bottom:20px;">
                Class Code: <strong><?php echo e($class['class_code']); ?></strong>
                &nbsp;|&nbsp; Status: <strong><?php echo e($class['status']); ?></strong>
            </p>

            <form method="post">

                <h3>Class Information</h3>

                <label>Class Name *</label>
                <input name="class_name" required
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['class_name'] ?? '') : $class['class_name']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Branch *</label>
                <select name="branch_id" required style="width:100%;padding:10px;margin-bottom:20px;">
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
                    <div class="session-row" style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:10px;margin-bottom:12px;align-items:end;">
                        <div>
                            <label>Day *</label>
                            <select name="session_day_of_week[]" required style="width:100%;padding:10px;">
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
                                   style="width:100%;padding:10px;">
                        </div>
                        <div>
                            <label>End Time *</label>
                            <input type="time" name="session_end_time[]" required
                                   value="<?php echo e(substr($s['end_time'] ?? '', 0, 5)); ?>"
                                   style="width:100%;padding:10px;">
                        </div>
                        <button type="button" onclick="removeSessionRow(this)"
                                style="padding:10px 14px;border:none;background:#e63946;color:white;border-radius:8px;cursor:pointer;">
                            Remove
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>

                <button type="button" onclick="addSessionRow()"
                        style="margin-bottom:20px;padding:10px 14px;border:none;background:#102a43;color:white;border-radius:8px;cursor:pointer;">
                    + Add Session
                </button>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php
                    $selectedFeeType = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['fee_type'] ?? '') : $class['fee_type'];
                    foreach (['DAILY','WEEKLY','MONTHLY'] as $ft):
                    ?>
                        <option value="<?php echo $ft; ?>" <?php echo $selectedFeeType === $ft ? 'selected' : ''; ?>>
                            <?php echo ucfirst(strtolower($ft)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount" required
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['fee_amount'] ?? '') : number_format((float)$class['fee_amount'], 2)); ?>"
                       style="width:100%;padding:10px;margin-bottom:24px;">

                <button type="submit" class="primary-btn">Update Class</button>
                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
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
