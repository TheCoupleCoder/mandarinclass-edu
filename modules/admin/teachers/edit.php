<?php
$pageTitle = 'Edit Teacher';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT t.*, u.full_name, u.email
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$teacher = $stmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

$branchStmt = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name ASC
");
$branches = $branchStmt->fetchAll();

$assignedStmt = $pdo->prepare("
    SELECT branch_id
    FROM teacher_branches
    WHERE teacher_id = :teacher_id
");
$assignedStmt->execute(['teacher_id' => $id]);
$assignedBranchIds = array_column($assignedStmt->fetchAll(), 'branch_id');

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $employeeCode = strtoupper(trim($_POST['employee_code'] ?? ''));
    $biography = trim($_POST['biography'] ?? '');
    $qualifications = trim($_POST['qualifications'] ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $specialization = trim($_POST['specialization'] ?? '');
    $hourlyRate = $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null;
    $joinDate = $_POST['join_date'] !== '' ? $_POST['join_date'] : null;
    $status = $_POST['status'] ?? 'ACTIVE';
    $branchIds = $_POST['branch_ids'] ?? [];

    if ($employeeCode === '') {
        $error = 'Employee code is required.';
    } elseif (empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } else {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                UPDATE teachers
                SET
                    employee_code = :employee_code,
                    biography = :biography,
                    qualifications = :qualifications,
                    years_of_experience = :years_of_experience,
                    specialization = :specialization,
                    hourly_rate = :hourly_rate,
                    join_date = :join_date,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                'employee_code' => $employeeCode,
                'biography' => $biography,
                'qualifications' => $qualifications,
                'years_of_experience' => $yearsOfExperience,
                'specialization' => $specialization,
                'hourly_rate' => $hourlyRate,
                'join_date' => $joinDate,
                'status' => $status,
                'id' => $id
            ]);

            $deleteStmt = $pdo->prepare("
                DELETE FROM teacher_branches
                WHERE teacher_id = :teacher_id
            ");
            $deleteStmt->execute(['teacher_id' => $id]);

            $insertStmt = $pdo->prepare("
                INSERT INTO teacher_branches (teacher_id, branch_id)
                VALUES (:teacher_id, :branch_id)
            ");

            foreach ($branchIds as $branchId) {
                $insertStmt->execute([
                    'teacher_id' => $id,
                    'branch_id' => (int)$branchId
                ]);
            }

            $pdo->commit();

            redirect('modules/admin/teachers/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update teacher.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Teacher</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <p>
                Teacher Account:
                <strong><?php echo e($teacher['full_name']); ?></strong>
                (<?php echo e($teacher['email']); ?>)
            </p>

            <form method="post">
                <label>Employee Code *</label>
                <input name="employee_code" value="<?php echo e($teacher['employee_code']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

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

                <label>Specialization</label>
                <input name="specialization" value="<?php echo e($teacher['specialization']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Years of Experience</label>
                <input type="number" name="years_of_experience" min="0"
                       value="<?php echo e($teacher['years_of_experience']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Hourly Rate</label>
                <input type="number" step="0.01" name="hourly_rate"
                       value="<?php echo e($teacher['hourly_rate']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Join Date</label>
                <input type="date" name="join_date" value="<?php echo e($teacher['join_date']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Status</label>
                <select name="status" style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="ACTIVE" <?php echo $teacher['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $teacher['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label>Qualifications</label>
                <textarea name="qualifications" rows="4"
                          style="width:100%;padding:10px;margin-bottom:12px;"><?php echo e($teacher['qualifications']); ?></textarea>

                <label>Biography</label>
                <textarea name="biography" rows="5"
                          style="width:100%;padding:10px;margin-bottom:20px;"><?php echo e($teacher['biography']); ?></textarea>

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Update Teacher
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>