<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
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

try {
    $updateStmt = $pdo->prepare("
        UPDATE student_class_payments
        SET
            payment_status = 'WAIVED',
            amount_paid = amount_due,
            remarks = CONCAT(COALESCE(remarks, ''), '\nPayment waived on ', NOW())
        WHERE id = :id
    ");

    audit_log('WAIVE_PAYMENT', 'BILLING', 'Waived billing ID ' . $id);

    $updateStmt->execute(['id' => $id]);
} catch (PDOException $e) {
    // Ignore and redirect back
}

flash_set('success', 'Invoice waived.');
redirect('modules/admin/billing/view.php?id=' . $id);
