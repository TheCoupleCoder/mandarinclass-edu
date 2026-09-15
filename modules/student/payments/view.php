<?php
$pageTitle = 'Payment Details';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db  = new Database();
$pdo = $db->connect();

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

ensure_package_billing_columns($pdo); // DDL — package invoice columns

$id = (int)($_GET['id'] ?? 0);

// Only the student's own billing record (scoped by student id).
$payment = fetch_billing_payment($pdo, $id, $studentId);

if (!$payment) {
    redirect('modules/student/payments/index.php');
}

ensure_payment_proofs_table($pdo);

$transactionsStmt = $pdo->prepare("
    SELECT id, payment_date, amount, payment_method, reference_no, remarks
    FROM payment_transactions
    WHERE student_class_payment_id = :id
    ORDER BY payment_date DESC, id DESC
");
$transactionsStmt->execute(['id' => $id]);
$transactions = $transactionsStmt->fetchAll();

// Load proofs this student has submitted for this billing record.
$proofsStmt = $pdo->prepare("
    SELECT id, filename, original_name, amount, notes, status, admin_notes, uploaded_at
    FROM payment_proofs
    WHERE student_class_payment_id = :id AND student_id = :student_id
    ORDER BY uploaded_at DESC
");
$proofsStmt->execute(['id' => $id, 'student_id' => $studentId]);
$proofs = $proofsStmt->fetchAll();

$balance        = (float)$payment['amount_due'] - (float)$payment['amount_paid'];
$isSettled      = in_array($payment['payment_status'], ['PAID', 'WAIVED']);
$hasPendingProof = !$isSettled && array_filter($proofs, fn($p) => $p['status'] === 'PENDING');

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Payment History', 'href' => BASE_URL . '/modules/student/payments/index.php'],
                ['label' => billing_item_label($payment)],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Payment Details</h1>
        </div>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e(billing_item_label($payment)); ?></h2>
                    <p class="muted-text"><?php echo !empty($payment['package_id']) ? '' : e($payment['class_code']) . ' · '; ?><?php echo e($payment['branch_name']); ?></p>
                </div>
                <?php echo status_pill($payment['payment_status']); ?>
            </div>

            <div class="info-grid">
                <div>
                    <p><strong>Fee Type:</strong> <?php echo e(fee_type_label($payment['fee_type'])); ?></p>
                    <p><strong>Billing Period:</strong> <?php echo friendly_period($payment['billing_period_start'], $payment['billing_period_end']); ?></p>
                    <p><strong>Due Date:</strong> <?php echo friendly_date($payment['due_date']); ?></p>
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

        <!-- Payment Transactions -->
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
                            <th>Receipt</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($transactions as $tx): ?>
                            <tr>
                                <td data-label="Date" style="white-space:nowrap;"><?php echo e(format_datetime_smart($tx['payment_date'])); ?></td>
                                <td data-label="Amount">RM<?php echo number_format((float)$tx['amount'], 2); ?></td>
                                <td data-label="Method"><?php echo e($tx['payment_method']); ?></td>
                                <td data-label="Reference"><?php echo e($tx['reference_no'] ?: '—'); ?></td>
                                <td data-label="Remarks"><?php echo e($tx['remarks'] ?: '—'); ?></td>
                                <td data-label="Receipt" style="white-space:nowrap;">
                                    <?php if ((float)$tx['amount'] > 0): ?>
                                        <a class="btn-link" target="_blank" rel="noopener"
                                           href="<?php echo BASE_URL; ?>/modules/account/receipt.php?id=<?php echo (int)$tx['id']; ?>">
                                            <?php echo e(receipt_number((int)$tx['id'])); ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="muted-text">refund</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- Previous Proof Submissions -->
        <?php if (!empty($proofs)): ?>
        <div class="content-card">
            <h2>Your Proof Submissions</h2>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Submitted</th>
                        <th>File</th>
                        <th>Amount Claimed</th>
                        <th>Status</th>
                        <th>Admin Note</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($proofs as $proof): ?>
                        <tr>
                            <td data-label="Submitted" style="font-size:13px;white-space:nowrap;">
                                <?php echo e(date('j M Y, g:ia', strtotime($proof['uploaded_at']))); ?>
                            </td>
                            <td data-label="File">
                                <a href="<?php echo e(payment_proof_url($proof['filename'])); ?>" target="_blank">
                                    <?php echo e($proof['original_name']); ?>
                                </a>
                            </td>
                            <td data-label="Amount Claimed">
                                RM<?php echo number_format((float)$proof['amount'], 2); ?>
                            </td>
                            <td data-label="Status">
                                <?php echo proof_status_pill($proof['status']); ?>
                            </td>
                            <td data-label="Admin Note" style="font-size:13px;color:var(--text-muted);">
                                <?php echo $proof['admin_notes'] ? e($proof['admin_notes']) : '—'; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- Upload Proof of Payment -->
        <?php if (!$isSettled && can('create', 'module_billing')): ?>
        <div class="content-card">
            <h2 style="margin-top:0;">Submit Proof of Payment</h2>
            <p class="muted-text" style="margin-bottom:20px;">
                Made a payment via bank transfer or online banking? Upload your receipt and we'll verify it.
                Accepted formats: JPG, PNG, WebP, PDF · Max 5 MB.
            </p>

            <?php if ($hasPendingProof): ?>
                <div class="alert-notice">
                    You have a submission currently under review. You can still submit another if needed.
                </div>
            <?php endif; ?>

            <form method="post" action="upload-proof.php" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="payment_id" value="<?php echo e($id); ?>">

                <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px;">
                    <div>
                        <label style="display:block;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;">
                            Amount Paid (RM) <span style="color:var(--danger);">*</span>
                        </label>
                        <input type="number" name="amount" step="0.01" min="0.01"
                               max="<?php echo e(number_format(max($balance, 0), 2, '.', '')); ?>"
                               value="<?php echo e(number_format(max($balance, 0), 2, '.', '')); ?>"
                               required class="form-control" style="margin-bottom:0;">
                        <small style="color:var(--text-muted);">Outstanding: RM<?php echo number_format(max($balance, 0), 2); ?></small>
                    </div>
                    <div>
                        <label style="display:block;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;">
                            Receipt / Screenshot <span style="color:var(--danger);">*</span>
                        </label>
                        <input type="file" name="proof_file" required accept=".jpg,.jpeg,.png,.webp,.pdf"
                               class="form-control" style="margin-bottom:0;padding:8px 14px;">
                    </div>
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;">
                        Notes (optional)
                    </label>
                    <input type="text" name="notes" maxlength="255"
                           placeholder="e.g. Maybank transfer, ref no. 12345678"
                           class="form-control" style="margin-bottom:0;">
                </div>

                <button type="submit" class="primary-btn">Submit Proof</button>
            </form>
        </div>
        <?php endif; ?>

    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
