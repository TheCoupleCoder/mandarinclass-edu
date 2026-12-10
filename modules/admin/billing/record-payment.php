<?php
$pageTitle = 'Record Payment';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db = new Database();
$pdo = $db->connect();

ensure_credits_schema($pdo);          // DDL — outside any transaction
ensure_package_billing_columns($pdo); // DDL
ensure_deposits_schema($pdo);         // DDL

$id = (int)($_GET['id'] ?? 0);

$payment = fetch_billing_payment($pdo, $id);

if (!$payment) {
    redirect('modules/admin/billing/index.php');
}

// Branch admin: only invoices belonging to students at their own branch.
require_payment_branch_access($pdo, $id);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Stored as a moment: today's date takes the current time, a backdated
    // one keeps 00:00:00. See datetime_from_date_input().
    $paymentDate = datetime_from_date_input($_POST['payment_date'] ?? null);
    $amount = $_POST['amount'] !== '' ? (float)$_POST['amount'] : 0;
    $paymentMethod = $_POST['payment_method'] ?? 'CASH';
    $referenceNo = trim($_POST['reference_no'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');

    // What is still owed on this bill (a paid or waived bill owes nothing).
    $outstanding = round((float)$payment['amount_due'] - (float)$payment['amount_paid'], 2);

    if ($amount <= 0) {
        $error = 'Payment amount must be greater than 0.';
    } elseif (!in_array($paymentMethod, ['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'], true)) {
        $error = 'Please choose how they paid.';
    } elseif ($outstanding <= 0) {
        $error = 'This bill is already fully paid.';
    } elseif (round($amount, 2) > $outstanding) {
        $error = 'That is more than is owed on this bill (RM' . number_format($outstanding, 2) . ').';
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

            // Needed for the receipt below; this is the receipt number.
            $receiptTxnId = (int)$pdo->lastInsertId();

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

            // Package invoice paid in full → grant the package's credits, once.
            $creditsGranted = false;
            if ($newStatus === 'PAID' && !empty($payment['package_id'])) {
                $check = $pdo->prepare("
                    SELECT id FROM credit_ledger
                    WHERE source_type = 'payment' AND source_id = :sid
                    LIMIT 1
                ");
                $check->execute(['sid' => $id]);
                if (!$check->fetch()) {
                    credit_grant_from_package($pdo, (int)$payment['student_id'], (int)$payment['package_id'], [
                        'source_type' => 'payment',
                        'source_id'   => $id,
                        'note'        => 'Auto-grant on full payment (' . $payment['billing_period_start'] . ')',
                    ]);
                    $creditsGranted = true;
                }
            } elseif ($newStatus === 'PAID' && ($payment['fee_category'] ?? null) === 'DEPOSIT') {
                // Deposit fee paid in full → track it as held. uniq_sd_payment
                // guards against double-recording on a re-submitted request.
                try {
                    deposit_charge($pdo, (int)$payment['student_id'], $id, (float)$payment['amount_due'], app_today());
                } catch (PDOException $e) {
                    // Already recorded — ignore.
                }
            }

            $pdo->commit();

            // After the commit, never inside it: a mail timeout must not roll
            // back money that was correctly recorded.
            if (!empty($receiptTxnId)) {
                send_payment_receipt($pdo, $receiptTxnId);
            }

            audit_log(
                'RECORD_PAYMENT',
                'BILLING',
                'Recorded a payment of RM' . number_format($amount, 2) . ' (' . audit_words($paymentMethod) . ') from '
                . ($payment['student_name'] ?? 'the student') . ' on bill #' . $id
                . ($creditsGranted ? '; the package credits were given' : ''),
                ['entity' => ['bill', $id], 'changes' => [
                    ['Paid', audit_money($payment['amount_paid']), audit_money($newPaidAmount)],
                    ['Status', audit_words($payment['payment_status']), audit_words($newStatus)],
                ]]
            );

            // Best-effort notification to the student once the invoice is fully paid.
            // send_email() never throws and no-ops when mail isn't configured.
            if ($newStatus === 'PAID' && !empty($payment['email'])) {
                $item = billing_item_label($payment);
                $body = '<p>Hi ' . e($payment['student_name']) . ',</p>'
                    . '<p>We have received your payment of <strong>RM' . number_format((float)$payment['amount_due'], 2)
                    . '</strong> for <strong>' . e($item) . '</strong>. Your invoice is now fully paid.</p>'
                    . ($creditsGranted
                        ? '<p><strong>Your class credits have been added to your account.</strong> You can spend them by attending classes at this level.</p>'
                        : '')
                    . '<p>Thank you!</p>';
                send_email(
                    $payment['email'],
                    $payment['student_name'],
                    'Payment received — ' . $item,
                    email_layout('Payment Received', $body),
                    ['related_type' => 'payment', 'related_id' => $id]
                );
            }

            flash_set('success', 'Payment recorded.'); redirect('modules/admin/billing/view.php?id=' . $id);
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
            <p><strong><?php echo !empty($payment['package_id']) ? 'Package' : 'Class'; ?>:</strong> <?php echo e(billing_item_label($payment)); ?></p>
            <?php if (!empty($payment['package_id'])): ?>
            <p class="muted-text">Paying this in full grants the package's credits to the student.</p>
            <?php endif; ?>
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