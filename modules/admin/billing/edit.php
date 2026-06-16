<?php
$pageTitle = 'Edit Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('edit', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo); // DDL — outside any transaction

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT
        scp.*,
        s.student_code,
        u.full_name AS student_name,
        c.class_name,
        c.class_code
    FROM student_class_payments scp
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON scp.class_id = c.id
    WHERE scp.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$payment = $stmt->fetch();

if (!$payment) {
    redirect('modules/admin/billing/index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $periodStart = $_POST['billing_period_start'] ?? '';
    $periodEnd = $_POST['billing_period_end'] ?? '';
    $dueDate = $_POST['due_date'] !== '' ? $_POST['due_date'] : null;
    $feeType = $_POST['fee_type'] ?? 'MONTHLY';
    $amountDue = $_POST['amount_due'] !== '' ? (float)$_POST['amount_due'] : 0.00;
    $remarks = trim($_POST['remarks'] ?? '');

    if ($periodStart === '' || $periodEnd === '') {
        $error = 'Billing period is required.';
    } elseif ($periodStart > $periodEnd) {
        $error = 'Billing period end must be after start date.';
    } elseif (!is_valid_fee_type($feeType)) {
        $error = 'Invalid fee type.';
    } elseif ($amountDue < 0) {
        $error = 'Amount due cannot be negative.';
    } elseif ((float)$payment['amount_paid'] > $amountDue) {
        $error = 'Amount due cannot be lower than amount already paid.';
    } else {
        $amountPaid = (float)$payment['amount_paid'];

        if ($payment['payment_status'] === 'WAIVED') {
            $newStatus = 'WAIVED';
        } elseif ($amountPaid <= 0) {
            $newStatus = 'UNPAID';
        } elseif ($amountPaid < $amountDue) {
            $newStatus = 'PARTIAL';
        } else {
            $newStatus = 'PAID';
        }

        try {
            $updateStmt = $pdo->prepare("
                UPDATE student_class_payments
                SET
                    billing_period_start = :billing_period_start,
                    billing_period_end = :billing_period_end,
                    fee_type = :fee_type,
                    amount_due = :amount_due,
                    payment_status = :payment_status,
                    due_date = :due_date,
                    remarks = :remarks
                WHERE id = :id
            ");

            $updateStmt->execute([
                'billing_period_start' => $periodStart,
                'billing_period_end' => $periodEnd,
                'fee_type' => $feeType,
                'amount_due' => $amountDue,
                'payment_status' => $newStatus,
                'due_date' => $dueDate,
                'remarks' => $remarks,
                'id' => $id
            ]);

            audit_log('UPDATE_BILLING', 'BILLING', 'Updated billing ID ' . $id . ' for ' . $payment['student_name'] . ' — amount due RM' . number_format($amountDue, 2) . ', status ' . $newStatus);

            redirect('modules/admin/billing/view.php?id=' . $id);
        } catch (PDOException $e) {
            $error = 'Failed to update billing. Duplicate billing period may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Billing</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <h2><?php echo e($payment['student_name']); ?></h2>

            <p>
                <strong>Student Code:</strong> <?php echo e($payment['student_code']); ?><br>
                <strong>Class:</strong> <?php echo e($payment['class_name']); ?> (<?php echo e($payment['class_code']); ?>)<br>
                <strong>Amount Paid:</strong> RM<?php echo number_format((float)$payment['amount_paid'], 2); ?>
            </p>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Billing Period Start *</label>
                <input type="date" name="billing_period_start" value="<?php echo e($payment['billing_period_start']); ?>" required
                       class="form-control">

                <label>Billing Period End *</label>
                <input type="date" name="billing_period_end" value="<?php echo e($payment['billing_period_end']); ?>" required
                       class="form-control">

                <label>Fee Type *</label>
                <select name="fee_type" required class="form-control">
                    <?php foreach (fee_type_options() as $ftValue => $ftLabel): ?>
                        <option value="<?php echo $ftValue; ?>" <?php echo $payment['fee_type'] === $ftValue ? 'selected' : ''; ?>>
                            <?php echo e($ftLabel); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Amount Due (RM) *</label>
                <input type="number" step="0.01" min="0" name="amount_due"
                       value="<?php echo e(number_format((float)$payment['amount_due'], 2, '.', '')); ?>"
                       required
                       class="form-control">

                <label>Due Date</label>
                <input type="date" name="due_date" value="<?php echo e($payment['due_date']); ?>"
                       class="form-control">

                <label>Remarks</label>
                <textarea name="remarks" rows="4" class="form-control-lg"><?php echo e($payment['remarks']); ?></textarea>

                <button type="submit" class="primary-btn">
                    Update Billing
                </button>

                <a href="view.php?id=<?php echo e($id); ?>" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>