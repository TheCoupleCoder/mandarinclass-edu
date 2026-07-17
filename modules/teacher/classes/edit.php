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
    render_error_page('Teacher profile not found.', 404);
}

$teacherId = $teacher['id'];

$classId = (int)($_GET['id'] ?? 0);

// Classes no longer have one fixed teacher — a teacher may edit any class at a
// branch they're assigned to (teacher_branches).
$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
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

$teachersList = active_teachers_with_branches($pdo);

$existingSessionsStmt = $pdo->prepare("
    SELECT * FROM class_sessions WHERE class_id = :class_id ORDER BY
    FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
");
$existingSessionsStmt->execute(['class_id' => $classId]);
$existingSessions = $existingSessionsStmt->fetchAll();

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$error   = '';
$success = '';

// normalizeSessions() lives in includes/functions.php (shared by admin & teacher class forms).

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $className = trim($_POST['class_name'] ?? '');
    $branchId  = (int)($_POST['branch_id'] ?? 0);
    $defaultTeacherId = (int)($_POST['teacher_id'] ?? 0) ?: null;
    $feeType   = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;

    $isOnline = (int)($class['is_online'] ?? 0) === 1;
    $subject  = trim($_POST['subject'] ?? ''); // applies to all classes, not just online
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

    $sessions = normalizeSessions(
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
                    teacher_id = :default_teacher_id,
                    fee_type = :fee_type, fee_amount = :fee_amount,
                    subject = :subject, capacity = :capacity,
                    start_date = :start_date, end_date = :end_date
                WHERE id = :id AND branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
            ")->execute([
                'class_name'         => $className,
                'branch_id'          => $branchId,
                'default_teacher_id' => $defaultTeacherId,
                'fee_type'           => $feeType,
                'fee_amount'         => $feeAmount,
                'subject'            => $subject !== '' ? $subject : null,
                'capacity'           => $isOnline ? $capacity : null,
                'start_date'         => $startDate !== '' ? $startDate : null,
                'end_date'           => $endDate !== '' ? $endDate : null,
                'id'                 => $classId,
                'teacher_id'         => $teacherId,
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

                <label>Subject</label>
                <input name="subject" class="form-control" placeholder="optional"
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['subject'] ?? '') : ($class['subject'] ?? '')); ?>">

                <?php if ($isOnlineClass): ?>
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

                <label>Default Teacher</label>
                <select name="teacher_id" class="form-control">
                    <option value="">— No default teacher —</option>
                    <?php
                    $selectedTeacher = $_SERVER['REQUEST_METHOD'] === 'POST'
                        ? (int)($_POST['teacher_id'] ?? 0)
                        : (int)($class['teacher_id'] ?? 0);
                    foreach ($teachersList as $t):
                    ?>
                        <option value="<?php echo (int)$t['id']; ?>" <?php echo $selectedTeacher === (int)$t['id'] ? 'selected' : ''; ?>>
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
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['start_date'] ?? '') : ($class['start_date'] ?? '')); ?>">

                <label>End Date</label>
                <input type="date" name="end_date" class="form-control-lg"
                       value="<?php echo e($_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['end_date'] ?? '') : ($class['end_date'] ?? '')); ?>">
                <p class="muted-text">Leave the end date blank for an ongoing class.</p>

                <h3>Weekly Sessions</h3>

                <?php
                $renderSessions = $_SERVER['REQUEST_METHOD'] === 'POST'
                    ? array_map(fn($i) => [
                        'day_of_week' => $_POST['session_day_of_week'][$i] ?? '',
                        'start_time'  => $_POST['session_start_time'][$i] ?? '',
                        'end_time'    => $_POST['session_end_time'][$i] ?? '',
                      ], range(0, max(0, count($_POST['session_day_of_week'] ?? []) - 1)))
                    : $existingSessions;
                require __DIR__ . '/../../../includes/partials/class-session-rows.php';
                ?>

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

<script src="<?php echo BASE_URL; ?>/assets/js/class-form.js"></script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
