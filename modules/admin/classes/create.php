<?php
$pageTitle = 'Add Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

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

    $sessionDays = $_POST['session_day_of_week'] ?? [];
    $sessionStarts = $_POST['session_start_time'] ?? [];
    $sessionEnds = $_POST['session_end_time'] ?? [];

    $sessions = normalizeSessions($sessionDays, $sessionStarts, $sessionEnds);

    if ($classCode === '' || $className === '' || $branchId <= 0) {
        $error = 'Please fill in class code, class name, and branch.';
    } elseif (!in_array($feeType, ['DAILY', 'WEEKLY', 'MONTHLY'])) {
        $error = 'Invalid fee type.';
    } elseif ($feeAmount < 0) {
        $error = 'Fee amount cannot be negative.';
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
             * We still populate old day_of_week/start_time/end_time columns
             * for backward compatibility while other modules are being upgraded.
             */
            $stmt = $pdo->prepare("
                INSERT INTO classes (
                    class_code,
                    class_name,
                    branch_id,
                    teacher_id,
                    day_of_week,
                    start_time,
                    end_time,
                    fee_type,
                    fee_amount,
                    status
                ) VALUES (
                    :class_code,
                    :class_name,
                    :branch_id,
                    :teacher_id,
                    :day_of_week,
                    :start_time,
                    :end_time,
                    :fee_type,
                    :fee_amount,
                    'ACTIVE'
                )
            ");

            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id' => $branchId,
                'teacher_id' => $teacherId,
                'day_of_week' => $firstSession['day_of_week'],
                'start_time' => $firstSession['start_time'],
                'end_time' => $firstSession['end_time'],
                'fee_type' => $feeType,
                'fee_amount' => $feeAmount
            ]);

            $classId = $pdo->lastInsertId();

            $sessionStmt = $pdo->prepare("
                INSERT INTO class_sessions (
                    class_id,
                    day_of_week,
                    start_time,
                    end_time,
                    status
                ) VALUES (
                    :class_id,
                    :day_of_week,
                    :start_time,
                    :end_time,
                    'ACTIVE'
                )
            ");

            foreach ($sessions as $session) {
                $sessionStmt->execute([
                    'class_id' => $classId,
                    'day_of_week' => $session['day_of_week'],
                    'start_time' => $session['start_time'],
                    'end_time' => $session['end_time']
                ]);
            }

            $pdo->commit();

            redirect('modules/admin/classes/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to create class. Class code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add Class</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="post">
                <h3>Class Information</h3>

                <label>Class Code *</label>
                <input name="class_code" required placeholder="e.g. CLS001"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Class Name *</label>
                <input name="class_name" required placeholder="e.g. Beginner Mandarin A"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Branch *</label>
                <select name="branch_id" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>">
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Teacher</label>
                <select name="teacher_id" style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="">-- No Teacher Assigned --</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <option value="<?php echo e($teacher['id']); ?>">
                            <?php echo e($teacher['full_name']); ?> (<?php echo e($teacher['employee_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>Weekly Sessions</h3>

                <div id="session-wrapper">
                    <div class="session-row" style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:10px;margin-bottom:12px;align-items:end;">
                        <div>
                            <label>Day *</label>
                            <select name="session_day_of_week[]" required style="width:100%;padding:10px;">
                                <option value="">-- Select Day --</option>
                                <?php foreach ($days as $day): ?>
                                    <option value="<?php echo $day; ?>"><?php echo $day; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label>Start Time *</label>
                            <input type="time" name="session_start_time[]" required style="width:100%;padding:10px;">
                        </div>

                        <div>
                            <label>End Time *</label>
                            <input type="time" name="session_end_time[]" required style="width:100%;padding:10px;">
                        </div>

                        <button type="button" onclick="removeSessionRow(this)" style="padding:10px 14px;border:none;background:#e63946;color:white;border-radius:8px;">
                            Remove
                        </button>
                    </div>
                </div>

                <button type="button" onclick="addSessionRow()" style="margin-bottom:20px;padding:10px 14px;border:none;background:#102a43;color:white;border-radius:8px;">
                    + Add Session
                </button>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="DAILY">Daily</option>
                    <option value="WEEKLY">Weekly</option>
                    <option value="MONTHLY" selected>Monthly</option>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount" value="0.00" required
                       style="width:100%;padding:10px;margin-bottom:20px;">

                <button type="submit" class="primary-btn">
                    Save Class
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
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