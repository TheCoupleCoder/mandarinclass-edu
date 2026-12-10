<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('edit', 'module_billing');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/billing/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/billing/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("
    SELECT *
    FROM student_class_payments
    WHERE id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$payment = $stmt->fetch();

if (!$payment) {
    redirect('modules/admin/billing/index.php');
}

// Branch admin: only invoices belonging to students at their own branch.
require_payment_branch_access($pdo, $id);

try {
    $updateStmt = $pdo->prepare("
        UPDATE student_class_payments
        SET
            payment_status = 'WAIVED',
            amount_paid = amount_due,
            remarks = CONCAT(COALESCE(remarks, ''), '\nPayment waived on ', NOW())
        WHERE id = :id
    ");

    $updateStmt->execute(['id' => $id]);

    audit_log('WAIVE_PAYMENT', 'BILLING', 'Waived bill #' . $id . ' (nothing more to collect)', [
        'entity' => ['bill', $id],
        'changes' => [
            ['Status', audit_words($payment['payment_status']), 'Waived'],
            ['Paid', audit_money($payment['amount_paid']), audit_money($payment['amount_due'])],
        ],
    ]);
} catch (PDOException $e) {
    // Ignore and redirect back
}

flash_set('success', 'Invoice waived.');
redirect('modules/admin/billing/view.php?id=' . $id);
