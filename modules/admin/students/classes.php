<?php
$pageTitle = 'Manage Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('edit', 'module_students');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_enrollment_history_table($pdo); // DDL — outside any transaction

$id = (int)($_GET['student_id'] ?? $_POST['student_id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name, u.email
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$student = $stmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

// The student's assigned branches scope which classes can be enrolled.
$brStmt = $pdo->prepare("
    SELECT b.id, b.branch_name
    FROM student_branches sb
    INNER JOIN branches b ON sb.branch_id = b.id AND b.status = 'ACTIVE'
    WHERE sb.student_id = :sid
    ORDER BY b.branch_name
");
$brStmt->execute(['sid' => $id]);
$studentBranches  = $brStmt->fetchAll();
$studentBranchIds = array_map(fn($b) => (int)$b['id'], $studentBranches);

// Currently enrolled class IDs (for conflict checks).
$enrStmt = $pdo->prepare("SELECT class_id FROM student_classes WHERE student_id = :sid");
$enrStmt->execute(['sid' => $id]);
$enrolledIds = array_map('intval', array_column($enrStmt->fetchAll(), 'class_id'));

$redirectBase = 'modules/admin/students/classes.php?student_id=' . $id;
$branchVal    = (int)($_GET['branch'] ?? $_POST['branch'] ?? 0); // carry filter across POST redirects
$branchParam  = $branchVal > 0 ? '&branch=' . $branchVal : '';

// ── Enrol / Drop actions (POST, then redirect — avoids resubmit on refresh) ───
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $classId = (int)($_POST['class_id'] ?? 0);
    $today   = date('Y-m-d');

    if ($classId <= 0) {
        redirect($redirectBase . $branchParam . '&err=' . rawurlencode('No class specified.'));
    }

    if ($action === 'enroll') {
        // The class must be active and in one of the student's branches.
        $valid = false;
        if (!empty($studentBranchIds)) {
            $ph = implode(',', array_fill(0, count($studentBranchIds), '?'));
            $vs = $pdo->prepare("SELECT 1 FROM classes WHERE id = ? AND status = 'ACTIVE' AND branch_id IN ($ph) LIMIT 1");
            $vs->execute(array_merge([$classId], $studentBranchIds));
            $valid = (bool)$vs->fetchColumn();
        }
        if (!$valid) {
            redirect($redirectBase . $branchParam . '&err=' . rawurlencode('That class is not available for this student.'));
        }
        if (in_array($classId, $enrolledIds, true)) {
            redirect($redirectBase . $branchParam . '&msg=already');
        }
        // Don't allow a clashing timetable.
        $conflict = hasClassSessionConflict($pdo, array_merge($enrolledIds, [$classId]));
        if ($conflict !== '') {
            redirect($redirectBase . $branchParam . '&err=' . rawurlencode('Schedule conflict: ' . $conflict));
        }
        try {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)")
                ->execute(['s' => $id, 'c' => $classId]);
            open_enrollment_period($pdo, $id, $classId, app_today('Y-m-d H:i:s'));
            $pdo->commit();
            audit_log('ENROLL_STUDENT', 'STUDENTS', "Enrolled student ID $id into class ID $classId");
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            redirect($redirectBase . $branchParam . '&err=' . rawurlencode('Could not enrol — please try again.'));
        }
        redirect($redirectBase . $branchParam . '&msg=enrolled');
    }

    if ($action === 'drop') {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM student_classes WHERE student_id = :s AND class_id = :c")
                ->execute(['s' => $id, 'c' => $classId]);
            close_enrollment_period($pdo, $id, $classId, app_today('Y-m-d H:i:s'));
            $pdo->commit();
            audit_log('UNENROLL_STUDENT', 'STUDENTS', "Dropped student ID $id from class ID $classId");
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            redirect($redirectBase . $branchParam . '&err=' . rawurlencode('Could not drop — please try again.'));
        }
        redirect($redirectBase . $branchParam . '&msg=dropped');
    }

    redirect($redirectBase . $branchParam);
}

// ── Display data ──────────────────────────────────────────────────────────────
$branchFilter = (int)($_GET['branch'] ?? 0);
if ($branchFilter > 0 && !in_array($branchFilter, $studentBranchIds, true)) {
    $branchFilter = 0; // ignore a branch the student isn't in
}

$scheduleExpr = "GROUP_CONCAT(
    CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
    ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    SEPARATOR ' | '
) AS session_summary";

$enrStmt2 = $pdo->prepare("
    SELECT c.id, c.class_code, c.class_name, b.branch_name, $scheduleExpr
    FROM student_classes scx
    INNER JOIN classes  c ON scx.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE scx.student_id = :sid
    GROUP BY c.id, c.class_code, c.class_name, b.branch_name
    ORDER BY b.branch_name, c.class_name
");
$enrStmt2->execute(['sid' => $id]);
$enrolledClasses = $enrStmt2->fetchAll();

$available = [];
if (!empty($studentBranchIds)) {
    $ph     = implode(',', array_fill(0, count($studentBranchIds), '?'));
    $params = $studentBranchIds;
    $branchCond = '';
    if ($branchFilter > 0) {
        $branchCond = ' AND c.branch_id = ? ';
    }
    $availSql = "
        SELECT c.id, c.class_code, c.class_name, b.branch_name, $scheduleExpr
        FROM classes  c
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
        WHERE c.status = 'ACTIVE'
          AND c.branch_id IN ($ph)
          $branchCond
          AND c.id NOT IN (SELECT class_id FROM student_classes WHERE student_id = ?)
        GROUP BY c.id, c.class_code, c.class_name, b.branch_name
        ORDER BY b.branch_name, c.class_name
    ";
    if ($branchFilter > 0) { $params[] = $branchFilter; }
    $params[] = $id;
    $availStmt = $pdo->prepare($availSql);
    $availStmt->execute($params);
    $available = $availStmt->fetchAll();
}

$flashMsg = $_GET['msg'] ?? '';
$flashErr = isset($_GET['err']) ? (string)$_GET['err'] : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Manage Classes</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/students/edit.php?id=<?php echo e($id); ?>">← Back to student</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($flashErr !== ''): ?>
            <div class="alert-error" style="margin-bottom:20px;"><?php echo e($flashErr); ?></div>
        <?php endif; ?>
        <?php if ($flashMsg !== ''): ?>
            <?php
            $flashText = [
                'enrolled' => 'Student enrolled in the class.',
                'dropped'  => 'Student dropped from the class.',
                'already'  => 'The student is already enrolled in that class.',
            ][$flashMsg] ?? '';
            ?>
            <?php if ($flashText !== ''): ?>
                <div class="alert-success" style="margin-bottom:20px;"><?php echo e($flashText); ?></div>
            <?php endif; ?>
        <?php endif; ?>

        <div class="content-card">
            <h2 style="margin-top:0;">Classes for <?php echo e($student['full_name']); ?></h2>
            <p class="muted-text" style="margin:0;">
                <?php echo e($student['student_code']); ?> · <?php echo e($student['email']); ?>
            </p>
            <?php if (empty($studentBranches)): ?>
                <p class="alert-notice" style="margin-top:14px;">
                    This student isn't assigned to any branch yet, so there are no classes to enrol in.
                    Assign a branch in <a href="edit.php?id=<?php echo e($id); ?>">Edit student</a> first.
                </p>
            <?php endif; ?>
        </div>

        <!-- Currently enrolled -->
        <div class="content-card">
            <h2>Currently enrolled (<?php echo count($enrolledClasses); ?>)</h2>
            <p class="muted-text">Classes this student is in now.</p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Schedule</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($enrolledClasses)): ?>
                        <tr><td data-label="" colspan="4">Not enrolled in any class yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($enrolledClasses as $c): ?>
                        <tr>
                            <td data-label="Class">
                                <strong><?php echo e($c['class_name']); ?></strong><br>
                                <small><?php echo e($c['class_code']); ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($c['branch_name']); ?></td>
                            <td data-label="Schedule"><?php echo e($c['session_summary'] ?: 'No active sessions'); ?></td>
                            <td data-label="" class="no-wrap">
                                <form method="post" style="margin:0;"
                                      onsubmit="return confirm('Drop <?php echo e(addslashes($c['class_name'])); ?> for this student? Their enrolment period will be closed.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="student_id" value="<?php echo e($id); ?>">
                                    <input type="hidden" name="class_id" value="<?php echo e($c['id']); ?>">
                                    <input type="hidden" name="action" value="drop">
                                    <input type="hidden" name="branch" value="<?php echo e($branchFilter); ?>">
                                    <button type="submit" class="btn-link action-danger">Drop</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Available to enrol -->
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2 style="margin:0;">Available to enrol (<?php echo count($available); ?>)</h2>
                    <p class="muted-text" style="margin:4px 0 0;">Active classes in this student's branch(es) that they're not in yet.</p>
                </div>
                <?php if (count($studentBranches) > 1): ?>
                <form method="get" style="margin:0;">
                    <input type="hidden" name="student_id" value="<?php echo e($id); ?>">
                    <select name="branch" class="filter-input" style="height:40px;" onchange="this.form.submit()">
                        <option value="0">All my branches</option>
                        <?php foreach ($studentBranches as $b): ?>
                            <option value="<?php echo e($b['id']); ?>" <?php echo $branchFilter === (int)$b['id'] ? 'selected' : ''; ?>>
                                <?php echo e($b['branch_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php endif; ?>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Schedule</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($available)): ?>
                        <tr><td data-label="" colspan="4">No classes available to enrol<?php echo $branchFilter > 0 ? ' in this branch' : ''; ?>.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($available as $c): ?>
                        <tr>
                            <td data-label="Class">
                                <strong><?php echo e($c['class_name']); ?></strong><br>
                                <small><?php echo e($c['class_code']); ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($c['branch_name']); ?></td>
                            <td data-label="Schedule"><?php echo e($c['session_summary'] ?: 'No active sessions'); ?></td>
                            <td data-label="" class="no-wrap">
                                <form method="post" style="margin:0;">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="student_id" value="<?php echo e($id); ?>">
                                    <input type="hidden" name="class_id" value="<?php echo e($c['id']); ?>">
                                    <input type="hidden" name="action" value="enroll">
                                    <input type="hidden" name="branch" value="<?php echo e($branchFilter); ?>">
                                    <button type="submit" class="primary-btn" style="padding:6px 14px;">Enrol</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div><!-- /.page-content -->

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
