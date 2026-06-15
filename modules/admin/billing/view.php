<?php
$pageTitle = 'View Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');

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

$flashSuccess = isset($_GET['deleted_tx']) ? 'Transaction deleted and billing updated.' : '';
$flashError   = isset($_GET['error'])      ? urldecode($_GET['error'])                  : '';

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

            <div class="detail-grid" style="margin:16px 0;">
                <div class="detail-item">
                    <span class="detail-label">Student Code</span>
                    <span class="detail-value"><?php echo e($payment['student_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Email</span>
                    <span class="detail-value"><?php echo e($payment['email']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Mobile</span>
                    <span class="detail-value"><?php echo e($payment['mobile_number']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Class</span>
                    <span class="detail-value"><?php echo e($payment['class_name']); ?> (<?php echo e($payment['class_code']); ?>)</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Branch</span>
                    <span class="detail-value"><?php echo e($payment['branch_name']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Fee Type</span>
                    <span class="detail-value"><?php echo e($payment['fee_type']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Billing Period</span>
                    <span class="detail-value"><?php echo e($payment['billing_period_start']); ?> → <?php echo e($payment['billing_period_end']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Due Date</span>
                    <span class="detail-value"><?php echo e($payment['due_date'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Amount Due</span>
                    <span class="detail-value">RM<?php echo number_format((float)$payment['amount_due'], 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Amount Paid</span>
                    <span class="detail-value">RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Balance</span>
                    <span class="detail-value">RM<?php echo number_format($balance, 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Status</span>
                    <span class="detail-value"><?php echo e($payment['payment_status']); ?></span>
                </div>
                <?php if ($payment['remarks']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Remarks</span>
                    <span class="detail-value"><?php echo nl2br(e($payment['remarks'])); ?></span>
                </div>
                <?php endif; ?>
            </div>

            <a href="index.php">Back to Billing</a>
        </div>

        <div class="content-card">
            <h2>Payment Transactions</h2>

            <?php if ($flashSuccess): ?>
                <div class="alert-success"><?php echo e($flashSuccess); ?></div>
            <?php endif; ?>
            <?php if ($flashError): ?>
                <div class="alert-error"><?php echo e($flashError); ?></div>
            <?php endif; ?>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Remarks</th>
                        <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
                        <th>Action</th>
                        <?php endif; ?>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td data-label="" colspan="<?php echo current_user_role() === ROLE_SUPER_ADMIN ? 6 : 5; ?>">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($transactions as $transaction): ?>
                        <tr>
                            <td data-label="Date"><?php echo e($transaction['payment_date']); ?></td>
                            <td data-label="Amount">RM<?php echo number_format((float)$transaction['amount'], 2); ?></td>
                            <td data-label="Method"><?php echo e($transaction['payment_method']); ?></td>
                            <td data-label="Reference"><?php echo e($transaction['reference_no']); ?></td>
                            <td data-label="Remarks"><?php echo e($transaction['remarks']); ?></td>
                            <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
                            <td data-label="">
                                <form method="post" action="delete-transaction.php" onsubmit="return confirm('Delete this transaction (RM<?php echo number_format((float)$transaction["amount"], 2); ?>)? The billing balance will be updated.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="transaction_id" value="<?php echo e($transaction['id']); ?>">
                                    <input type="hidden" name="billing_id" value="<?php echo e($payment['id']); ?>">
                                    <button type="submit" class="btn-link action-danger">Delete</button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>