<?php
$pageTitle = 'Edit Class';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM classes WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$class = $stmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

$error = '';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $classCode = strtoupper(trim($_POST['class_code'] ?? ''));
    $className = trim($_POST['class_name'] ?? '');
    $branchId = (int)($_POST['branch_id'] ?? 0);
    $teacherId = $_POST['teacher_id'] !== '' ? (int)$_POST['teacher_id'] : null;
    $dayOfWeek = $_POST['day_of_week'] ?? '';
    $startTime = $_POST['start_time'] ?? '';
    $endTime = $_POST['end_time'] ?? '';
    $feeType = $_POST['fee_type'] ?? 'MONTHLY';
    $feeAmount = $_POST['fee_amount'] !== '' ? (float)$_POST['fee_amount'] : 0.00;
    $status = $_POST['status'] ?? 'ACTIVE';

    if ($classCode === '' || $className === '' || $branchId <= 0 || $dayOfWeek === '' || $startTime === '' || $endTime === '') {
        $error = 'Please fill in all required fields.';
    } elseif ($startTime >= $endTime) {
        $error = 'End time must be later than start time.';
    } elseif (!in_array($feeType, ['DAILY', 'WEEKLY', 'MONTHLY'])) {
        $error = 'Invalid fee type.';
    } elseif ($feeAmount < 0) {
        $error = 'Fee amount cannot be negative.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE classes
                SET
                    class_code = :class_code,
                    class_name = :class_name,
                    branch_id = :branch_id,
                    teacher_id = :teacher_id,
                    day_of_week = :day_of_week,
                    start_time = :start_time,
                    end_time = :end_time,
                    fee_type = :fee_type,
                    fee_amount = :fee_amount,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                'class_code' => $classCode,
                'class_name' => $className,
                'branch_id' => $branchId,
                'teacher_id' => $teacherId,
                'day_of_week' => $dayOfWeek,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'fee_type' => $feeType,
                'fee_amount' => $feeAmount,
                'status' => $status,
                'id' => $id
            ]);

            redirect('modules/admin/classes/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to update class. Class code may already exist.';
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
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <h3>Class Information</h3>

                <label>Class Code *</label>
                <input name="class_code" value="<?php echo e($class['class_code']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Class Name *</label>
                <input name="class_name" value="<?php echo e($class['class_name']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Branch *</label>
                <select name="branch_id" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php foreach ($branches as $branch): ?>
                        <option value="<?php echo e($branch['id']); ?>" <?php echo $class['branch_id'] == $branch['id'] ? 'selected' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Teacher</label>
                <select name="teacher_id" style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="">-- No Teacher Assigned --</option>
                    <?php foreach ($teachers as $teacher): ?>
                        <option value="<?php echo e($teacher['id']); ?>" <?php echo $class['teacher_id'] == $teacher['id'] ? 'selected' : ''; ?>>
                            <?php echo e($teacher['full_name']); ?> (<?php echo e($teacher['employee_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>Schedule</h3>

                <label>Day of Week *</label>
                <select name="day_of_week" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php foreach (['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'] as $day): ?>
                        <option value="<?php echo $day; ?>" <?php echo $class['day_of_week'] === $day ? 'selected' : ''; ?>>
                            <?php echo $day; ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Start Time *</label>
                <input type="time" name="start_time" value="<?php echo e(substr($class['start_time'], 0, 5)); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>End Time *</label>
                <input type="time" name="end_time" value="<?php echo e(substr($class['end_time'], 0, 5)); ?>" required
                       style="width:100%;padding:10px;margin-bottom:20px;">

                <h3>Tuition Fee</h3>

                <label>Fee Type *</label>
                <select name="fee_type" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="DAILY" <?php echo $class['fee_type'] === 'DAILY' ? 'selected' : ''; ?>>Daily</option>
                    <option value="WEEKLY" <?php echo $class['fee_type'] === 'WEEKLY' ? 'selected' : ''; ?>>Weekly</option>
                    <option value="MONTHLY" <?php echo $class['fee_type'] === 'MONTHLY' ? 'selected' : ''; ?>>Monthly</option>
                </select>

                <label>Fee Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="fee_amount"
                       value="<?php echo e(number_format((float)$class['fee_amount'], 2, '.', '')); ?>"
                       required
                       style="width:100%;padding:10px;margin-bottom:20px;">

                <label>Status</label>
                <select name="status" style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="ACTIVE" <?php echo $class['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $class['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Update Class
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>