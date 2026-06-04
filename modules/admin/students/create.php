<?php
$pageTitle = 'Add Student';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';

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

$userStmt = $pdo->query("
    SELECT id, full_name, email
    FROM users
    WHERE role = 'STUDENT'
      AND status = 'ACTIVE'
      AND id NOT IN (SELECT user_id FROM students)
    ORDER BY full_name ASC
");
$studentUsers = $userStmt->fetchAll();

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $studentCode = strtoupper(trim($_POST['student_code'] ?? ''));
    $enrollmentDate = $_POST['enrollment_date'] !== '' ? $_POST['enrollment_date'] : null;
    $remarks = trim($_POST['remarks'] ?? '');
    $branchIds = $_POST['branch_ids'] ?? [];
    $classIds = $_POST['class_ids'] ?? [];

    if ($userId <= 0 || $studentCode === '') {
        $error = 'Please select student user and enter student code.';
    } elseif (empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } elseif (!empty($classIds)) {
        $conflict = hasClassSessionConflict($pdo, $classIds);

        if ($conflict !== '') {
            $error = 'Class schedule conflict: ' . $conflict;
        }
    }

    if ($error === '') {
        if (!empty($classIds)) {
            ensure_enrollment_history_table($pdo); // DDL — must run outside the transaction
        }

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO students (
                    user_id,
                    student_code,
                    enrollment_date,
                    remarks,
                    status
                ) VALUES (
                    :user_id,
                    :student_code,
                    :enrollment_date,
                    :remarks,
                    'ACTIVE'
                )
            ");

            $stmt->execute([
                'user_id' => $userId,
                'student_code' => $studentCode,
                'enrollment_date' => $enrollmentDate,
                'remarks' => $remarks
            ]);

            $studentId = $pdo->lastInsertId();

            $branchInsert = $pdo->prepare("
                INSERT INTO student_branches (student_id, branch_id)
                VALUES (:student_id, :branch_id)
            ");

            foreach ($branchIds as $branchId) {
                $branchInsert->execute([
                    'student_id' => $studentId,
                    'branch_id' => (int)$branchId
                ]);
            }

            if (!empty($classIds)) {
                $classInsert = $pdo->prepare("
                    INSERT INTO student_classes (student_id, class_id)
                    VALUES (:student_id, :class_id)
                ");

                $enrollStart = $enrollmentDate ?: date('Y-m-d');

                foreach ($classIds as $classId) {
                    $classInsert->execute([
                        'student_id' => $studentId,
                        'class_id' => (int)$classId
                    ]);

                    open_enrollment_period($pdo, (int)$studentId, (int)$classId, $enrollStart);
                }
            }

            $pdo->commit();

            redirect('modules/admin/students/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to create student. Student code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add Student</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <?php if (empty($studentUsers)): ?>
                <div class="alert-warning">
                    No available student user found. Please create a user with role STUDENT first.
                </div>
            <?php endif; ?>

            <form method="post">
                <label>Student User *</label>
                <select name="user_id" required class="form-control js-searchable">
                    <option value="">-- Select Student User --</option>
                    <?php foreach ($studentUsers as $user): ?>
                        <option value="<?php echo e($user['id']); ?>">
                            <?php echo e($user['full_name']); ?> (<?php echo e($user['email']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Student Code *</label>
                <input name="student_code" required placeholder="e.g. S001"
                       class="form-control">

                <label>Enrollment Date</label>
                <input type="date" name="enrollment_date"
                       class="form-control">

                <label>Branches *</label>
                <div class="checkbox-group">
                    <?php foreach ($branches as $branch): ?>
                        <label class="checkbox-item">
                            <input type="checkbox" name="branch_ids[]" value="<?php echo e($branch['id']); ?>">
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>

                <label>Classes</label>
                <div class="checkbox-group">
                    <?php foreach ($classes as $class): ?>
                        <label class="checkbox-item">
                            <input type="checkbox" name="class_ids[]" value="<?php echo e($class['id']); ?>">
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
                <textarea name="remarks" rows="4" class="form-control-lg"></textarea>

                <button type="submit" class="primary-btn">
                    Save Student
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>