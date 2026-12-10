<?php
$pageTitle = 'Add Class';

// Teachers may only create ONLINE classes (in-person classes are set up by the
// office), so they get the teacher's online class form instead of this page.
require_once __DIR__ . '/../../../includes/auth.php';
require_login();
if (current_user_role() === ROLE_TEACHER) {
    redirect('modules/teacher/classes/online-form.php');
}

require_once __DIR__ . '/../../../includes/header.php';

// Shared by admins and teachers. Teachers reach this via "My Classes → Create";
// the only differences are the access gate, who the class is assigned to, and the
// redirect/heading context — everything else is identical.
$isTeacher = (current_user_role() === ROLE_TEACHER);

if (!$isTeacher && !is_admin_role()) {
    redirect('index.php');
}
require_feature($isTeacher ? 'portal_teacher' : 'module_classes');
require_permission('create', 'module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);     // DDL — outside any transaction
ensure_online_class_columns($pdo); // DDL

$error   = '';
$heading = $isTeacher ? 'Create Class' : 'Add Class';
$listUrl   = $isTeacher ? 'modules/teacher/classes/index.php'      : 'modules/admin/classes/index.php';
$onlineUrl = $isTeacher ? 'modules/teacher/availability/index.php' : 'modules/admin/online-classes/index.php';

$onlineEnabled = is_feature_enabled('module_online_classes');

// Branch admin gets a one-option picker — their own branch.
$branches = selectable_branches($pdo);

$teachersList = active_teachers_with_branches($pdo);

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

// normalizeSessions() lives in includes/functions.php (shared by admin & teacher class forms).

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $classCode = strtoupper(trim($_POST['class_code'] ?? ''));
    $className = trim($_POST['class_name'] ?? '');
    $branchId  = (int)($_POST['branch_id'] ?? 0);
    $teacherId = (int)($_POST['teacher_id'] ?? 0) ?: null;
    $feeType   = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;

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
    } elseif (!can_access_branch($branchId)) {
        $error = 'You may only create classes at your own branch.';
    } elseif ($teacherId !== null && !teacher_can_teach_branch($pdo, $teacherId, $branchId)) {
        // The picker only offers this branch's teachers; check the posted one too.
        $error = 'That teacher does not work at this branch.';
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
                    (class_code, class_name, branch_id, teacher_id, fee_type, fee_amount,
                     is_online, subject, capacity, start_date, end_date, status)
                VALUES
                    (:class_code, :class_name, :branch_id, :teacher_id, :fee_type, :fee_amount,
                     :is_online, :subject, :capacity, :start_date, :end_date, 'ACTIVE')
            ");
            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id'  => $branchId,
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

            $auditBranch = 'branch #' . $branchId;
            foreach ($branches as $b) {
                if ((int)$b['id'] === $branchId) {
                    $auditBranch = (string)$b['branch_name'];
                }
            }
            $auditTeacher = 'no teacher';
            foreach ($teachersList as $t) {
                if ($teacherId !== null && (int)$t['id'] === $teacherId) {
                    $auditTeacher = 'teacher ' . $t['full_name'];
                }
            }
            $auditTimes = implode(', ', array_map(
                fn($s) => ucfirst(strtolower(substr($s['day_of_week'], 0, 3))) . ' ' . date('g:i a', strtotime($s['start_time'])) . '–' . date('g:i a', strtotime($s['end_time'])),
                $sessions
            ));
            audit_log('CREATE_CLASS', $isTeacher ? 'TEACHER_CLASSES' : 'CLASSES',
                ($isTeacher ? 'Teacher created ' : 'Created ') . ($isOnline ? 'online ' : '')
                . 'class ' . $className . ' (' . $classCode . ') at ' . $auditBranch . ', ' . $auditTeacher
                . ', fee ' . audit_money($feeAmount) . ' ' . audit_words($feeType)
                . ', weekly ' . $auditTimes
                . ($startDate !== '' ? ', from ' . date('j M Y', strtotime($startDate)) : '')
                . ($endDate !== '' ? ' until ' . date('j M Y', strtotime($endDate)) : '')
                . ($isOnline ? ', capacity ' . $capacity : ''),
                ['entity' => ['class', (int)$classId, $className . ' (' . $classCode . ')'], 'branch' => $branchId]);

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

                <label>Default Teacher</label>
                <select name="teacher_id" class="form-control">
                    <option value="">— No default teacher —</option>
                    <?php foreach ($teachersList as $t): ?>
                        <option value="<?php echo (int)$t['id']; ?>"
                            <?php echo (int)($_POST['teacher_id'] ?? 0) === (int)$t['id'] ? 'selected' : ''; ?>>
                            <?php echo e($t['full_name']); ?><?php echo $t['branches'] ? ' — ' . e($t['branches']) : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="muted-text">The teacher expected to teach this class by default. Any teacher assigned to the
                    branch can still take over — or this teacher can release — a specific session from the attendance
                    screen, per date.</p>

                <p class="muted-text">A class no longer has one fixed level — students in the same session can be at
                    different levels. Attendance deducts 1 credit from each student's own level bucket automatically.</p>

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
