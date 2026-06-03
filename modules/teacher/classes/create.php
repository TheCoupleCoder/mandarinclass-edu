<?php
$pageTitle = 'Create Class';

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

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
")->fetchAll();

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$error = '';

function normalizeSessions(array $days, array $starts, array $ends): array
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
    $classCode = strtoupper(trim($_POST['class_code'] ?? ''));
    $className = trim($_POST['class_name'] ?? '');
    $branchId  = (int)($_POST['branch_id'] ?? 0);
    $feeType   = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;

    $sessions = normalizeSessions(
        $_POST['session_day_of_week'] ?? [],
        $_POST['session_start_time']  ?? [],
        $_POST['session_end_time']    ?? []
    );

    if ($classCode === '' || $className === '' || $branchId <= 0) {
        $error = 'Please fill in class code, class name, and branch.';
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

            $stmt = $pdo->prepare("
                INSERT INTO classes (class_code, class_name, branch_id, teacher_id, fee_type, fee_amount, status)
                VALUES (:class_code, :class_name, :branch_id, :teacher_id, :fee_type, :fee_amount, 'ACTIVE')
            ");
            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id'  => $branchId,
                'teacher_id' => $teacherId,
                'fee_type'   => $feeType,
                'fee_amount' => $feeAmount,
            ]);

            $classId = $pdo->lastInsertId();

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

            audit_log('CREATE_CLASS', 'TEACHER_CLASSES', 'Teacher created class: ' . $classCode);

            redirect('modules/teacher/classes/index.php');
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
        <h1>Create Class</h1>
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
                       style="width:100%;padding:10px;margin-bottom:12px;"
                       value="<?php echo e($_POST['class_code'] ?? ''); ?>">

                <label>Class Name *</label>
                <input name="class_name" required placeholder="e.g. Beginner Mandarin A"
                       style="width:100%;padding:10px;margin-bottom:12px;"
                       value="<?php echo e($_POST['class_name'] ?? ''); ?>">

                <label>Branch *</label>
                <select name="branch_id" required style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>"
                            <?php echo (int)($_POST['branch_id'] ?? 0) === (int)$branch['id'] ? 'selected' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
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
                        <button type="button" onclick="removeSessionRow(this)"
                                style="padding:10px 14px;border:none;background:#e63946;color:white;border-radius:8px;cursor:pointer;">
                            Remove
                        </button>
                    </div>
                </div>

                <button type="button" onclick="addSessionRow()"
                        style="margin-bottom:20px;padding:10px 14px;border:none;background:#102a43;color:white;border-radius:8px;cursor:pointer;">
                    + Add Session
                </button>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php foreach (['DAILY','WEEKLY','MONTHLY'] as $ft): ?>
                        <option value="<?php echo $ft; ?>" <?php echo ($_POST['fee_type'] ?? 'MONTHLY') === $ft ? 'selected' : ''; ?>>
                            <?php echo ucfirst(strtolower($ft)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount"
                       value="<?php echo e($_POST['fee_amount'] ?? '0.00'); ?>" required
                       style="width:100%;padding:10px;margin-bottom:24px;">

                <button type="submit" class="primary-btn">Save Class</button>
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
