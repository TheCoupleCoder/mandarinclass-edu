<?php
/**
 * Student: upload payment proof for an UNPAID or PARTIAL billing record.
 * POST-only. Redirects back to view.php on success or error.
 */

require_once __DIR__ . '/../../../includes/auth.php';
require_login();

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_billing');
require_permission('create', 'module_billing');

enforce_csrf_protection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/student/payments/index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_payment_proofs_table($pdo);

// Resolve student record.
$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :uid LIMIT 1");
$studentStmt->execute(['uid' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    redirect('modules/student/payments/index.php');
}
$studentId = (int)$student['id'];

$paymentId = (int)($_POST['payment_id'] ?? 0);

// Verify the billing record belongs to this student and is still payable.
$payStmt = $pdo->prepare("
    SELECT id, amount_due, amount_paid, payment_status
    FROM student_class_payments
    WHERE id = :id AND student_id = :student_id
    LIMIT 1
");
$payStmt->execute(['id' => $paymentId, 'student_id' => $studentId]);
$payment = $payStmt->fetch();

$errorParam = '';

if (!$payment) {
    $errorParam = 'Billing record not found.';
} elseif (in_array($payment['payment_status'], ['PAID', 'WAIVED'])) {
    $errorParam = 'This invoice is already settled.';
} else {
    $amount = (float)($_POST['amount'] ?? 0);
    $notes  = trim($_POST['notes'] ?? '');

    if ($amount <= 0) {
        $errorParam = 'Please enter a valid payment amount.';
    } elseif (!isset($_FILES['proof_file'])) {
        $errorParam = 'No file received.';
    } else {
        try {
            $uploaded = save_payment_proof_upload($_FILES['proof_file'], $studentId, $paymentId);

            $insertStmt = $pdo->prepare("
                INSERT INTO payment_proofs
                    (student_class_payment_id, student_id, filename, original_name, amount, notes, status)
                VALUES
                    (:payment_id, :student_id, :filename, :original_name, :amount, :notes, 'PENDING')
            ");
            $insertStmt->execute([
                'payment_id'    => $paymentId,
                'student_id'    => $studentId,
                'filename'      => $uploaded['filename'],
                'original_name' => $uploaded['original_name'],
                'amount'        => $amount,
                'notes'         => $notes !== '' ? $notes : null,
            ]);

            audit_log('UPLOAD_PAYMENT_PROOF', 'BILLING',
                'Student ID ' . $studentId . ' uploaded proof for billing ID ' . $paymentId .
                ' — RM' . number_format($amount, 2));

            flash_set('success', "Your proof of payment has been submitted and is pending review. We'll update your record once it's confirmed.");
            redirect('modules/student/payments/view.php?id=' . $paymentId);

        } catch (RuntimeException $e) {
            $errorParam = $e->getMessage();
        }
    }
}

flash_set('error', $errorParam);
redirect('modules/student/payments/view.php?id=' . $paymentId);
