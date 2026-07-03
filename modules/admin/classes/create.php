<?php
$pageTitle = 'Add Class';

require_once __DIR__ . '/../../../includes/header.php';

// Shared by admins and teachers. Teachers reach this via "My Classes → Create";
// the only differences are the access gate, who the class is assigned to, and the
// redirect/heading context — everything else is identical.
$isTeacher = (current_user_role() === ROLE_TEACHER);

if (!$isTeacher && current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature($isTeacher ? 'portal_teacher' : 'module_classes');
require_permission('create', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);     // DDL — outside any transaction
ensure_online_class_columns($pdo); // DDL
ensure_packages_schema($pdo);      // DDL — levels table for the level selector
ensure_credits_schema($pdo);       // DDL — classes.level_id column

$error   = '';
$heading = $isTeacher ? 'Create Class' : 'Add Class';
$listUrl   = $isTeacher ? 'modules/teacher/classes/index.php'      : 'modules/admin/classes/index.php';
$onlineUrl = $isTeacher ? 'modules/teacher/availability/index.php' : 'modules/admin/online-classes/index.php';

$onlineEnabled = is_feature_enabled('module_online_classes');

// Teachers are assigned to their own class; admins pick from the teacher list.
$selfTeacherId = null;
$teachers      = [];
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $tRow = $tStmt->fetch();
    if (!$tRow) {
        render_error_page('Teacher profile not found.', 404);
    }
    $selfTeacherId = (int)$tRow['id'];
} else {
    $teachers = $pdo->query("
        SELECT t.id, t.employee_code, u.full_name
        FROM teachers t
        INNER JOIN users u ON t.user_id = u.id
        WHERE t.status = 'ACTIVE'
        ORDER BY u.full_name
    ")->fetchAll();
}

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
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
    $branchId  = (int)($_POST['branch_id'] ?? 0);
    $levelId   = ($_POST['level_id'] ?? '') !== '' ? (int)$_POST['level_id'] : null;
    $feeType   = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;

    // Teacher: always themselves. Admin: from the selector.
    $teacherId = $isTeacher
        ? $selfTeacherId
        : (($_POST['teacher_id'] ?? '') !== '' ? (int)$_POST['teacher_id'] : null);

    $isOnline  = ($onlineEnabled && ($_POST['class_mode'] ?? 'IN_PERSON') === 'ONLINE') ? 1 : 0;
    $subject   = trim($_POST['subject'] ?? ''); // applies to all classes, not just online
    $capacity  = $isOnline ? (int)($_POST['capacity'] ?? 0) : null;
    $startDate = trim($_POST['start_date'] ?? '');
    $endDate   = trim($_POST['end_date'] ?? '');

    $sessions = normalizeSessions(
        $_POST['session_day_of_week'] ?? [],
        $_POST['session_start_time']  ?? [],
        $_POST['session_end_time']    ?? []
    );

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
        $error = 'Please add at least one weekly session.';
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
                INSERT INTO classes
                    (class_code, class_name, branch_id, level_id, teacher_id, fee_type, fee_amount,
                     is_online, subject, capacity, start_date, end_date, status)
                VALUES
                    (:class_code, :class_name, :branch_id, :level_id, :teacher_id, :fee_type, :fee_amount,
                     :is_online, :subject, :capacity, :start_date, :end_date, 'ACTIVE')
            ");
            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id'  => $branchId,
                'level_id'   => $levelId,
                'teacher_id' => $teacherId,
                'fee_type'   => $feeType,
                'fee_amount' => $feeAmount,
                'is_online'  => $isOnline,
                'subject'    => $subject !== '' ? $subject : null,
                'capacity'   => $isOnline ? $capacity : null,
                'start_date' => $startDate !== '' ? $startDate : null,
                'end_date'   => $endDate !== '' ? $endDate : null,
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

            audit_log('CREATE_CLASS', $isTeacher ? 'TEACHER_CLASSES' : 'CLASSES',
                ($isTeacher ? 'Teacher created ' : 'Created ') . ($isOnline ? 'online ' : '')
                . 'class ' . $className . ' (ID ' . $classId . ')');

            redirect($isOnline ? $onlineUrl : $listUrl);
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
        <h1><?php echo e($heading); ?></h1>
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
                       class="form-control"
                       value="<?php echo e($_POST['class_code'] ?? ''); ?>">

                <label>Class Name *</label>
                <input name="class_name" required placeholder="e.g. Beginner Mandarin A"
                       class="form-control"
                       value="<?php echo e($_POST['class_name'] ?? ''); ?>">

                <label>Subject</label>
                <input name="subject" placeholder="e.g. HSK 1 Speaking (optional)"
                       class="form-control"
                       value="<?php echo e($_POST['subject'] ?? ''); ?>">

                <div id="online-fields" style="<?php echo $mode === 'ONLINE' ? '' : 'display:none;'; ?>">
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
                        <option value="<?php echo e($branch['id']); ?>"
                            <?php echo (int)($_POST['branch_id'] ?? 0) === (int)$branch['id'] ? 'selected' : ''; ?>>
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
                            <?php echo ((int)($_POST['level_id'] ?? 0) === (int)$lo['id']) ? 'selected' : ''; ?>>
                            <?php echo e($lo['level_name']); ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($lvlGroup !== null) echo '</optgroup>'; ?>
                </select>
                <p class="muted-text">Map this class to a level so attendance deducts 1 credit per session attended.</p>

                <?php if (!$isTeacher): ?>
                <label>Teacher</label>
                <select name="teacher_id" class="form-control">
                    <option value="">-- No Teacher Assigned --</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <option value="<?php echo e($teacher['id']); ?>"
                            <?php echo (int)($_POST['teacher_id'] ?? 0) === (int)$teacher['id'] ? 'selected' : ''; ?>>
                            <?php echo e($teacher['full_name']); ?> (<?php echo e($teacher['employee_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>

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

                <?php require __DIR__ . '/../../../includes/partials/class-session-rows.php'; ?>

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required class="form-control">
                    <?php foreach (fee_type_options() as $ftValue => $ftLabel): ?>
                        <option value="<?php echo $ftValue; ?>" <?php echo ($_POST['fee_type'] ?? 'MONTHLY') === $ftValue ? 'selected' : ''; ?>>
                            <?php echo e($ftLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount"
                       value="<?php echo e($_POST['fee_amount'] ?? '0.00'); ?>" required
                       class="form-control-lg">

                <button type="submit" class="primary-btn">Save Class</button>
                <a href="<?php echo BASE_URL; ?>/<?php echo $listUrl; ?>" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<script src="<?php echo BASE_URL; ?>/assets/js/class-form.js"></script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
