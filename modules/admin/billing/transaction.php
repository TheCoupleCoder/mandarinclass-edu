<?php
$pageTitle = 'Payment Transactions';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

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

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Date</th>
                        <th style="padding:12px;text-align:left;">Student</th>
                        <th style="padding:12px;text-align:left;">Class</th>
                        <th style="padding:12px;text-align:left;">Amount</th>
                        <th style="padding:12px;text-align:left;">Method</th>
                        <th style="padding:12px;text-align:left;">Reference</th>
                        <th style="padding:12px;text-align:left;">Remarks</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($transactions)): ?>
                        <tr>
                            <td colspan="7" style="padding:14px;">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($transactions as $transaction): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($transaction['payment_date']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($transaction['student_name']); ?><br>
                                <small><?php echo e($transaction['student_code']); ?></small>
                            </td>
                            <td style="padding:12px;">
                                <?php echo e($transaction['class_name']); ?><br>
                                <small><?php echo e($transaction['class_code']); ?></small>
                            </td>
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