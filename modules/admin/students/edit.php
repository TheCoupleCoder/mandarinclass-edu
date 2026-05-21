<?php
$pageTitle = 'Edit Student';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

function hasClassConflict(array $selectedClasses): string
{
    for ($i = 0; $i < count($selectedClasses); $i++) {
        for ($j = $i + 1; $j < count($selectedClasses); $j++) {
            $a = $selectedClasses[$i];
            $b = $selectedClasses[$j];

            if ($a['day_of_week'] === $b['day_of_week']) {
                if ($a['start_time'] < $b['end_time'] && $a['end_time'] > $b['start_time']) {
                    return $a['class_name'] . ' conflicts with ' . $b['class_name'];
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
        c.day_of_week,
        c.start_time,
        c.end_time,
        b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.status = 'ACTIVE'
    ORDER BY b.branch_name, c.day_of_week, c.start_time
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
        $placeholders = implode(',', array_fill(0, count($classIds), '?'));
        $stmt = $pdo->prepare("SELECT * FROM classes WHERE id IN ($placeholders)");
        $stmt->execute($classIds);
        $selectedClasses = $stmt->fetchAll();

        $conflict = hasClassConflict($selectedClasses);

        if ($conflict !== '') {
            $error = 'Class schedule conflict: ' . $conflict;
        }
    }

    if ($error === '') {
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

            $deleteClasses = $pdo->prepare("
                DELETE FROM student_classes
                WHERE student_id = :student_id
            ");
            $deleteClasses->execute(['student_id' => $id]);

            if (!empty($classIds)) {
                $insertClass = $pdo->prepare("
                    INSERT INTO student_classes (student_id, class_id)
                    VALUES (:student_id, :class_id)
                ");

                foreach ($classIds as $classId) {
                    $insertClass->execute([
                        'student_id' => $id,
                        'class_id' => (int)$classId
                    ]);
                }
            }

            $pdo->commit();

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
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <p>
                Student Account:
                <strong><?php echo e($student['full_name']); ?></strong>
                (<?php echo e($student['email']); ?>)
            </p>

            <form method="post">
                <label>Student Code *</label>
                <input name="student_code" value="<?php echo e($student['student_code']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Enrollment Date</label>
                <input type="date" name="enrollment_date" value="<?php echo e($student['enrollment_date']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Status</label>
                <select name="status" style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="ACTIVE" <?php echo $student['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $student['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label>Branches *</label>
                <div style="margin-bottom:18px;">
                    <?php foreach ($branches as $branch): ?>
                        <label style="display:block;margin-bottom:8px;">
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
                <div style="margin-bottom:18px;">
                    <?php foreach ($classes as $class): ?>
                        <label style="display:block;margin-bottom:8px;">
                            <input
                                type="checkbox"
                                name="class_ids[]"
                                value="<?php echo e($class['id']); ?>"
                                <?php echo in_array($class['id'], $assignedClassIds) ? 'checked' : ''; ?>
                            >
                            <?php echo e($class['class_name']); ?>
                            - <?php echo e($class['branch_name']); ?>
                            - <?php echo e($class['day_of_week']); ?>
                            <?php echo e(substr($class['start_time'], 0, 5)); ?>
                            -
                            <?php echo e(substr($class['end_time'], 0, 5)); ?>
                        </label>
                    <?php endforeach; ?>
                </div>

                <label>Remarks</label>
                <textarea name="remarks" rows="4" style="width:100%;padding:10px;margin-bottom:20px;"><?php echo e($student['remarks']); ?></textarea>

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Update Student
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>