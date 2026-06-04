<?php
$pageTitle = 'Add Teacher';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';

$userStmt = $pdo->query("
    SELECT id, full_name, email
    FROM users
    WHERE role = 'TEACHER'
      AND status = 'ACTIVE'
      AND id NOT IN (SELECT user_id FROM teachers)
    ORDER BY full_name ASC
");
$teacherUsers = $userStmt->fetchAll();

$branchStmt = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name ASC
");
$branches = $branchStmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $employeeCode = strtoupper(trim($_POST['employee_code'] ?? ''));
    $biography = trim($_POST['biography'] ?? '');
    $qualifications = trim($_POST['qualifications'] ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $specialization = trim($_POST['specialization'] ?? '');
    $hourlyRate = $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null;
    $joinDate = $_POST['join_date'] !== '' ? $_POST['join_date'] : null;
    $branchIds = $_POST['branch_ids'] ?? [];

    if ($userId <= 0 || $employeeCode === '') {
        $error = 'Please select teacher user and enter employee code.';
    } elseif (empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                INSERT INTO teachers (
                    user_id,
                    employee_code,
                    biography,
                    qualifications,
                    years_of_experience,
                    specialization,
                    hourly_rate,
                    join_date,
                    status
                ) VALUES (
                    :user_id,
                    :employee_code,
                    :biography,
                    :qualifications,
                    :years_of_experience,
                    :specialization,
                    :hourly_rate,
                    :join_date,
                    'ACTIVE'
                )
            ");

            $stmt->execute([
                'user_id' => $userId,
                'employee_code' => $employeeCode,
                'biography' => $biography,
                'qualifications' => $qualifications,
                'years_of_experience' => $yearsOfExperience,
                'specialization' => $specialization,
                'hourly_rate' => $hourlyRate,
                'join_date' => $joinDate
            ]);

            $teacherId = $pdo->lastInsertId();

            $branchInsert = $pdo->prepare("
                INSERT INTO teacher_branches (teacher_id, branch_id)
                VALUES (:teacher_id, :branch_id)
            ");

            foreach ($branchIds as $branchId) {
                $branchInsert->execute([
                    'teacher_id' => $teacherId,
                    'branch_id' => (int)$branchId
                ]);
            }

            $pdo->commit();

            redirect('modules/admin/teachers/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to create teacher. Employee code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add Teacher</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <?php if (empty($teacherUsers)): ?>
                <div class="alert-warning">
                    No available teacher user found. Please create a user with role TEACHER first.
                </div>
            <?php endif; ?>

            <form method="post">
                <label>Teacher User *</label>
                <select name="user_id" required class="form-control js-searchable">
                    <option value="">-- Select Teacher User --</option>
                    <?php foreach ($teacherUsers as $user): ?>
                        <option value="<?php echo e($user['id']); ?>">
                            <?php echo e($user['full_name']); ?> (<?php echo e($user['email']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Employee Code *</label>
                <input name="employee_code" required placeholder="e.g. T001"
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

                <label>Specialization</label>
                <input name="specialization" placeholder="e.g. IGCSE Mandarin, Adult Mandarin"
                       class="form-control">

                <label>Years of Experience</label>
                <input type="number" name="years_of_experience" min="0" value="0"
                       class="form-control">

                <label>Hourly Rate</label>
                <input type="number" step="0.01" name="hourly_rate"
                       class="form-control">

                <label>Join Date</label>
                <input type="date" name="join_date"
                       class="form-control">

                <label>Qualifications</label>
                <textarea name="qualifications" rows="4"
                          class="form-control"></textarea>

                <label>Biography</label>
                <textarea name="biography" rows="5"
                          class="form-control-lg"></textarea>

                <button type="submit" class="primary-btn">
                    Save Teacher
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>