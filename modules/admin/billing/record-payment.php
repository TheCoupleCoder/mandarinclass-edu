<?php
$pageTitle = 'Record Payment';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT 
        scp.*,
        s.student_code,
        u.full_name AS student_name,
        c.class_name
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
    $paymentDate = $_POST['payment_date'] ?? date('Y-m-d');
    $amount = $_POST['amount'] !== '' ? (float)$_POST['amount'] : 0;
    $paymentMethod = $_POST['payment_method'] ?? 'CASH';
    $referenceNo = trim($_POST['reference_no'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');

    if ($amount <= 0) {
        $error = 'Payment amount must be greater than 0.';
    } else {
        try {
            $pdo->beginTransaction();

            $insertStmt = $pdo->prepare("
                INSERT INTO payment_transactions (
                    student_class_payment_id,
                    payment_date,
                    amount,
                    payment_method,
                    reference_no,
                    remarks
                ) VALUES (
                    :student_class_payment_id,
                    :payment_date,
                    :amount,
                    :payment_method,
                    :reference_no,
                    :remarks
                )
            ");

            $insertStmt->execute([
                'student_class_payment_id' => $id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'reference_no' => $referenceNo,
                'remarks' => $remarks
            ]);

            $newPaidAmount = (float)$payment['amount_paid'] + $amount;
            $amountDue = (float)$payment['amount_due'];

            if ($newPaidAmount <= 0) {
                $newStatus = 'UNPAID';
            } elseif ($newPaidAmount < $amountDue) {
                $newStatus = 'PARTIAL';
            } else {
                $newStatus = 'PAID';
            }

            $updateStmt = $pdo->prepare("
                UPDATE student_class_payments
                SET amount_paid = :amount_paid,
                    payment_status = :payment_status
                WHERE id = :id
            ");

            $updateStmt->execute([
                'amount_paid' => $newPaidAmount,
                'payment_status' => $newStatus,
                'id' => $id
            ]);

            $pdo->commit();

            audit_log(
                'RECORD_PAYMENT',
                'BILLING',
                'Recorded payment RM' . number_format($amount, 2) . ' for billing ID ' . $id
            );

            redirect('modules/admin/billing/view.php?id=' . $id);
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to record payment.';
        }
    }
}

$balance = (float)$payment['amount_due'] - (float)$payment['amount_paid'];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Record Payment</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <h2><?php echo e($payment['student_name']); ?></h2>
            <p><strong>Class:</strong> <?php echo e($payment['class_name']); ?></p>
            <p><strong>Amount Due:</strong> RM<?php echo number_format((float)$payment['amount_due'], 2); ?></p>
            <p><strong>Amount Paid:</strong> RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></p>
            <p><strong>Balance:</strong> RM<?php echo number_format($balance, 2); ?></p>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Payment Date *</label>
                <input type="date" name="payment_date" value="<?php echo date('Y-m-d'); ?>" required
                       class="form-control">

                <label>Amount (RM) *</label>
                <input type="number" step="0.01" min="0.01" name="amount"
                       value="<?php echo e(number_format(max($balance, 0), 2, '.', '')); ?>"
                       required
                       class="form-control">

                <label>Payment Method *</label>
                <select name="payment_method" required class="form-control">
                    <?php foreach (['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'] as $method): ?>
                        <option value="<?php echo $method; ?>"><?php echo $method; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Reference No.</label>
                <input name="reference_no" class="form-control">

                <label>Remarks</label>
                <textarea name="remarks" rows="4" class="form-control-lg"></textarea>

                <button type="submit" class="primary-btn">
                    Save Payment
                </button>

                <a href="view.php?id=<?php echo e($id); ?>" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>