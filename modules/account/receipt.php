<?php
/**
 * Printable payment receipt.
 *
 * Lives under modules/account/ because it is one of the few pages BOTH an admin
 * and a student open — the same convention profile.php already follows. The
 * body is receipt_body_html(), the identical markup the emailed receipt uses,
 * so a printed copy and an emailed one can never disagree.
 *
 * WHO MAY SEE IT
 *   SUPER_ADMIN / ADMIN  any receipt
 *   BRANCH_ADMIN         receipts for students based at their own branch
 *   STUDENT              only receipts for their own student record
 *   anyone else          nothing
 * The ownership check compares the signed-in user against the student on the
 * transaction, so a student changing ?id= in the address bar gets the same
 * "not found" as a receipt number that does not exist — deliberately identical,
 * so the page cannot be used to probe which ids are real.
 */

require_once __DIR__ . '/../../includes/auth.php';
require_login();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/receipt.php';

$db  = new Database();
$pdo = $db->connect();

$transactionId = (int)($_GET['id'] ?? 0);
$receipt       = $transactionId > 0 ? receipt_load($pdo, $transactionId) : null;

// A refund is not a receipt — same rule the emailer applies.
if ($receipt && (float)$receipt['amount'] <= 0) {
    $receipt = null;
}

$role      = current_user_role();
$isStaff   = is_admin_role($role);
$canView   = false;

if ($receipt) {
    if ($isStaff) {
        // A branch admin is staff, but only for their own branch's students —
        // a receipt for anywhere else reads as "not found", the same answer a
        // made-up id gets, so this can't be used to probe which ids are real.
        $canView = student_in_branch_scope($pdo, (int)$receipt['student_id']);
    } elseif ($role === ROLE_STUDENT) {
        $own = $pdo->prepare("SELECT id FROM students WHERE user_id = :uid LIMIT 1");
        $own->execute(['uid' => $_SESSION['user_id'] ?? 0]);
        $canView = ((int)$own->fetchColumn() === (int)$receipt['student_id']);
    }
}

if (!$canView) {
    // One message for "no such receipt" and "not yours".
    render_error_page('That receipt could not be found.', 404);
}

$receiptNo = receipt_number($transactionId);
$pageTitle = 'Receipt ' . $receiptNo;
$cssVersion = @filemtime(__DIR__ . '/../../assets/css/style.css') ?: time();
$backUrl = $isStaff
    ? BASE_URL . '/modules/admin/billing/view.php?id=' . (int)$receipt['billing_id']
    : BASE_URL . '/modules/student/payments/view.php?id=' . (int)$receipt['billing_id'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo e($pageTitle); ?> | <?php echo APP_NAME; ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/style.css?v=<?php echo $cssVersion; ?>">
    <style>
        /* Standalone page: no sidebar, no chrome — what you see is what prints. */
        body { background: var(--input-bg, #f4f1ec); margin: 0; padding: 28px 16px; }
        .rcpt-sheet {
            max-width: 700px; margin: 0 auto; background: #fff;
            border: 1px solid var(--border-light, #e6e1d8); border-radius: 12px;
            padding: 36px 40px 40px;
        }
        .rcpt-head {
            display: flex; justify-content: space-between; align-items: flex-start;
            gap: 20px; flex-wrap: wrap;
            border-bottom: 2px solid var(--primary, #8b451e); padding-bottom: 16px; margin-bottom: 24px;
        }
        .rcpt-org { font-family: 'Playfair Display', Georgia, serif; font-size: 22px; color: var(--primary, #8b451e); margin: 0; }
        .rcpt-kind { text-align: right; }
        .rcpt-kind h2 { margin: 0; font-size: 17px; letter-spacing: .12em; text-transform: uppercase; color: #6d584a; }
        .rcpt-no { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 18px; font-weight: 700; }
        .rcpt-foot { margin-top: 30px; padding-top: 16px; border-top: 1px dashed var(--border-light, #e6e1d8); font-size: 12.5px; color: #8a8170; }
        .rcpt-actions { max-width: 700px; margin: 18px auto 0; display: flex; gap: 10px; flex-wrap: wrap; }

        @media print {
            /* The sheet is the document; everything else is screen furniture. */
            body { background: #fff; padding: 0; }
            .rcpt-sheet { border: 0; border-radius: 0; max-width: none; padding: 0; }
            .rcpt-actions { display: none !important; }
            @page { margin: 18mm; }
        }
    </style>
</head>
<body>

<div class="rcpt-sheet">
    <div class="rcpt-head">
        <div>
            <h1 class="rcpt-org"><?php echo e(APP_NAME); ?></h1>
            <p style="margin:4px 0 0;font-size:13px;color:#8a8170;">Official payment receipt</p>
        </div>
        <div class="rcpt-kind">
            <h2>Receipt</h2>
            <div class="rcpt-no"><?php echo e($receiptNo); ?></div>
        </div>
    </div>

    <?php echo receipt_body_html($receipt); ?>

    <div class="rcpt-foot">
        This receipt was generated by <?php echo e(APP_NAME); ?> and is valid without a signature.
        Please quote <strong><?php echo e($receiptNo); ?></strong> in any query about this payment.
    </div>
</div>

<div class="rcpt-actions">
    <button type="button" class="primary-btn" onclick="window.print();">Print this receipt</button>
    <?php if ($isStaff): ?>
        <a class="btn-dark" href="<?php echo BASE_URL; ?>/modules/admin/billing/official-receipt.php?id=<?php echo (int)$transactionId; ?>">Print official receipt</a>
    <?php endif; ?>
    <a class="btn-dark" href="<?php echo e($backUrl); ?>">Back to the payment record</a>
</div>

</body>
</html>
