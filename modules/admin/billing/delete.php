<?php
/**
 * Delete an entire billing record (student_class_payments invoice).
 *
 * SUPER_ADMIN only. This is destructive and cascades: it removes the invoice's
 * recorded payments (payment_transactions), proof uploads (payment_proofs rows +
 * their files on disk) and claws back any credits the invoice granted on payment
 * (credit_ledger). For removing a single payment instead, see delete-transaction.php.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

require_feature('module_billing');

// Deleting a whole invoice is super-admin-only, regardless of RBAC permissions
// (after the permission switch-over: the "Delete bills and payments" tick).
if (!access_gate('@billing.delete', current_user_role() === ROLE_SUPER_ADMIN)) {
    redirect('modules/admin/billing/index.php');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/billing/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$billingId = (int)($_POST['id'] ?? 0);
if ($billingId <= 0) {
    redirect('modules/admin/billing/index.php');
}

$db  = new Database();
$pdo = $db->connect();

ensure_payment_proofs_table($pdo); // DDL — outside any transaction
ensure_credits_schema($pdo);       // DDL — credit_ledger clawback below
ensure_deposits_schema($pdo);      // DDL — student_deposits clawback below

// Load the invoice (+ student) for the audit trail and a not-found guard.
$stmt = $pdo->prepare("
    SELECT scp.id, scp.student_id, scp.amount_due, scp.amount_paid, scp.payment_status, scp.package_id,
           s.student_code, u.full_name AS student_name
    FROM student_class_payments scp
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users    u ON s.user_id      = u.id
    WHERE scp.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $billingId]);
$billing = $stmt->fetch();

if (!$billing) {
    redirect('modules/admin/billing/index.php');
}

// Branch admin: only invoices belonging to students at their own branch.
require_payment_branch_access($pdo, $billingId);

// Proof files to remove from disk — collected before the rows are deleted, but
// only unlinked AFTER the DB transaction commits (so a rollback keeps its files).
$proofStmt = $pdo->prepare("SELECT filename FROM payment_proofs WHERE student_class_payment_id = :id");
$proofStmt->execute(['id' => $billingId]);
$proofFiles = $proofStmt->fetchAll(PDO::FETCH_COLUMN);

try {
    $pdo->beginTransaction();

    // Clawback any credits this invoice granted on payment (package purchases).
    $pdo->prepare("DELETE FROM credit_ledger WHERE source_type = 'payment' AND source_id = :id")
        ->execute(['id' => $billingId]);

    // Remove any deposit this invoice charged, so it doesn't linger as an
    // orphaned "held" deposit once the invoice itself is gone.
    $pdo->prepare("DELETE FROM student_deposits WHERE student_class_payment_id = :id")
        ->execute(['id' => $billingId]);

    $pdo->prepare("DELETE FROM payment_proofs WHERE student_class_payment_id = :id")
        ->execute(['id' => $billingId]);

    $pdo->prepare("DELETE FROM payment_transactions WHERE student_class_payment_id = :id")
        ->execute(['id' => $billingId]);

    $pdo->prepare("DELETE FROM student_class_payments WHERE id = :id")
        ->execute(['id' => $billingId]);

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Failed to delete the billing record. Please try again.');
    redirect('modules/admin/billing/index.php');
}

// Best-effort proof-file cleanup (after commit). basename() guards the path.
$dir = payment_proof_upload_dir();
foreach ($proofFiles as $fn) {
    $path = $dir . '/' . basename((string)$fn);
    if (is_file($path)) {
        @unlink($path);
    }
}

audit_log('DELETE_BILLING', 'BILLING',
    'Deleted bill #' . $billingId . ' for ' . $billing['student_name']
    . ' (' . $billing['student_code'] . ') — due RM' . number_format((float)$billing['amount_due'], 2)
    . ', paid RM' . number_format((float)$billing['amount_paid'], 2)
    . ', status ' . $billing['payment_status'] . ' (its payments, deposit and proofs were removed with it)',
    ['entity' => ['bill', $billingId, '#' . $billingId . ' · ' . $billing['student_name'] . ' · ' . audit_money($billing['amount_due'])],
     'branch' => audit_entity_branch($pdo, 'student', (int)($billing['student_id'] ?? 0)),
     'changes' => [['Bill', audit_money($billing['amount_due']) . ', paid ' . audit_money($billing['amount_paid']), 'Deleted']]]);

flash_set('success', 'Billing record deleted.');
redirect('modules/admin/billing/index.php');
