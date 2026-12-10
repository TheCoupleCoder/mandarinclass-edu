<?php
$pageTitle = 'Review Payment Proof';

// The approve / reject decision runs before any output (header.php is included
// just before the markup), so its redirect never depends on output buffering.
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_login();
enforce_csrf_protection();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db  = new Database();
$pdo = $db->connect();

ensure_payment_proofs_table($pdo);
ensure_credits_schema($pdo);          // DDL — credit_ledger for package grants
ensure_package_billing_columns($pdo); // DDL — package invoice columns
ensure_deposits_schema($pdo);         // DDL — student_deposits for deposit-fee grants

$proofId = (int)($_GET['id'] ?? 0);

$proofStmt = $pdo->prepare("
    SELECT
        pp.*,
        u.full_name  AS student_name,
        s.student_code,
        scp.package_id,
        scp.item_label,
        " . billing_item_columns() . ",
        scp.amount_due,
        scp.amount_paid,
        scp.payment_status AS billing_status,
        scp.billing_period_start,
        scp.billing_period_end,
        scp.fee_type,
        scp.due_date
    FROM payment_proofs pp
    INNER JOIN students s                 ON pp.student_id               = s.id
    INNER JOIN users u                    ON s.user_id                   = u.id
    INNER JOIN student_class_payments scp ON pp.student_class_payment_id = scp.id
    " . billing_item_joins() . "
    WHERE pp.id = :id
    LIMIT 1
");
$proofStmt->execute(['id' => $proofId]);
$proof = $proofStmt->fetch();

if (!$proof) {
    redirect('modules/admin/billing/proofs.php');
}

// Branch admin: only proofs uploaded by their own branch's students.
require_student_branch_access($pdo, (int)$proof['student_id']);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    $action = $_POST['action'] ?? '';

    // New permission rules (once Billing is switched over): approving or
    // rejecting a proof needs the "Review payment proofs" tick.
    if (!access_tick('billing.review_proofs')) {
        render_error_page('You can see payment proofs but not approve or reject them.', 403);
    }

    if ($action === 'approve') {
        // Only approve PENDING proofs against an unsettled billing record.
        if ($proof['status'] !== 'PENDING') {
            $error = 'This submission has already been reviewed.';
        } elseif (in_array($proof['billing_status'], ['PAID', 'WAIVED'])) {
            $error = 'The billing record is already settled.';
        } else {
            $amount        = (float)($_POST['amount'] ?? $proof['amount']);
            $paymentDate   = datetime_from_date_input($_POST['payment_date'] ?? null);
            $paymentMethod = trim($_POST['payment_method'] ?? 'BANK_TRANSFER');
            $referenceNo   = trim($_POST['reference_no']   ?? '');
            $adminNotes    = trim($_POST['admin_notes']    ?? '');

            if ($amount <= 0) {
                $error = 'Amount must be greater than 0.';
            } else {
                try {
                    $pdo->beginTransaction();

                    // Insert payment transaction (same logic as record-payment.php).
                    $pdo->prepare("
                        INSERT INTO payment_transactions
                            (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks)
                        VALUES
                            (:payment_id, :date, :amount, :method, :ref, :remarks)
                    ")->execute([
                        'payment_id' => $proof['student_class_payment_id'],
                        'date'       => $paymentDate,
                        'amount'     => $amount,
                        'method'     => $paymentMethod,
                        'ref'        => $referenceNo,
                        'remarks'    => $adminNotes !== '' ? 'Proof approved: ' . $adminNotes : 'Proof of payment approved.',
                    ]);

                    // The receipt number for the email sent after the commit.
                    $receiptTxnId = (int)$pdo->lastInsertId();

                    // Recalculate billing status.
                    $newPaid = (float)$proof['amount_paid'] + $amount;
                    $due     = (float)$proof['amount_due'];
                    $newStatus = $newPaid <= 0 ? 'UNPAID' : ($newPaid < $due ? 'PARTIAL' : 'PAID');

                    $pdo->prepare("
                        UPDATE student_class_payments
                        SET amount_paid = :paid, payment_status = :status
                        WHERE id = :id
                    ")->execute([
                        'paid'   => $newPaid,
                        'status' => $newStatus,
                        'id'     => $proof['student_class_payment_id'],
                    ]);

                    // Mark proof as APPROVED.
                    $pdo->prepare("
                        UPDATE payment_proofs
                        SET status = 'APPROVED',
                            admin_notes  = :notes,
                            reviewed_by  = :reviewed_by,
                            reviewed_at  = NOW()
                        WHERE id = :id
                    ")->execute([
                        'notes'       => $adminNotes ?: null,
                        'reviewed_by' => $_SESSION['user_id'],
                        'id'          => $proofId,
                    ]);

                    // Package invoice now fully paid → grant the package's credits, once.
                    if ($newStatus === 'PAID' && !empty($proof['package_id'])) {
                        $creditCheck = $pdo->prepare("
                            SELECT id FROM credit_ledger
                            WHERE source_type = 'payment' AND source_id = :sid
                            LIMIT 1
                        ");
                        $creditCheck->execute(['sid' => $proof['student_class_payment_id']]);
                        if (!$creditCheck->fetch()) {
                            credit_grant_from_package($pdo, (int)$proof['student_id'], (int)$proof['package_id'], [
                                'source_type' => 'payment',
                                'source_id'   => (int)$proof['student_class_payment_id'],
                                'note'        => 'Auto-grant on proof approval (' . $proof['billing_period_start'] . ')',
                            ]);
                        }
                    } elseif ($newStatus === 'PAID' && ($proof['fee_category'] ?? null) === 'DEPOSIT') {
                        // Deposit fee approved and fully paid → track it as held.
                        // uniq_sd_payment guards against double-recording.
                        try {
                            deposit_charge($pdo, (int)$proof['student_id'], (int)$proof['student_class_payment_id'], (float)$proof['amount_due'], app_today());
                        } catch (PDOException $e) {
                            // Already recorded — ignore.
                        }
                    }

                    // If the invoice is now fully paid, auto-cancel any other
                    // pending proofs for the same billing record so they don't
                    // pile up in the review queue.
                    if ($newStatus === 'PAID') {
                        $pdo->prepare("
                            UPDATE payment_proofs
                            SET status      = 'REJECTED',
                                admin_notes = 'Auto-cancelled: invoice fully paid via another submission.',
                                reviewed_by = :reviewed_by,
                                reviewed_at = NOW()
                            WHERE student_class_payment_id = :payment_id
                              AND status = 'PENDING'
                              AND id    != :id
                        ")->execute([
                            'reviewed_by' => $_SESSION['user_id'],
                            'payment_id'  => $proof['student_class_payment_id'],
                            'id'          => $proofId,
                        ]);
                    }

                    $pdo->commit();

                    // After the commit: a mail timeout must not undo an
                    // approval that was correctly recorded.
                    if (!empty($receiptTxnId)) {
                        send_payment_receipt($pdo, $receiptTxnId);
                    }

                    audit_log('APPROVE_PAYMENT_PROOF', 'BILLING',
                        'Approved the proof of payment #' . $proofId . ' from ' . $proof['student_name']
                        . ' and recorded RM' . number_format($amount, 2) . ' on bill #' . $proof['student_class_payment_id'],
                        ['entity' => ['bill', (int)$proof['student_class_payment_id']], 'changes' => [
                            ['Proof of payment', 'Waiting', 'Approved'],
                            ['Recorded', '—', audit_money($amount)],
                        ]]);

                    if (!empty($_POST['return_to'])) {
                        flash_set('success', 'Payment of RM' . number_format($amount, 2) . ' recorded for ' . $proof['student_name'] . '. Receipt sent.');
                    }
                    redirect(rd_return_or('modules/admin/billing/proofs.php?approved=1'));

                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $error = 'Database error. Please try again.';
                }
            }
        }

    } elseif ($action === 'reject') {
        if ($proof['status'] !== 'PENDING') {
            $error = 'This submission has already been reviewed.';
        } else {
            $adminNotes = trim($_POST['admin_notes'] ?? '');
            if ($adminNotes === '') {
                $error = 'Please provide a reason for rejection so the student knows what to fix.';
            } else {
                $pdo->prepare("
                    UPDATE payment_proofs
                    SET status = 'REJECTED',
                        admin_notes = :notes,
                        reviewed_by = :reviewed_by,
                        reviewed_at = NOW()
                    WHERE id = :id
                ")->execute([
                    'notes'       => $adminNotes,
                    'reviewed_by' => $_SESSION['user_id'],
                    'id'          => $proofId,
                ]);

                audit_log('REJECT_PAYMENT_PROOF', 'BILLING',
                    'Sent back the proof of payment #' . $proofId . ' from ' . $proof['student_name'] . '. Reason: ' . $adminNotes,
                    ['entity' => ['bill', (int)$proof['student_class_payment_id']], 'changes' => [
                        ['Proof of payment', 'Waiting', 'Sent back'],
                    ]]);

                if (!empty($_POST['return_to'])) {
                    flash_set('success', 'Sent back to ' . $proof['student_name'] . ' with your reason.');
                }
                redirect(rd_return_or('modules/admin/billing/proofs.php?rejected=1'));
            }
        }
    }

    // Refresh proof after any action.
    $proofStmt->execute(['id' => $proofId]);
    $proof = $proofStmt->fetch();
}

$balance   = (float)$proof['amount_due'] - (float)$proof['amount_paid'];
$isPending = $proof['status'] === 'PENDING';
$isImage   = in_array(strtolower(pathinfo($proof['filename'], PATHINFO_EXTENSION)), ['jpg','jpeg','png','webp']);
$fileUrl   = payment_proof_url($proof['filename']);

require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Payment Proofs', 'href' => BASE_URL . '/modules/admin/billing/proofs.php'],
                ['label' => $proof['student_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Review Payment Proof</h1>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error" style="margin-bottom:20px;"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:1fr 380px;gap:24px;align-items:start;">

            <!-- Left: proof file + info -->
            <div style="display:flex;flex-direction:column;gap:20px;">

                <!-- File preview -->
                <div class="content-card" style="padding:0;overflow:hidden;">
                    <?php if ($isImage): ?>
                        <img src="<?php echo e($fileUrl); ?>" alt="Payment proof"
                             style="width:100%;display:block;max-height:600px;object-fit:contain;background:#f0f0f0;">
                    <?php else: ?>
                        <div style="padding:40px;text-align:center;">
                            <div style="font-size:48px;margin-bottom:12px;">📄</div>
                            <p style="color:var(--text-muted);margin:0 0 16px;"><?php echo e($proof['original_name']); ?></p>
                            <a href="<?php echo e($fileUrl); ?>" target="_blank" class="primary-btn">Open PDF</a>
                        </div>
                    <?php endif; ?>
                    <div style="padding:12px 16px;border-top:1px solid var(--border-light);display:flex;align-items:center;gap:12px;">
                        <span style="font-size:13px;color:var(--text-muted);"><?php echo e($proof['original_name']); ?></span>
                        <a href="<?php echo e($fileUrl); ?>" target="_blank" style="margin-left:auto;font-size:13px;">Open in new tab ↗</a>
                    </div>
                </div>

                <!-- Student note -->
                <?php if (!empty($proof['notes'])): ?>
                <div class="content-card">
                    <h3 style="margin:0 0 8px;font-size:14px;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.6px;">Student's Note</h3>
                    <p style="margin:0;"><?php echo nl2br(e($proof['notes'])); ?></p>
                </div>
                <?php endif; ?>

            </div>

            <!-- Right: details + action forms -->
            <div style="display:flex;flex-direction:column;gap:16px;">

                <!-- Status chip -->
                <div style="display:flex;align-items:center;gap:12px;">
                    <?php echo proof_status_pill($proof['status']); ?>
                    <span style="font-size:13px;color:var(--text-muted);">
                        Submitted <?php echo e(date('j M Y, g:ia', strtotime($proof['uploaded_at']))); ?>
                    </span>
                </div>

                <!-- Billing summary -->
                <div class="content-card">
                    <h3 style="margin:0 0 12px;font-size:14px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);">Billing Record</h3>
                    <p style="margin:0 0 4px;font-weight:700;"><?php echo e($proof['student_name']); ?>
                        <span style="font-weight:400;color:var(--text-muted);font-size:13px;">(<?php echo e($proof['student_code']); ?>)</span>
                    </p>
                    <p style="margin:0 0 12px;font-size:13px;color:var(--text-muted);"><?php echo e(billing_item_label($proof)); ?> · <?php echo e($proof['branch_name']); ?></p>

                    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-bottom:12px;">
                        <div style="background:var(--input-bg);border-radius:8px;padding:10px;text-align:center;">
                            <div style="font-size:11px;color:var(--text-muted);margin-bottom:2px;">Due</div>
                            <div style="font-weight:700;">RM<?php echo number_format((float)$proof['amount_due'], 2); ?></div>
                        </div>
                        <div style="background:var(--input-bg);border-radius:8px;padding:10px;text-align:center;">
                            <div style="font-size:11px;color:var(--text-muted);margin-bottom:2px;">Paid</div>
                            <div style="font-weight:700;color:var(--success);">RM<?php echo number_format((float)$proof['amount_paid'], 2); ?></div>
                        </div>
                        <div style="background:var(--input-bg);border-radius:8px;padding:10px;text-align:center;">
                            <div style="font-size:11px;color:var(--text-muted);margin-bottom:2px;">Balance</div>
                            <div style="font-weight:700;color:<?php echo $balance > 0 ? 'var(--danger)' : 'inherit'; ?>;">RM<?php echo number_format($balance, 2); ?></div>
                        </div>
                    </div>

                    <p style="margin:0;font-size:13px;color:var(--text-muted);">
                        Student claims: <strong style="color:var(--text-main);">RM<?php echo number_format((float)$proof['amount'], 2); ?></strong>
                    </p>
                    <a href="view.php?id=<?php echo e($proof['student_class_payment_id']); ?>" style="font-size:13px;">
                        View full billing record →
                    </a>
                </div>

                <?php if ($isPending): ?>

                <!-- Approve form -->
                <div class="content-card" style="border-left:3px solid var(--success);">
                    <h3 style="margin:0 0 14px;color:var(--success);">Approve & Record Payment</h3>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="action" value="approve">

                        <div style="margin-bottom:12px;">
                            <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Amount (RM) *</label>
                            <input type="number" name="amount" step="0.01" min="0.01" required
                                   value="<?php echo e(number_format((float)$proof['amount'], 2, '.', '')); ?>"
                                   class="form-control" style="margin-bottom:0;">
                        </div>

                        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:12px;">
                            <div>
                                <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Date *</label>
                                <input type="date" name="payment_date" required
                                       value="<?php echo date('Y-m-d'); ?>"
                                       class="form-control" style="margin-bottom:0;">
                            </div>
                            <div>
                                <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Method *</label>
                                <select name="payment_method" required class="form-control" style="margin-bottom:0;">
                                    <?php foreach (['BANK_TRANSFER' => 'Bank Transfer', 'ONLINE_TRANSFER' => 'Online Transfer', 'CASH' => 'Cash', 'CARD' => 'Card', 'E_WALLET' => 'E-Wallet', 'OTHER' => 'Other'] as $val => $label): ?>
                                        <option value="<?php echo $val; ?>" <?php echo $val === 'BANK_TRANSFER' ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div style="margin-bottom:12px;">
                            <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Reference No.</label>
                            <input type="text" name="reference_no" maxlength="100"
                                   placeholder="Bank reference / transaction ID"
                                   class="form-control" style="margin-bottom:0;">
                        </div>

                        <div style="margin-bottom:14px;">
                            <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Note to student (optional)</label>
                            <input type="text" name="admin_notes" maxlength="255"
                                   placeholder="e.g. Verified via Maybank statement"
                                   class="form-control" style="margin-bottom:0;">
                        </div>

                        <button type="submit" class="primary-btn" style="width:100%;background:var(--success);"
                                onclick="return confirm('Approve this proof and record the payment?');">
                            ✓ Approve & Record Payment
                        </button>
                    </form>
                </div>

                <!-- Reject form -->
                <div class="content-card" style="border-left:3px solid var(--danger);">
                    <h3 style="margin:0 0 14px;color:var(--danger);">Reject Submission</h3>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="action" value="reject">

                        <div style="margin-bottom:14px;">
                            <label style="font-size:12px;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;color:var(--text-muted);display:block;margin-bottom:5px;">Reason for rejection *</label>
                            <textarea name="admin_notes" required rows="3" maxlength="500"
                                      placeholder="e.g. Receipt is blurry, please re-upload. / Amount doesn't match."
                                      class="form-control" style="margin-bottom:0;resize:vertical;"></textarea>
                        </div>

                        <button type="submit" class="primary-btn" style="width:100%;background:var(--danger);"
                                onclick="return confirm('Reject this proof? The student will see your reason.');">
                            ✕ Reject Submission
                        </button>
                    </form>
                </div>

                <?php else: ?>

                <!-- Already reviewed -->
                <div class="content-card">
                    <h3 style="margin:0 0 8px;font-size:14px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);">Review Decision</h3>
                    <p style="margin:0 0 8px;"><?php echo proof_status_pill($proof['status']); ?></p>
                    <?php if (!empty($proof['admin_notes'])): ?>
                        <p style="margin:0;font-size:14px;"><?php echo nl2br(e($proof['admin_notes'])); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($proof['reviewed_at'])): ?>
                        <p style="margin:8px 0 0;font-size:12px;color:var(--text-muted);">
                            Reviewed <?php echo e(date('j M Y, g:ia', strtotime($proof['reviewed_at']))); ?>
                        </p>
                    <?php endif; ?>
                </div>

                <?php endif; ?>

                <a href="proofs.php?status=<?php echo e($proof['status']); ?>" style="font-size:13px;text-align:center;">
                    ← Back to proof list
                </a>

            </div>
        </div>

    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
