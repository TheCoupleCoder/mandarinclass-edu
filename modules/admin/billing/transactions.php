<?php
$pageTitle = 'Payment Transactions';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->query("
    SELECT 
        pt.*,
        u.full_name AS student_name,
        s.student_code,
        c.class_name,
        c.class_code
    FROM payment_transactions pt
    INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON scp.class_id = c.id
    ORDER BY pt.payment_date DESC, pt.id DESC
");

$transactions = $stmt->fetchAll();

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
                        <th>Class</th>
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
                            <td data-label="Date"><?php echo e($transaction['payment_date']); ?></td>
                            <td data-label="Student">
                                <?php echo e($transaction['student_name']); ?><br>
                                <small><?php echo e($transaction['student_code']); ?></small>
                            </td>
                            <td data-label="Class">
                                <?php echo e($transaction['class_name']); ?><br>
                                <small><?php echo e($transaction['class_code']); ?></small>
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
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>