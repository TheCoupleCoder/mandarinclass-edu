<?php
$pageTitle = 'Add Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');
require_permission('create', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);     // DDL — outside any transaction
ensure_online_class_columns($pdo); // DDL — outside any transaction

$error = '';

$onlineEnabled = is_feature_enabled('module_online_classes');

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

    $isOnline  = ($onlineEnabled && ($_POST['class_mode'] ?? 'IN_PERSON') === 'ONLINE') ? 1 : 0;
    $subject   = $isOnline ? trim($_POST['subject'] ?? '') : '';
    $capacity  = $isOnline ? (int)($_POST['capacity'] ?? 0) : null;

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
    } elseif ($isOnline && $capacity < 1) {
        $error = 'Online classes need a capacity of at least 1 student.';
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

            $stmt = $pdo->prepare("
                INSERT INTO classes (
                    class_code,
                    class_name,
                    branch_id,
                    teacher_id,
                    fee_type,
                    fee_amount,
                    is_online,
                    subject,
                    capacity,
                    start_date,
                    end_date,
                    status
                ) VALUES (
                    :class_code,
                    :class_name,
                    :branch_id,
                    :teacher_id,
                    :fee_type,
                    :fee_amount,
                    :is_online,
                    :subject,
                    :capacity,
                    :start_date,
                    :end_date,
                    'ACTIVE'
                )
            ");

            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id' => $branchId,
                'teacher_id' => $teacherId,
                'fee_type' => $feeType,
                'fee_amount' => $feeAmount,
                'is_online' => $isOnline,
                'subject' => ($isOnline && $subject !== '') ? $subject : null,
                'capacity' => $isOnline ? $capacity : null,
                'start_date' => $startDate !== '' ? $startDate : null,
                'end_date' => $endDate !== '' ? $endDate : null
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

            audit_log('CREATE_CLASS', 'CLASSES',
                'Created ' . ($isOnline ? 'online ' : '') . 'class ' . $className . ' (ID ' . $classId . ')');

            redirect($isOnline
                ? 'modules/admin/online-classes/index.php'
                : 'modules/admin/classes/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to create class. Class code may already exist.';
        }
    }
}

$mode = $_POST['class_mode'] ?? 'IN_PERSON';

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
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <h3>Class Information</h3>

                <?php if ($onlineEnabled): ?>
                <label>Class Type *</label>
                <select name="class_mode" id="class_mode" required class="form-control" onchange="toggleOnlineFields()">
                    <option value="IN_PERSON" <?php echo $mode !== 'ONLINE' ? 'selected' : ''; ?>>In-person class</option>
                    <option value="ONLINE"    <?php echo $mode === 'ONLINE' ? 'selected' : ''; ?>>Online class</option>
                </select>
                <?php else: ?>
                <input type="hidden" name="class_mode" value="IN_PERSON">
                <?php endif; ?>

                <label>Class Code *</label>
                <input name="class_code" required placeholder="e.g. CLS001"
                       class="form-control">

                <label>Class Name *</label>
                <input name="class_name" required placeholder="e.g. Beginner Mandarin A"
                       class="form-control">

                <div id="online-fields" style="<?php echo $mode === 'ONLINE' ? '' : 'display:none;'; ?>">
                    <label>Subject</label>
                    <input name="subject" placeholder="e.g. HSK 1 Speaking (optional)"
                           class="form-control"
                           value="<?php echo e($_POST['subject'] ?? ''); ?>">

                    <label>Capacity (max students) *</label>
                    <input type="number" name="capacity" min="1" step="1"
                           class="form-control"
                           value="<?php echo e($_POST['capacity'] ?? '1'); ?>">
                    <p class="muted-text">Students self-book online classes until capacity is reached. Set to 1 for private classes.</p>
                </div>

                <label>Branch *</label>
                <select name="branch_id" required class="form-control">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>">
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Teacher</label>
                <select name="teacher_id" class="form-control">
                    <option value="">-- No Teacher Assigned --</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <option value="<?php echo e($teacher['id']); ?>">
                            <?php echo e($teacher['full_name']); ?> (<?php echo e($teacher['employee_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>Class Period</h3>

                <label>Start Date *</label>
                <input type="date" name="start_date" required class="form-control"
                       value="<?php echo e($_POST['start_date'] ?? ''); ?>">

                <label>End Date</label>
                <input type="date" name="end_date" class="form-control-lg"
                       value="<?php echo e($_POST['end_date'] ?? ''); ?>">
                <p class="muted-text">Leave the end date blank for an ongoing class.</p>

                <h3>Weekly Sessions</h3>
                <p class="muted-text" id="sessions-hint" style="<?php echo $mode === 'ONLINE' ? '' : 'display:none;'; ?>">
                    Add every weekly session this online class runs. A student who books the class joins all of them.
                </p>

                <div id="session-wrapper">
                    <div class="session-row">
                        <div>
                            <label>Day *</label>
                            <select name="session_day_of_week[]" required class="form-control">
                                <option value="">-- Select Day --</option>
                                <?php foreach ($days as $day): ?>
                                    <option value="<?php echo $day; ?>"><?php echo $day; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div>
                            <label>Start Time *</label>
                            <input type="time" name="session_start_time[]" required class="form-control">
                        </div>

                        <div>
                            <label>End Time *</label>
                            <input type="time" name="session_end_time[]" required class="form-control">
                        </div>

                        <button type="button" onclick="removeSessionRow(this)" class="btn-danger">
                            Remove
                        </button>
                    </div>
                </div>

                <button type="button" onclick="addSessionRow()" class="btn-dark mb-20">
                    + Add Session
                </button>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required class="form-control">
                    <?php foreach (fee_type_options() as $ftValue => $ftLabel): ?>
                        <option value="<?php echo $ftValue; ?>" <?php echo $ftValue === 'MONTHLY' ? 'selected' : ''; ?>>
                            <?php echo e($ftLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount" value="0.00" required
                       class="form-control-lg">

                <button type="submit" class="primary-btn">
                    Save Class
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<script>
    function toggleOnlineFields() {
        var modeEl = document.getElementById('class_mode');
        var isOnline = modeEl && modeEl.value === 'ONLINE';
        var fields = document.getElementById('online-fields');
        var hint   = document.getElementById('sessions-hint');
        if (fields) fields.style.display = isOnline ? '' : 'none';
        if (hint)   hint.style.display   = isOnline ? '' : 'none';
        var cap = document.querySelector('#online-fields input[name="capacity"]');
        if (cap) cap.required = isOnline;
    }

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

    toggleOnlineFields();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>