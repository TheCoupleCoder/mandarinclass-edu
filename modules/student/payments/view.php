<?php
$pageTitle = 'Payment Details';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    die('Student profile not found.');
}
$studentId = $student['id'];

$id = (int)($_GET['id'] ?? 0);

// Only the student's own billing record.
$stmt = $pdo->prepare("
    SELECT
        scp.*,
        c.class_code,
        c.class_name,
        b.branch_name
    FROM student_class_payments scp
    INNER JOIN classes c  ON scp.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE scp.id = :id AND scp.student_id = :student_id
    LIMIT 1
");
$stmt->execute(['id' => $id, 'student_id' => $studentId]);
$payment = $stmt->fetch();

if (!$payment) {
    redirect('modules/student/payments/index.php');
}

$transactionsStmt = $pdo->prepare("
    SELECT payment_date, amount, payment_method, reference_no, remarks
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
        <h1>Payment Details</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/student/payments/index.php">← Back to Payment History</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($payment['class_name']); ?></h2>
                    <p class="muted-text"><?php echo e($payment['class_code']); ?> · <?php echo e($payment['branch_name']); ?></p>
                </div>
                <span class="<?php
                    echo $payment['payment_status'] === 'PAID' ? 'pill pill-success'
                       : ($payment['payment_status'] === 'PARTIAL' ? 'pill pill-warning'
                       : ($payment['payment_status'] === 'WAIVED' ? 'pill' : 'pill pill-danger'));
                ?>"><?php echo e($payment['payment_status']); ?></span>
            </div>

            <div class="info-grid">
                <div>
                    <p><strong>Fee Type:</strong> <?php echo e(fee_type_label($payment['fee_type'])); ?></p>
                    <p><strong>Billing Period:</strong> <?php echo e($payment['billing_period_start']); ?> → <?php echo e($payment['billing_period_end']); ?></p>
                    <p><strong>Due Date:</strong> <?php echo e($payment['due_date'] ?: '—'); ?></p>
                </div>
                <div>
                    <p><strong>Amount Due:</strong> RM<?php echo number_format((float)$payment['amount_due'], 2); ?></p>
                    <p><strong>Amount Paid:</strong> RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></p>
                    <p><strong>Balance:</strong> RM<?php echo number_format($balance, 2); ?></p>
                </div>
            </div>

            <?php if (!empty($payment['remarks'])): ?>
                <p><strong>Remarks:</strong> <?php echo nl2br(e($payment['remarks'])); ?></p>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>Payment Transactions</h2>

            <?php if (empty($transactions)): ?>
                <p class="muted-text">No payments have been recorded for this invoice yet.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Amount</th>
                            <th>Method</th>
                            <th>Reference</th>
                            <th>Remarks</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($transactions as $tx): ?>
                            <tr>
                                <td data-label="Date"><?php echo e($tx['payment_date']); ?></td>
                                <td data-label="Amount">RM<?php echo number_format((float)$tx['amount'], 2); ?></td>
                                <td data-label="Method"><?php echo e($tx['payment_method']); ?></td>
                                <td data-label="Reference"><?php echo e($tx['reference_no']); ?></td>
                                <td data-label="Remarks"><?php echo e($tx['remarks']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
