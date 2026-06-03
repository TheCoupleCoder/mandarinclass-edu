<?php
$pageTitle = 'View Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT 
        scp.*,
        s.student_code,
        u.full_name AS student_name,
        u.email,
        u.mobile_number,
        c.class_code,
        c.class_name,
        b.branch_name
    FROM student_class_payments scp
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON scp.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE scp.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$payment = $stmt->fetch();

if (!$payment) {
    redirect('modules/admin/billing/index.php');
}

$transactionsStmt = $pdo->prepare("
    SELECT *
    FROM payment_transactions
    WHERE student_class_payment_id = :id
    ORDER BY payment_date DESC, id DESC
");
$transactionsStmt->execute(['id' => $id]);
$transactions = $transactionsStmt->fetchAll();

$balance = (float)$payment['amount_due'] - (float)$payment['amount_paid'];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>View Billing</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($payment['student_name']); ?></h2>
                    <p class="muted-text">Billing record details and payment history.</p>
                </div>

                <div>
                    <a href="edit.php?id=<?php echo e($payment['id']); ?>" class="action-btn" style="background:#102a43;">Edit</a>
                    <a href="record-payment.php?id=<?php echo e($payment['id']); ?>" class="primary-btn" style="margin-left:8px;">Record Payment</a>
                    <form method="post" action="waive.php" style="display:inline;" onsubmit="return confirm('Waive this payment?');">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="id" value="<?php echo e($payment['id']); ?>">
                        <button type="submit" class="action-btn" style="background:#e63946;margin-left:8px;border:none;cursor:pointer;">
                            Waive
                        </button>
                    </form>
                </div>
            </div>

            <p><strong>Student Code:</strong> <?php echo e($payment['student_code']); ?></p>
            <p><strong>Email:</strong> <?php echo e($payment['email']); ?></p>
            <p><strong>Mobile:</strong> <?php echo e($payment['mobile_number']); ?></p>

            <h3>Class</h3>
            <p>
                <?php echo e($payment['class_name']); ?>
                (<?php echo e($payment['class_code']); ?>)<br>
                <strong>Branch:</strong> <?php echo e($payment['branch_name']); ?>
            </p>

            <h3>Billing</h3>
            <p><strong>Period:</strong> <?php echo e($payment['billing_period_start']); ?> to <?php echo e($payment['billing_period_end']); ?></p>
            <p><strong>Fee Type:</strong> <?php echo e($payment['fee_type']); ?></p>
            <p><strong>Amount Due:</strong> RM<?php echo number_format((float)$payment['amount_due'], 2); ?></p>
            <p><strong>Amount Paid:</strong> RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></p>
            <p><strong>Balance:</strong> RM<?php echo number_format($balance, 2); ?></p>
            <p><strong>Status:</strong> <?php echo e($payment['payment_status']); ?></p>
            <p><strong>Due Date:</strong> <?php echo e($payment['due_date']); ?></p>

            <h3>Remarks</h3>
            <p><?php echo nl2br(e($payment['remarks'])); ?></p>

            <a href="index.php">Back to Billing</a>
        </div>

        <div class="content-card">
            <h2>Payment Transactions</h2>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Date</th>
                        <th style="padding:12px;text-align:left;">Amount</th>
                        <th style="padding:12px;text-align:left;">Method</th>
                        <th style="padding:12px;text-align:left;">Reference</th>
                        <th style="padding:12px;text-align:left;">Remarks</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td colspan="5" style="padding:14px;">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($transactions as $transaction): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($transaction['payment_date']); ?></td>
                            <td style="padding:12px;">RM<?php echo number_format((float)$transaction['amount'], 2); ?></td>
                            <td style="padding:12px;"><?php echo e($transaction['payment_method']); ?></td>
                            <td style="padding:12px;"><?php echo e($transaction['reference_no']); ?></td>
                            <td style="padding:12px;"><?php echo e($transaction['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>