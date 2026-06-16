<?php
$pageTitle = 'Edit Student';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('edit', 'module_students');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

function hasClassSessionConflict(PDO $pdo, array $classIds): string
{
    if (empty($classIds)) {
        return '';
    }

    $placeholders = implode(',', array_fill(0, count($classIds), '?'));

    $stmt = $pdo->prepare("
        SELECT 
            c.id AS class_id,
            c.class_name,
            cs.day_of_week,
            cs.start_time,
            cs.end_time
        FROM classes c
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.id IN ($placeholders)
          AND c.status = 'ACTIVE'
          AND cs.status = 'ACTIVE'
        ORDER BY 
            FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
            cs.start_time
    ");

    $stmt->execute($classIds);
    $sessions = $stmt->fetchAll();

    for ($i = 0; $i < count($sessions); $i++) {
        for ($j = $i + 1; $j < count($sessions); $j++) {
            $a = $sessions[$i];
            $b = $sessions[$j];

            if ((int)$a['class_id'] === (int)$b['class_id']) {
                continue;
            }

            if ($a['day_of_week'] === $b['day_of_week']) {
                if ($a['start_time'] < $b['end_time'] && $a['end_time'] > $b['start_time']) {
                    return $a['class_name'] . ' conflicts with ' . $b['class_name'] .
                        ' on ' . $a['day_of_week'] .
                        ' (' . substr($a['start_time'], 0, 5) . '-' . substr($a['end_time'], 0, 5) .
                        ' overlaps ' . substr($b['start_time'], 0, 5) . '-' . substr($b['end_time'], 0, 5) . ')';
                }
            }
        }
    }

    return '';
}

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT 
        s.*,
        u.full_name,
        u.email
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

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name ASC
")->fetchAll();

$classes = $pdo->query("
    SELECT 
        c.id,
        c.class_code,
        c.class_name,
        b.branch_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR ' | '
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.status = 'ACTIVE'
    GROUP BY c.id, c.class_code, c.class_name, b.branch_name
    ORDER BY b.branch_name, c.class_name
")->fetchAll();

$assignedBranchStmt = $pdo->prepare("
    SELECT branch_id
    FROM student_branches
    WHERE student_id = :student_id
");
$assignedBranchStmt->execute(['student_id' => $id]);
$assignedBranchIds = array_column($assignedBranchStmt->fetchAll(), 'branch_id');

$assignedClassStmt = $pdo->prepare("
    SELECT class_id
    FROM student_classes
    WHERE student_id = :student_id
");
$assignedClassStmt->execute(['student_id' => $id]);
$assignedClassIds = array_column($assignedClassStmt->fetchAll(), 'class_id');

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentCode = strtoupper(trim($_POST['student_code'] ?? ''));
    $enrollmentDate = $_POST['enrollment_date'] !== '' ? $_POST['enrollment_date'] : null;
    $status = $_POST['status'] ?? 'ACTIVE';
    $remarks = trim($_POST['remarks'] ?? '');
    $branchIds = $_POST['branch_ids'] ?? [];
    $classIds = $_POST['class_ids'] ?? [];

    if ($studentCode === '') {
        $error = 'Student code is required.';
    } elseif (empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } elseif (!empty($classIds)) {
        $conflict = hasClassSessionConflict($pdo, $classIds);

        if ($conflict !== '') {
            $error = 'Class schedule conflict: ' . $conflict;
        }
    }

    if ($error === '') {
        ensure_enrollment_history_table($pdo); // DDL — must run outside the transaction

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE students
                SET
                    student_code = :student_code,
                    enrollment_date = :enrollment_date,
                    status = :status,
                    remarks = :remarks
                WHERE id = :id
            ");

            $stmt->execute([
                'student_code' => $studentCode,
                'enrollment_date' => $enrollmentDate,
                'status' => $status,
                'remarks' => $remarks,
                'id' => $id
            ]);

            $deleteBranches = $pdo->prepare("
                DELETE FROM student_branches
                WHERE student_id = :student_id
            ");
            $deleteBranches->execute(['student_id' => $id]);

            $insertBranch = $pdo->prepare("
                INSERT INTO student_branches (student_id, branch_id)
                VALUES (:student_id, :branch_id)
            ");

            foreach ($branchIds as $branchId) {
                $insertBranch->execute([
                    'student_id' => $id,
                    'branch_id' => (int)$branchId
                ]);
            }

            // Enrollment changes are diffed (not wiped) so leave/rejoin history survives.
            $existingClassIds = array_map('intval', $assignedClassIds);
            $selectedClassIds = array_map('intval', $classIds);

            $classesToAdd    = array_diff($selectedClassIds, $existingClassIds);
            $classesToRemove = array_diff($existingClassIds, $selectedClassIds);

            $today = date('Y-m-d');

            $insertClass = $pdo->prepare("
                INSERT INTO student_classes (student_id, class_id)
                VALUES (:student_id, :class_id)
            ");
            $removeClass = $pdo->prepare("
                DELETE FROM student_classes
                WHERE student_id = :student_id AND class_id = :class_id
            ");

            foreach ($classesToAdd as $classId) {
                $insertClass->execute(['student_id' => $id, 'class_id' => $classId]);
                open_enrollment_period($pdo, (int)$id, (int)$classId, $today);
            }

            foreach ($classesToRemove as $classId) {
                $removeClass->execute(['student_id' => $id, 'class_id' => $classId]);
                close_enrollment_period($pdo, (int)$id, (int)$classId, $today);
            }

            $pdo->commit();

            audit_log('UPDATE_STUDENT', 'STUDENTS', 'Updated student ID ' . $id . ' (' . $student['full_name'] . ')');

            redirect('modules/admin/students/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update student. Student code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Student</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <p>
                Student Account:
                <strong><?php echo e($student['full_name']); ?></strong>
                (<?php echo e($student['email']); ?>)
            </p>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Student Code *</label>
                <input name="student_code" value="<?php echo e($student['student_code']); ?>" required
                       class="form-control">

                <label>Enrollment Date</label>
                <input type="date" name="enrollment_date" value="<?php echo e($student['enrollment_date']); ?>"
                       class="form-control">

                <label>Status</label>
                <select name="status" class="form-control">
                    <option value="ACTIVE" <?php echo $student['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $student['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label>Branches *</label>
                <div class="checkbox-group">
                    <?php foreach ($branches as $branch): ?>
                        <label class="checkbox-item">
                            <input
                                type="checkbox"
                                name="branch_ids[]"
                                value="<?php echo e($branch['id']); ?>"
                                <?php echo in_array($branch['id'], $assignedBranchIds) ? 'checked' : ''; ?>
                            >
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>

                <label>Classes</label>
                <div class="checkbox-group">
                    <?php foreach ($classes as $class): ?>
                        <label class="checkbox-item">
                            <input
                                type="checkbox"
                                name="class_ids[]"
                                value="<?php echo e($class['id']); ?>"
                                <?php echo in_array($class['id'], $assignedClassIds) ? 'checked' : ''; ?>
                            >
                            <strong><?php echo e($class['class_name']); ?></strong>
                            - <?php echo e($class['branch_name']); ?>
                            <br>
                            <small class="checkbox-hint">
                                <?php echo e($class['session_summary'] ?: 'No active sessions'); ?>
                            </small>
                        </label>
                    <?php endforeach; ?>
                </div>

                <label>Remarks</label>
                <textarea name="remarks" rows="4" class="form-control-lg"><?php echo e($student['remarks']); ?></textarea>

                <button type="submit" class="primary-btn">
                    Update Student
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>