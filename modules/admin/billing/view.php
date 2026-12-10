<?php
$pageTitle = 'View Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db = new Database();
$pdo = $db->connect();

ensure_package_billing_columns($pdo); // DDL — package invoice columns

$id = (int)($_GET['id'] ?? 0);

$payment = fetch_billing_payment($pdo, $id);

if (!$payment) {
    redirect('modules/admin/billing/index.php');
}

// Branch admin: only invoices belonging to students at their own branch.
require_payment_branch_access($pdo, $id);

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
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => $payment['student_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>View Billing</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($payment['student_name']); ?></h2>
                    <p class="muted-text">Billing record details and payment history.</p>
                </div>

                <div>
                    <?php if (can_open('modules/admin/billing/edit.php')): ?>
                    <a href="edit.php?id=<?php echo e($payment['id']); ?>" class="action-btn" style="background:#102a43;">Edit</a>
                    <?php endif; ?>
                    <?php if (can_open('modules/admin/billing/record-payment.php')): ?>
                    <a href="record-payment.php?id=<?php echo e($payment['id']); ?>" class="primary-btn" style="margin-left:8px;">Record Payment</a>
                    <?php endif; ?>
                    <?php if (can_open('modules/admin/billing/waive.php')): ?>
                    <form method="post" action="waive.php" style="display:inline;" onsubmit="return confirm('Waive this payment?');">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="id" value="<?php echo e($payment['id']); ?>">
                        <button type="submit" class="action-btn" style="background:#e63946;margin-left:8px;border:none;cursor:pointer;">
                            Waive
                        </button>
                    </form>
                    <?php endif; ?>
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
                    <span class="detail-label"><?php echo !empty($payment['package_id']) ? 'Package' : 'Class'; ?></span>
                    <span class="detail-value">
                        <?php echo e(billing_item_label($payment)); ?>
                        <?php if (empty($payment['package_id']) && !empty($payment['class_code'])): ?>
                            (<?php echo e($payment['class_code']); ?>)
                        <?php endif; ?>
                    </span>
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

        </div>

        <div class="content-card">
            <h2>Payment Transactions</h2>

        <?php flash_render(); ?>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Remarks</th>
                        <th>Receipt</th>
                        <?php if (access_gate('@billing.delete', current_user_role() === ROLE_SUPER_ADMIN)): ?>
                        <th>Action</th>
                        <?php endif; ?>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td data-label="" colspan="<?php echo access_gate('@billing.delete', current_user_role() === ROLE_SUPER_ADMIN) ? 6 : 5; ?>">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($transactions as $transaction): ?>
                        <tr>
                            <td data-label="Date" style="white-space:nowrap;"><?php echo e(format_datetime_smart($transaction['payment_date'])); ?></td>
                            <td data-label="Amount">RM<?php echo number_format((float)$transaction['amount'], 2); ?></td>
                            <td data-label="Method"><?php echo e($transaction['payment_method']); ?></td>
                            <td data-label="Reference"><?php echo e($transaction['reference_no']); ?></td>
                            <td data-label="Remarks"><?php echo e($transaction['remarks']); ?></td>
                            <td data-label="Receipt" style="white-space:nowrap;">
                                <?php if ((float)$transaction['amount'] > 0): ?>
                                    <a class="btn-link" target="_blank" rel="noopener"
                                       href="<?php echo BASE_URL; ?>/modules/account/receipt.php?id=<?php echo (int)$transaction['id']; ?>">
                                        <?php echo e(receipt_number((int)$transaction['id'])); ?>
                                    </a>
                                    · <a class="btn-link" target="_blank" rel="noopener"
                                       href="<?php echo BASE_URL; ?>/modules/admin/billing/official-receipt.php?id=<?php echo (int)$transaction['id']; ?>">Official receipt</a>
                                <?php else: ?>
                                    <span class="muted-text">refund</span>
                                <?php endif; ?>
                            </td>
                            <?php if (access_gate('@billing.delete', current_user_role() === ROLE_SUPER_ADMIN)): ?>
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

<?php if (audit_can_read()): ?><div class="page-content"><?php audit_history_panel($pdo, 'bill', $id); ?></div><?php endif; ?>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>