<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_billing');
require_permission('delete', 'module_billing');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/billing/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$txId      = (int)($_POST['transaction_id'] ?? 0);
$billingId = (int)($_POST['billing_id']     ?? 0);

if ($txId <= 0 || $billingId <= 0) {
    redirect('modules/admin/billing/index.php');
}

$db  = new Database();
$pdo = $db->connect();

ensure_credits_schema($pdo); // DDL — credit_ledger may need clawback below

$txStmt = $pdo->prepare("
    SELECT id, amount, student_class_payment_id
    FROM payment_transactions
    WHERE id = :id AND student_class_payment_id = :billing_id
    LIMIT 1
");
$txStmt->execute(['id' => $txId, 'billing_id' => $billingId]);
$tx = $txStmt->fetch();

// Branch admin: only invoices belonging to students at their own branch.
require_payment_branch_access($pdo, $billingId);

if (!$tx) {
    redirect('modules/admin/billing/view.php?id=' . $billingId);
}

$billingStmt = $pdo->prepare("SELECT amount_due, amount_paid, payment_status, package_id FROM student_class_payments WHERE id = :id LIMIT 1");
$billingStmt->execute(['id' => $billingId]);
$billing = $billingStmt->fetch();

if (!$billing) {
    redirect('modules/admin/billing/index.php');
}

try {
    $pdo->beginTransaction();

    $pdo->prepare("DELETE FROM payment_transactions WHERE id = :id")->execute(['id' => $txId]);

    $newAmountPaid = max(0, (float)$billing['amount_paid'] - (float)$tx['amount']);
    $amountDue     = (float)$billing['amount_due'];

    if ($billing['payment_status'] === 'WAIVED') {
        $newStatus = 'WAIVED';
    } elseif ($newAmountPaid <= 0) {
        $newStatus = 'UNPAID';
    } elseif ($newAmountPaid < $amountDue) {
        $newStatus = 'PARTIAL';
    } else {
        $newStatus = 'PAID';
    }

    $pdo->prepare("
        UPDATE student_class_payments
        SET amount_paid = :amount_paid, payment_status = :payment_status
        WHERE id = :id
    ")->execute([
        'amount_paid'    => $newAmountPaid,
        'payment_status' => $newStatus,
        'id'             => $billingId,
    ]);

    // Clawback: if this was a package invoice that is no longer fully paid, remove
    // the credits that were auto-granted on full payment. Deleting (not reversing)
    // keeps the source-keyed idempotency intact so a later re-payment grants again.
    if ($newStatus !== 'PAID' && !empty($billing['package_id'])) {
        $pdo->prepare("
            DELETE FROM credit_ledger
            WHERE source_type = 'payment' AND source_id = :sid AND reason = 'PURCHASE'
        ")->execute(['sid' => $billingId]);
    }

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete transaction. Please try again.');
    redirect('modules/admin/billing/view.php?id=' . $billingId);
}

audit_log('DELETE_TRANSACTION', 'BILLING', 'Deleted payment transaction ID ' . $txId . ' (RM' . number_format((float)$tx['amount'], 2) . ') from billing ID ' . $billingId);

flash_set('success', 'Transaction deleted and billing updated.');
redirect('modules/admin/billing/view.php?id=' . $billingId);
