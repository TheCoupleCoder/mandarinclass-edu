<?php
$pageTitle = 'Generate Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';
$success = '';

$classes = $pdo->query("
    SELECT 
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.status = 'ACTIVE'
    ORDER BY b.branch_name, c.class_name
")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $classId = (int)($_POST['class_id'] ?? 0);
    $periodStart = $_POST['billing_period_start'] ?? '';
    $periodEnd = $_POST['billing_period_end'] ?? '';
    $dueDate = $_POST['due_date'] !== '' ? $_POST['due_date'] : null;

    if ($classId <= 0 || $periodStart === '' || $periodEnd === '') {
        $error = 'Please select class and billing period.';
    } elseif ($periodStart > $periodEnd) {
        $error = 'Billing period end must be after start date.';
    } else {
        $classStmt = $pdo->prepare("SELECT * FROM classes WHERE id = :id LIMIT 1");
        $classStmt->execute(['id' => $classId]);
        $class = $classStmt->fetch();

        if (!$class) {
            $error = 'Class not found.';
        } else {
            $studentStmt = $pdo->prepare("
                SELECT 
                    s.id AS student_id
                FROM student_classes sc
                INNER JOIN students s ON sc.student_id = s.id
                WHERE sc.class_id = :class_id
            ");
            $studentStmt->execute(['class_id' => $classId]);
            $students = $studentStmt->fetchAll();

            if (empty($students)) {
                $error = 'No students enrolled in this class.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $insertStmt = $pdo->prepare("
                        INSERT INTO student_class_payments (
                            student_id,
                            class_id,
                            billing_period_start,
                            billing_period_end,
                            fee_type,
                            amount_due,
                            amount_paid,
                            payment_status,
                            due_date
                        ) VALUES (
                            :student_id,
                            :class_id,
                            :billing_period_start,
                            :billing_period_end,
                            :fee_type,
                            :amount_due,
                            0.00,
                            'UNPAID',
                            :due_date
                        )
                    ");

                    $createdCount = 0;

                    foreach ($students as $student) {
                        $existsStmt = $pdo->prepare("
                            SELECT id
                            FROM student_class_payments
                            WHERE student_id = :student_id
                              AND class_id = :class_id
                              AND billing_period_start = :billing_period_start
                              AND billing_period_end = :billing_period_end
                            LIMIT 1
                        ");

                        $existsStmt->execute([
                            'student_id' => $student['student_id'],
                            'class_id' => $classId,
                            'billing_period_start' => $periodStart,
                            'billing_period_end' => $periodEnd
                        ]);

                        if ($existsStmt->fetch()) {
                            continue;
                        }

                        $insertStmt->execute([
                            'student_id' => $student['student_id'],
                            'class_id' => $classId,
                            'billing_period_start' => $periodStart,
                            'billing_period_end' => $periodEnd,
                            'fee_type' => $class['fee_type'],
                            'amount_due' => $class['fee_amount'],
                            'due_date' => $dueDate
                        ]);

                        $createdCount++;
                    }

                    $pdo->commit();

                    $success = 'Billing generated successfully. Records created: ' . $createdCount;
                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $error = 'Failed to generate billing.';
                }
            }
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Generate Billing</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-success"><?php echo e($success); ?></div>
            <?php endif; ?>

            <form method="post">
                <label>Class *</label>
                <select name="class_id" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="">-- Select Class --</option>
                    <?php foreach ($classes as $class): ?>
                        <option value="<?php echo e($class['id']); ?>">
                            <?php echo e($class['branch_name']); ?> -
                            <?php echo e($class['class_name']); ?>
                            (<?php echo e($class['fee_type']); ?> RM<?php echo number_format((float)$class['fee_amount'], 2); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Billing Period Start *</label>
                <input type="date" name="billing_period_start" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Billing Period End *</label>
                <input type="date" name="billing_period_end" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Due Date</label>
                <input type="date" name="due_date"
                       style="width:100%;padding:10px;margin-bottom:20px;">

                <button type="submit" class="primary-btn">
                    Generate Billing
                </button>

                <a href="index.php" style="margin-left:10px;">Back</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>