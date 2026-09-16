<?php
$pageTitle = 'Payment Transactions';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_package_billing_columns($pdo); // DDL — package invoice columns

$sql = "
    SELECT
        pt.*,
        u.full_name AS student_name,
        s.student_code,
        scp.package_id,
        scp.item_label,
        " . billing_item_columns() . "
    FROM payment_transactions pt
    INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    " . billing_item_joins() . "
    WHERE 1 = 1
";

// Branch admin: transactions against invoices for their own branch's students.
$params = [];
$sql .= branch_scope_student_sql('scp.student_id', $params);

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY pt.payment_date DESC, pt.id DESC');

$transactions = $pag['rows'];
$page         = $pag['page'];
$totalPages   = $pag['totalPages'];
$total        = $pag['total'];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Payment Transactions</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <h2>Transactions</h2>
                <a href="index.php" class="primary-btn">Back to Billing</a>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Billed Item</th>
                        <th>Amount</th>
                        <th>Method</th>
                        <th>Reference</th>
                        <th>Remarks</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td data-label="" colspan="7">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($transactions as $transaction): ?>
                        <tr>
                            <td data-label="Date" style="white-space:nowrap;"><?php echo e(format_datetime_smart($transaction['payment_date'])); ?></td>
                            <td data-label="Student">
                                <?php echo e($transaction['student_name']); ?><br>
                                <small><?php echo e($transaction['student_code']); ?></small>
                            </td>
                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($transaction)); ?>
                                <?php if (empty($transaction['package_id']) && !empty($transaction['class_code'])): ?>
                                    <br><small><?php echo e($transaction['class_code']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Amount">RM<?php echo number_format((float)$transaction['amount'], 2); ?></td>
                            <td data-label="Method"><?php echo e($transaction['payment_method']); ?></td>
                            <td data-label="Reference"><?php echo e($transaction['reference_no']); ?></td>
                            <td data-label="Remarks"><?php echo e($transaction['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>