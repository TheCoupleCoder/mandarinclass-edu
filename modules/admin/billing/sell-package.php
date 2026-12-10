<?php
$pageTitle = 'Take payment';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db  = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);        // DDL — outside any transaction
ensure_packages_schema($pdo);         // DDL
ensure_credits_schema($pdo);          // DDL
ensure_package_billing_columns($pdo); // DDL
ensure_deposits_schema($pdo);         // DDL

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId     = (int)($_POST['student_id'] ?? 0);

    // Branch admin: only students based at their own branch.
    require_student_branch_access($pdo, $studentId);

    // "Other": a custom number of credits at one of the level's per-class
    // prices, for top-ups that don't match a 4/8/10-class package.
    $isCustom      = ($_POST['package_id'] ?? '') === 'other';
    // "Fees only": no package and no credits — just one-time fees and/or a
    // deposit (e.g. buying materials or an HSK exam on its own).
    $isFeesOnly    = ($_POST['package_id'] ?? '') === 'none';
    $packageId     = ($isCustom || $isFeesOnly) ? 0 : (int)($_POST['package_id'] ?? 0);
    $customLevelId = (int)($_POST['custom_level_id'] ?? 0);
    $customCredits = (int)($_POST['custom_credits'] ?? 0);
    $ratePackageId = (int)($_POST['custom_rate_package_id'] ?? 0);
    $period        = trim($_POST['period'] ?? '');          // YYYY-MM
    $paymentDate   = datetime_from_date_input($_POST['payment_date'] ?? null);
    $paymentMethod = $_POST['payment_method'] ?? 'CASH';
    $referenceNo   = trim($_POST['reference_no'] ?? '');
    $remarks       = trim($_POST['remarks'] ?? '');

    $chargeDeposit  = isset($_POST['charge_deposit']);
    $depositFeeId   = (int)($_POST['deposit_fee_id'] ?? 0);
    $depositAmount  = trim($_POST['deposit_amount'] ?? '') !== '' ? (float)$_POST['deposit_amount'] : 0.0;

    // Optional one-time fees (registration, materials, exams…) ticked on the
    // form, each with an amount staff may adjust: [fee id => amount].
    $extraFees = [];
    foreach ((array)($_POST['fee_ids'] ?? []) as $fid) {
        $fid = (int)$fid;
        if ($fid > 0) {
            $extraFees[$fid] = round((float)($_POST['fee_amount'][$fid] ?? 0), 2);
        }
    }
    $badFeeAmount = count(array_filter($extraFees, fn($a) => $a <= 0)) > 0;

    if ($studentId <= 0 || (!$isCustom && !$isFeesOnly && $packageId <= 0)) {
        $error = 'Please choose a student and a package.';
    } elseif (!in_array($paymentMethod, ['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'], true)) {
        $error = 'Please choose how they paid.';
    } elseif ($isFeesOnly && !$extraFees && !$chargeDeposit) {
        $error = 'For "Fees only", tick at least one one-time fee or the deposit.';
    } elseif ($isCustom && ($customCredits < 1 || $customCredits > 200)) {
        $error = 'For "Other", enter how many credits the student wants (1 to 200).';
    } elseif (!preg_match('/^\d{4}-\d{2}$/', $period)) {
        $error = 'Please choose a valid billing month.';
    } elseif ($chargeDeposit && ($depositFeeId <= 0 || $depositAmount <= 0)) {
        $error = 'Please choose a deposit fee and enter an amount greater than 0.';
    } elseif ($badFeeAmount) {
        $error = 'Each ticked one-time fee needs an amount greater than 0.';
    } else {
        $pkg = false;
        if ($isFeesOnly) {
            $pkg = ['id' => null, 'level_id' => null, 'class_count' => 0, 'monthly_price' => 0, 'label' => 'One-time fees'];
        } elseif ($isCustom) {
            // The price per class comes from one of the level's active packages
            // (Settings › Prices & packages), so a custom sale can't invent one.
            $rateStmt = $pdo->prepare("
                SELECT pk.label, pk.price_per_class
                FROM packages pk
                WHERE pk.id = :id AND pk.level_id = :l AND pk.status = 'ACTIVE'
                LIMIT 1
            ");
            $rateStmt->execute(['id' => $ratePackageId, 'l' => $customLevelId]);
            $ratePkg = $rateStmt->fetch();
            if (!$ratePkg || (float)$ratePkg['price_per_class'] <= 0) {
                $error = 'Please choose which package price to use for this level.';
            } else {
                $customRate = round((float)$ratePkg['price_per_class'], 2);
                $pkg = [
                    'id'            => null,
                    'level_id'      => $customLevelId,
                    'class_count'   => $customCredits,
                    'monthly_price' => round($customCredits * $customRate, 2),
                    'label'         => 'Other: ' . $customCredits . ' class' . ($customCredits === 1 ? '' : 'es')
                        . ' × RM' . number_format($customRate, 2)
                        . ' (' . $ratePkg['label'] . ' rate)',
                ];
            }
        } else {
            $pkgStmt = $pdo->prepare("
                SELECT pk.id, pk.level_id, pk.monthly_price, pk.class_count, pk.label
                FROM packages pk
                WHERE pk.id = :id AND pk.status = 'ACTIVE'
                LIMIT 1
            ");
            $pkgStmt->execute(['id' => $packageId]);
            $pkg = $pkgStmt->fetch();
            if (!$pkg) {
                $error = 'That package is not available.';
            }
        }

        if ($pkg && $error === '') {
            $periodStart = $period . '-01';
            $periodEnd   = date('Y-m-t', strtotime($periodStart));
            $amount      = (float)$pkg['monthly_price'];

            try {
                $receiptTxnIds = [];
                $pdo->beginTransaction();

                $newId = null;
                if (!$isFeesOnly) {
                // Upsert the subscription (one package per level per month).
                // A custom "Other" sale is a top-up, not a monthly package, so
                // it leaves the month's subscription alone.
                $subscriptionId = null;
                if (!$isCustom) {
                    $pdo->prepare("
                        INSERT INTO student_subscriptions
                            (student_id, package_id, level_id, period, created_by)
                        VALUES
                            (:s, :p, :l, :period, :by)
                        ON DUPLICATE KEY UPDATE
                            package_id = VALUES(package_id),
                            status     = 'ACTIVE'
                    ")->execute([
                        's'      => $studentId,
                        'p'      => $packageId,
                        'l'      => (int)$pkg['level_id'],
                        'period' => $period,
                        'by'     => $_SESSION['user_id'] ?? null,
                    ]);

                    $subStmt = $pdo->prepare("
                        SELECT id FROM student_subscriptions
                        WHERE student_id = :s AND level_id = :l AND period = :period
                        LIMIT 1
                    ");
                    $subStmt->execute(['s' => $studentId, 'l' => (int)$pkg['level_id'], 'period' => $period]);
                    $subscriptionId = (int)$subStmt->fetchColumn();
                }

                // Invoice is recorded already paid in full — payment happens
                // physically at the centre, so there is no separate unpaid state.
                // A student may buy the same package (or level) more than once in
                // the same month — each purchase is its own invoice/credit grant,
                // so there is no dedupe check here.
                $pdo->prepare("
                    INSERT INTO student_class_payments (
                        student_id, class_id, package_id, subscription_id, level_id, item_label,
                        billing_period_start, billing_period_end,
                        fee_type, amount_due, amount_paid, payment_status, due_date
                    ) VALUES (
                        :student_id, NULL, :package_id, :subscription_id, :level_id, :item_label,
                        :start, :end,
                        'MONTHLY', :amount_due, :amount_paid, 'PAID', NULL
                    )
                ")->execute([
                    'student_id'      => $studentId,
                    'package_id'      => $isCustom ? null : $packageId,
                    'subscription_id' => $subscriptionId,
                    'level_id'        => (int)$pkg['level_id'],
                    'item_label'      => $isCustom ? $pkg['label'] : null,
                    'start'           => $periodStart,
                    'end'             => $periodEnd,
                    'amount_due'      => $amount,
                    'amount_paid'     => $amount,
                ]);
                $newId = (int)$pdo->lastInsertId();

                $pdo->prepare("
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
                ")->execute([
                    'student_class_payment_id' => $newId,
                    'payment_date'             => $paymentDate,
                    'amount'                   => $amount,
                    'payment_method'           => $paymentMethod,
                    'reference_no'             => $referenceNo,
                    'remarks'                  => $remarks,
                ]);
                $receiptTxnIds[] = (int)$pdo->lastInsertId();

                if ($isCustom) {
                    credit_record($pdo, $studentId, (int)$pkg['level_id'], (int)$pkg['class_count'], 'PURCHASE', [
                        'source_type' => 'payment',
                        'source_id'   => $newId,
                        'note'        => 'Custom credits sale: ' . $pkg['label'] . ' (' . $periodStart . ')',
                    ]);
                } else {
                    credit_grant_from_package($pdo, $studentId, $packageId, [
                        'source_type' => 'payment',
                        'source_id'   => $newId,
                        'note'        => 'Auto-grant on package sale (' . $periodStart . ')',
                    ]);
                }
                } // end !$isFeesOnly

                // Optional add-on: charge a refundable deposit alongside the
                // package, paid immediately (same as the package line above).
                $depositCharged = false;
                if ($chargeDeposit) {
                    $depFeeStmt = $pdo->prepare("SELECT id, name FROM fee_catalog WHERE id = :id AND category = 'DEPOSIT' AND status = 'ACTIVE' LIMIT 1");
                    $depFeeStmt->execute(['id' => $depositFeeId]);
                    $depFee = $depFeeStmt->fetch();

                    if ($depFee) {
                        $pdo->prepare("
                            INSERT INTO student_class_payments (
                                student_id, class_id, package_id, level_id, item_label, fee_catalog_id,
                                billing_period_start, billing_period_end,
                                fee_type, amount_due, amount_paid, payment_status, due_date
                            ) VALUES (
                                :student_id, NULL, NULL, NULL, :label, :fee_id,
                                :start, :end,
                                'ONE_TIME', :amount_due, :amount_paid, 'PAID', NULL
                            )
                        ")->execute([
                            'student_id'  => $studentId,
                            'label'       => $depFee['name'],
                            'fee_id'      => $depFee['id'],
                            'start'       => $periodStart,
                            'end'         => $periodEnd,
                            'amount_due'  => $depositAmount,
                            'amount_paid' => $depositAmount,
                        ]);
                        $depositPaymentId = (int)$pdo->lastInsertId();

                        $pdo->prepare("
                            INSERT INTO payment_transactions (
                                student_class_payment_id, payment_date, amount,
                                payment_method, reference_no, remarks
                            ) VALUES (
                                :payment_id, :payment_date, :amount,
                                :payment_method, :reference_no, :remarks
                            )
                        ")->execute([
                            'payment_id'     => $depositPaymentId,
                            'payment_date'   => $paymentDate,
                            'amount'         => $depositAmount,
                            'payment_method' => $paymentMethod,
                            'reference_no'   => $referenceNo,
                            'remarks'        => $remarks,
                        ]);
                        $receiptTxnIds[] = (int)$pdo->lastInsertId();

                        deposit_charge($pdo, $studentId, $depositPaymentId, $depositAmount, $paymentDate);
                        $depositCharged = true;
                    }
                }

                // Optional one-time fees, each its own paid line + receipt.
                $feesCharged = [];
                if ($extraFees) {
                    $feeRows = $pdo->query("
                        SELECT id, name FROM fee_catalog
                        WHERE status = 'ACTIVE' AND category <> 'DEPOSIT'
                          AND id IN (" . implode(',', array_map('intval', array_keys($extraFees))) . ")
                    ")->fetchAll();
                    $feeLine = $pdo->prepare("
                        INSERT INTO student_class_payments (
                            student_id, class_id, package_id, level_id, item_label, fee_catalog_id,
                            billing_period_start, billing_period_end,
                            fee_type, amount_due, amount_paid, payment_status, due_date
                        ) VALUES (
                            :student_id, NULL, NULL, NULL, :label, :fee_id,
                            :start, :end,
                            'ONE_TIME', :amount, :amount_paid, 'PAID', NULL
                        )
                    ");
                    $feeTxn = $pdo->prepare("
                        INSERT INTO payment_transactions (
                            student_class_payment_id, payment_date, amount,
                            payment_method, reference_no, remarks
                        ) VALUES (
                            :payment_id, :payment_date, :amount,
                            :payment_method, :reference_no, :remarks
                        )
                    ");
                    foreach ($feeRows as $fr) {
                        $feeAmt = $extraFees[(int)$fr['id']];
                        $feeLine->execute([
                            'student_id'  => $studentId,
                            'label'       => $fr['name'],
                            'fee_id'      => $fr['id'],
                            'start'       => $periodStart,
                            'end'         => $periodEnd,
                            'amount'      => $feeAmt,
                            'amount_paid' => $feeAmt,
                        ]);
                        $feeTxn->execute([
                            'payment_id'     => (int)$pdo->lastInsertId(),
                            'payment_date'   => $paymentDate,
                            'amount'         => $feeAmt,
                            'payment_method' => $paymentMethod,
                            'reference_no'   => $referenceNo,
                            'remarks'        => $remarks,
                        ]);
                        $receiptTxnIds[] = (int)$pdo->lastInsertId();
                        $feesCharged[$fr['name']] = $feeAmt;
                    }
                }
                $feesText = '';
                foreach ($feesCharged as $fn => $fa) {
                    $feesText .= ($feesText === '' ? '' : ', ') . $fn . ' RM' . number_format($fa, 2);
                }

                if (!$receiptTxnIds) {
                    // Fees only, but every ticked fee had been switched off meanwhile.
                    throw new RuntimeException('Nothing to record.');
                }

                $pdo->commit();

                // One receipt per payment taken — the package and, when it was
                // charged, the deposit are two separate movements of money.
                foreach ($receiptTxnIds as $rid) {
                    send_payment_receipt($pdo, $rid);
                }

                $saleLines = [];
                if (!$isFeesOnly) {
                    $saleLines[] = ['Package', '—', $pkg['label'] . ' · ' . audit_money($amount) . ' · ' . (int)$pkg['class_count'] . ' credits'];
                }
                if ($depositCharged) {
                    $saleLines[] = ['Deposit', '—', audit_money($depositAmount)];
                }
                if ($feesText !== '') {
                    $saleLines[] = ['One-time fees', '—', $feesText];
                }
                $saleLines[] = ['Paid by', '—', audit_words($paymentMethod)];
                audit_log('SELL_PACKAGE', 'BILLING',
                    ($isFeesOnly ? 'Took a fees-only payment' : 'Sold "' . $pkg['label'] . '"') . ' for ' . $period
                    . ' (receipt #' . implode(', #', $receiptTxnIds) . ')',
                    ['entity' => ['student', $studentId], 'changes' => $saleLines]);

                // Best-effort notification. send_email() never throws and
                // no-ops when mail isn't configured.
                $studentStmt = $pdo->prepare("
                    SELECT u.full_name, u.email
                    FROM students s INNER JOIN users u ON s.user_id = u.id
                    WHERE s.id = :id LIMIT 1
                ");
                $studentStmt->execute(['id' => $studentId]);
                $studentRow = $studentStmt->fetch();
                if (!$isFeesOnly && $studentRow && !empty($studentRow['email'])) {
                    $body = '<p>Hi ' . e($studentRow['full_name']) . ',</p>'
                        . '<p>We have received your payment of <strong>RM' . number_format($amount, 2)
                        . '</strong> for <strong>' . e($pkg['label']) . '</strong>.</p>'
                        . '<p><strong>Your class credits have been added to your account.</strong> You can spend them by attending classes at this level.</p>'
                        . '<p>Thank you!</p>';
                    send_email(
                        $studentRow['email'],
                        $studentRow['full_name'],
                        'Payment received — ' . $pkg['label'],
                        email_layout('Payment Received', $body),
                        ['related_type' => 'payment', 'related_id' => $newId]
                    );
                }

                $successReceiptIds = implode(',', array_map('intval', $receiptTxnIds));
                $collected = $amount + ($depositCharged ? $depositAmount : 0) + array_sum($feesCharged);
                $success = 'Payment recorded (RM' . number_format($collected, 2)
                    . '). ' . ($isFeesOnly ? 'No class credits (fees only).' : (int)$pkg['class_count'] . ' credits have been granted.')
                    . ($depositCharged ? ' Deposit of RM' . number_format($depositAmount, 2) . ' also charged and recorded as held.' : '')
                    . ($feesText !== '' ? ' One-time fees also paid: ' . $feesText . '.' : '');
            } catch (PDOException | RuntimeException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = $e instanceof RuntimeException
                    ? 'Those fees are no longer available. Please refresh and try again.'
                    : 'Failed to record the package sale. Please try again.';
            }
        }
    }
}

// Branch admin: only students based at their own branch.
$students = picker_students($pdo);

// Which of these students already hold a deposit — surfaced client-side as a
// heads-up when picking a student, so staff don't charge a second deposit by
// mistake. One aggregate query rather than one lookup per student.
$heldDeposits = $pdo->query("
    SELECT student_id, COUNT(*) AS n, SUM(amount) AS total
    FROM student_deposits
    WHERE status = 'HELD'
    GROUP BY student_id
")->fetchAll();
$heldDepositsByStudent = [];
foreach ($heldDeposits as $hd) {
    $heldDepositsByStudent[(int)$hd['student_id']] = [
        'count' => (int)$hd['n'],
        'total' => (float)$hd['total'],
    ];
}

$depositFees = deposit_fee_catalog_options($pdo);
$oneTimeFees = $pdo->query("
    SELECT id, name, category, amount FROM fee_catalog
    WHERE status = 'ACTIVE' AND category <> 'DEPOSIT'
    ORDER BY FIELD(category, 'REGISTRATION', 'MATERIALS', 'EXAM', 'OTHER'), name
")->fetchAll();
$postedFeeIds = array_map('intval', (array)($_POST['fee_ids'] ?? []));
if ($success) {
    $postedFeeIds = [];
}

$packages = $pdo->query("
    SELECT pk.id, pk.level_id, pk.label, pk.class_count, pk.monthly_price, pk.price_per_class,
           l.name AS level_name, p.name AS programme_name
    FROM packages pk
    INNER JOIN levels     l ON pk.level_id  = l.id
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE pk.status = 'ACTIVE'
    ORDER BY p.name, l.sort_order, l.name, pk.class_count
")->fetchAll();

// Packages grouped by level, so the picker is "choose a level, then a price
// card" instead of one long flat dropdown of every package in the school.
$levelGroups = [];
foreach ($packages as $pk) {
    $lid = (int)$pk['level_id'];
    if (!isset($levelGroups[$lid])) {
        $levelGroups[$lid] = [
            'label'    => $pk['programme_name'] . ' · ' . $pk['level_name'],
            'packages' => [],
        ];
    }
    $levelGroups[$lid]['packages'][] = $pk;
}

// Each level's packages and their price per class, exactly as set in
// Settings › Prices & packages. "Other" lets the admin pick which package's
// per-class price applies to the custom number of credits.
$ratesByLevel = [];
foreach ($packages as $pk) {
    $rate = round((float)$pk['price_per_class'], 2);
    if ($rate > 0) {
        $ratesByLevel[(int)$pk['level_id']][] = [
            'id'    => (int)$pk['id'],
            'label' => $pk['label'],
            'rate'  => $rate,
        ];
    }
}

// Re-select whatever the admin had picked if the form is redisplaying after
// a validation error (e.g. duplicate invoice), so they don't lose their work.
$postedIsCustom  = ($_POST['package_id'] ?? '') === 'other';
$postedFeesOnly  = !$success && ($_POST['package_id'] ?? '') === 'none';
$postedPackageId = $postedIsCustom ? 0 : (int)($_POST['package_id'] ?? 0);
$postedLevelId   = $postedIsCustom && isset($levelGroups[(int)($_POST['custom_level_id'] ?? 0)])
    ? (int)$_POST['custom_level_id'] : 0;
foreach ($packages as $pk) {
    if ((int)$pk['id'] === $postedPackageId) {
        $postedLevelId = (int)$pk['level_id'];
        break;
    }
}
// Take payment (redesign): a student can be pre-chosen from their page or the
// Students list (?student_id=). Their current level opens first, their unpaid
// bills and held deposit are shown, and a brand-new student (?new=1) gets the
// refundable deposit ticked by default.
$preStudentId = (int)($_POST['student_id'] ?? $_GET['student_id'] ?? 0);
$preStudent = null;
$preUnpaid = [];
$preLevel = null;
$preBalance = null;
if ($preStudentId > 0 && student_in_branch_scope($pdo, $preStudentId)) {
    $ps = $pdo->prepare("SELECT s.id, s.student_code, u.full_name FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :id");
    $ps->execute(['id' => $preStudentId]);
    $preStudent = $ps->fetch() ?: null;
    if ($preStudent) {
        $preLevel = student_current_level($pdo, $preStudentId);
        $preBalance = $preLevel ? credit_balance($pdo, $preStudentId, (int)$preLevel['level_id']) : null;
        $pu = $pdo->prepare("
            SELECT scp.id, scp.amount_due, scp.amount_paid, scp.payment_status, scp.package_id, scp.item_label, " . billing_item_columns() . "
            FROM student_class_payments scp " . billing_item_joins() . "
            WHERE scp.student_id = :s AND scp.payment_status IN ('UNPAID', 'PARTIAL')
            ORDER BY scp.due_date, scp.id
        ");
        $pu->execute(['s' => $preStudentId]);
        $preUnpaid = $pu->fetchAll();
    }
}
if (!$postedLevelId && $preLevel && isset($levelGroups[(int)$preLevel['level_id']])) {
    $postedLevelId = (int)$preLevel['level_id'];
}
$preTickDeposit = isset($_POST['charge_deposit']) || ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_GET['new'])
    && empty($heldDepositsByStudent[$preStudentId]));

$activeLevelId = $postedLevelId ?: (int)(array_key_first($levelGroups) ?? 0);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Payments', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Take payment'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Take payment</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card sell-package-card">
            <?php if ($success): ?>
                <div class="alert-success sp-done">
                    <span><?php echo e($success); ?></span>
                    <?php if (!empty($successReceiptIds)): ?>
                        <span class="rd-row" style="gap:8px;margin-top:10px;">
                            <a class="rd-btn rd-btn-primary" href="official-receipt.php?ids=<?php echo e($successReceiptIds); ?>" target="_blank" rel="noopener">Print official receipt</a>
                            <a class="rd-btn rd-btn-ghost" href="sell-package.php">Take another payment</a>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <div class="rd-row rd-between" style="margin-bottom:6px;">
                <div class="rd-row rd-small">
                    <span class="rd-muted">Collecting later instead?</span>
                    <a href="generate-packages.php">Send a package bill</a> ·
                    <a href="first-invoice.php<?php echo $preStudent ? '?student_id=' . (int)$preStudent['id'] : ''; ?>">New student's first bill</a>
                </div>
            </div>

            <?php if ($preStudent): ?>
            <div class="rd-panel" style="margin:6px 0 18px;display:block;">
                <div class="rd-row rd-between">
                    <strong><?php echo e($preStudent['full_name']); ?> <span class="rd-muted">(<?php echo e($preStudent['student_code']); ?>)</span></strong>
                    <a class="rd-small" href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$preStudent['id']; ?>">Open student page</a>
                </div>
                <div class="rd-row" style="margin-top:8px;gap:8px;">
                    <span class="rd-tag rd-tag-neutral">Level: <?php echo e($preLevel ? $preLevel['programme_name'] . ' · ' . $preLevel['level_name'] : 'not set'); ?></span>
                    <?php if ($preBalance !== null): ?><span class="rd-tag <?php echo $preBalance < 0 ? 'rd-tag-bad' : 'rd-tag-ok'; ?>"><?php echo $preBalance < 0 ? 'Owes ' . (-$preBalance) . ' classes — a package covers these first' : $preBalance . ' credits left'; ?></span><?php endif; ?>
                    <span class="rd-tag <?php echo !empty($heldDepositsByStudent[(int)$preStudent['id']]) ? 'rd-tag-ok' : 'rd-tag-warn'; ?>"><?php echo !empty($heldDepositsByStudent[(int)$preStudent['id']]) ? 'Deposit held' : 'No deposit yet'; ?></span>
                </div>
                <?php if ($preUnpaid): ?>
                    <div style="margin-top:12px;"><strong class="rd-small">Unpaid bills</strong>
                    <?php foreach ($preUnpaid as $ub): ?>
                        <div class="rd-row rd-between" style="padding:6px 0;border-top:1px solid #eadfd3;font-size:14px;">
                            <span><?php echo e(billing_item_label($ub)); ?> — <strong>RM <?php echo number_format((float)$ub['amount_due'] - (float)$ub['amount_paid'], 2); ?></strong> left</span>
                            <a class="rd-btn rd-btn-primary rd-btn-sm" href="record-payment.php?id=<?php echo (int)$ub['id']; ?>">Record payment</a>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if (empty($students) || empty($packages)): ?>
                <p class="muted-text">
                    <?php echo empty($students) ? 'No active students. ' : ''; ?>
                    <?php echo empty($packages) ? 'No active packages — set them up under Packages first.' : ''; ?>
                </p>
            <?php else: ?>
            <form method="post" id="sell-package-form">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <div class="sp-step">
                    <span class="sp-step-label">1 · Who is paying</span>
                    <select name="student_id" id="sp-student-select" required class="form-control">
                        <option value="">-- Select Student --</option>
                        <?php foreach ($students as $st): ?>
                            <option value="<?php echo e($st['id']); ?>"
                                <?php echo ($preStudentId === (int)$st['id']) ? 'selected' : ''; ?>>
                                <?php echo e($st['full_name']); ?> (<?php echo e($st['student_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p id="sp-deposit-notice" class="sp-deposit-notice" hidden></p>
                </div>

                <div class="sp-step">
                    <span class="sp-step-label">2 · What are they buying</span>
                    <select id="sp-level-select" name="custom_level_id" class="form-control">
                        <?php foreach ($levelGroups as $lid => $grp): ?>
                            <option value="<?php echo $lid; ?>" <?php echo $lid === $activeLevelId ? 'selected' : ''; ?>>
                                <?php echo e($grp['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <?php foreach ($levelGroups as $lid => $grp): $isActive = $lid === $activeLevelId; ?>
                    <div class="sp-package-cards" data-level="<?php echo $lid; ?>" <?php echo $isActive ? '' : 'hidden'; ?>>
                        <?php foreach ($grp['packages'] as $pk):
                            $checked = (int)$pk['id'] === $postedPackageId;
                        ?>
                        <label class="sp-package-card">
                            <input type="radio" name="package_id" value="<?php echo e($pk['id']); ?>"
                                   data-price="<?php echo e(number_format((float)$pk['monthly_price'], 2, '.', '')); ?>"
                                   data-credits="<?php echo (int)$pk['class_count']; ?>"
                                   data-label="<?php echo e($pk['label']); ?>"
                                   <?php echo $checked ? 'checked' : ''; ?>
                                   <?php echo $isActive ? 'required' : 'disabled'; ?>>
                            <span class="sp-package-count"><?php echo (int)$pk['class_count']; ?> classes<br>/ month</span>
                            <span class="sp-package-price">RM<?php echo number_format((float)$pk['monthly_price'], 2); ?></span>
                            <span class="sp-package-credits"><?php echo (int)$pk['class_count']; ?> credits</span>
                        </label>
                        <?php endforeach; ?>
                        <?php if (!empty($ratesByLevel[$lid])): ?>
                        <label class="sp-package-card sp-package-card-other">
                            <input type="radio" name="package_id" value="other" data-custom="1"
                                   <?php echo ($postedIsCustom && $isActive) ? 'checked' : ''; ?>
                                   <?php echo $isActive ? 'required' : 'disabled'; ?>>
                            <span class="sp-package-count">Other<br>amount</span>
                            <span class="sp-package-price">Custom</span>
                            <span class="sp-package-credits">you choose</span>
                        </label>
                        <?php endif; ?>
                        <?php if ($oneTimeFees || $depositFees): ?>
                        <label class="sp-package-card sp-package-card-other">
                            <input type="radio" name="package_id" value="none" data-none="1"
                                   <?php echo ($postedFeesOnly && $isActive) ? 'checked' : ''; ?>
                                   <?php echo $isActive ? 'required' : 'disabled'; ?>>
                            <span class="sp-package-count">No package</span>
                            <span class="sp-package-price">Fees only</span>
                            <span class="sp-package-credits">no credits</span>
                        </label>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>

                    <div id="sp-custom-fields" class="sp-inline-fields sp-custom-fields" <?php echo $postedIsCustom ? '' : 'hidden'; ?>>
                        <label class="sp-inline-field">
                            <span>How many credits?</span>
                            <input type="number" name="custom_credits" id="sp-custom-credits" min="1" max="200" step="1"
                                   class="form-control" placeholder="e.g. 10"
                                   value="<?php echo e($_POST['custom_credits'] ?? ''); ?>">
                        </label>
                        <label class="sp-inline-field">
                            <span>Use the price of</span>
                            <select name="custom_rate_package_id" id="sp-custom-rate" class="form-control"
                                    data-selected="<?php echo e($_POST['custom_rate_package_id'] ?? ''); ?>"></select>
                        </label>
                    </div>
                </div>

                <div class="sp-step">
                    <span class="sp-step-label">3 · How did they pay</span>

                    <div class="sp-method-row">
                        <?php foreach (['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'] as $method): ?>
                        <label class="sp-method-pill">
                            <input type="radio" name="payment_method" value="<?php echo $method; ?>"
                                <?php echo ($_POST['payment_method'] ?? 'CASH') === $method ? 'checked' : ''; ?>>
                            <?php echo ucwords(strtolower(str_replace('_', ' ', $method))); ?>
                        </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="sp-inline-fields">
                        <label class="sp-inline-field">
                            <span>Billing month</span>
                            <input type="month" name="period" required class="form-control"
                                   value="<?php echo e($_POST['period'] ?? app_today('Y-m')); ?>">
                        </label>
                        <label class="sp-inline-field">
                            <span>Payment date</span>
                            <input type="date" name="payment_date" required class="form-control"
                                   value="<?php echo e($_POST['payment_date'] ?? app_today()); ?>">
                        </label>
                    </div>

                    <details class="form-section">
                        <summary>Reference or remarks (optional)</summary>
                        <label>Reference No.</label>
                        <input name="reference_no" class="form-control" value="<?php echo e($_POST['reference_no'] ?? ''); ?>">

                        <label>Remarks</label>
                        <textarea name="remarks" rows="3" class="form-control-lg"><?php echo e($_POST['remarks'] ?? ''); ?></textarea>
                    </details>
                </div>

                <?php if ($oneTimeFees): ?>
                <div class="sp-step">
                    <span class="sp-step-label">4 · One-time fees (optional)</span>
                    <details class="sp-fees-box" id="sp-fees-box" <?php echo ($postedFeeIds || $postedFeesOnly) ? 'open' : ''; ?>>
                    <summary class="sp-fees-toggle">+ Add one-time fees <span class="rd-muted rd-small">registration, materials, HSK exams</span></summary>
                    <p class="rd-muted rd-small" style="margin:8px 0;">Tick any that apply. You can change the amount.</p>
                    <div class="sp-fees">
                        <?php foreach ($oneTimeFees as $of):
                            $fid = (int)$of['id'];
                            $on = in_array($fid, $postedFeeIds, true);
                            $amt = $on ? ($_POST['fee_amount'][$fid] ?? $of['amount']) : $of['amount'];
                        ?>
                        <div class="sp-fee <?php echo $on ? 'is-on' : ''; ?>">
                            <label class="sp-fee-name">
                                <input type="checkbox" name="fee_ids[]" value="<?php echo $fid; ?>" class="js-fee" <?php echo $on ? 'checked' : ''; ?>>
                                <span><?php echo e($of['name']); ?> <span class="rd-muted rd-small">· <?php echo e(ucfirst(strtolower($of['category']))); ?></span></span>
                            </label>
                            <label class="sp-fee-amt">
                                <span class="rd-sr">Amount for <?php echo e($of['name']); ?></span>
                                RM <input type="number" step="0.01" min="0.01" name="fee_amount[<?php echo $fid; ?>]" class="form-control js-fee-amt"
                                          value="<?php echo e(number_format((float)$amt, 2, '.', '')); ?>" <?php echo $on ? '' : 'disabled'; ?>>
                            </label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    </details>
                </div>
                <?php endif; ?>

                <div class="sp-step">
                    <span class="sp-step-label"><?php echo $oneTimeFees ? '5' : '4'; ?> · Deposit (optional)</span>

                    <?php if (empty($depositFees)): ?>
                        <p class="muted-text">
                            No active deposit fee set up —
                            <a href="<?php echo BASE_URL; ?>/modules/admin/packages/fees.php">add one under One-time Fees</a>
                            to charge a deposit here.
                        </p>
                    <?php else: ?>
                        <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;">
                            <input type="checkbox" name="charge_deposit" id="sp-charge-deposit" value="1"
                                <?php echo $preTickDeposit ? 'checked' : ''; ?>>
                            Also charge a refundable deposit
                        </label>

                        <div id="sp-deposit-fields" class="sp-inline-fields" style="margin-top:10px;" <?php echo $preTickDeposit ? '' : 'hidden'; ?>>
                            <label class="sp-inline-field">
                                <span>Deposit type</span>
                                <select name="deposit_fee_id" id="sp-deposit-fee" class="form-control">
                                    <?php foreach ($depositFees as $df): ?>
                                        <option value="<?php echo e($df['id']); ?>"
                                            data-amount="<?php echo e(number_format((float)$df['amount'], 2, '.', '')); ?>"
                                            <?php echo (int)($_POST['deposit_fee_id'] ?? 0) === (int)$df['id'] ? 'selected' : ''; ?>>
                                            <?php echo e($df['name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="sp-inline-field">
                                <span>Deposit amount (RM)</span>
                                <input type="number" step="0.01" min="0.01" name="deposit_amount" id="sp-deposit-amount"
                                       class="form-control"
                                       value="<?php echo e($_POST['deposit_amount'] ?? number_format((float)($depositFees[0]['amount'] ?? 0), 2, '.', '')); ?>">
                            </label>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="sp-summary" id="sp-summary">
                    <span class="sp-summary-label">Amount to collect</span>
                    <span class="sp-summary-amount" id="sp-summary-amount">—</span>
                    <span class="sp-summary-credits" id="sp-summary-credits"></span>
                </div>

                <div class="sp-actions">
                    <button type="submit" class="primary-btn" id="sp-submit-btn">Record payment</button>
                    <a href="index.php" class="ml-10">Done</a>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>

<style>
.sell-package-card { max-width: 640px; }

.sp-step { margin: 22px 0; }
.sp-step:first-of-type { margin-top: 14px; }
.sp-step-label {
    display: block;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.6px;
    color: var(--text-muted);
    font-weight: 700;
    margin-bottom: 8px;
}

.sp-package-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
    gap: 10px;
    margin-top: 10px;
}
.sp-package-cards[hidden] { display: none; }
.sp-package-card {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    text-align: center;
    border: 1.5px solid var(--border);
    border-radius: 12px;
    background: var(--input-bg);
    padding: 14px 10px;
    cursor: pointer;
    transition: border-color 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
}
.sp-package-card:hover { border-color: var(--primary-light); }
.sp-package-card:has(input:checked) {
    border-color: var(--primary);
    background: #fff3e8;
    box-shadow: inset 0 0 0 1px var(--primary);
}
.sp-package-card input {
    position: absolute;
    top: 8px;
    right: 8px;
    margin: 0;
}
.sp-package-card-other { border-style: dashed; }
.sp-custom-fields { margin-top: 12px; }
.sp-custom-fields[hidden] { display: none; }
.sp-package-count { font-size: 12px; color: var(--text-muted); line-height: 1.3; }
.sp-package-price { font-family: 'Playfair Display', serif; font-size: 19px; font-weight: 700; color: var(--primary-dark); }
.sp-package-credits { font-size: 11.5px; color: var(--text-muted); }

.sp-method-row { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 16px; }
.sp-method-pill {
    display: flex;
    align-items: center;
    gap: 6px;
    border: 1.5px solid var(--border);
    border-radius: 999px;
    padding: 8px 14px;
    font-size: 13px;
    cursor: pointer;
    background: var(--input-bg);
    transition: border-color 0.15s ease, background 0.15s ease;
}
.sp-method-pill:hover { border-color: var(--primary-light); }
.sp-method-pill:has(input:checked) {
    border-color: var(--primary);
    background: #fff3e8;
    font-weight: 600;
    color: var(--primary-dark);
}
.sp-method-pill input { margin: 0; accent-color: var(--primary); }

.sp-inline-fields { display: flex; gap: 14px; flex-wrap: wrap; margin-bottom: 14px; }
.sp-inline-fields[hidden] { display: none; }
.sp-inline-field { flex: 1 1 180px; display: flex; flex-direction: column; gap: 4px; }
.sp-inline-field span { font-size: 12px; color: var(--text-muted); font-weight: 600; }

.sp-deposit-notice {
    margin: 8px 0 0;
    padding: 8px 12px;
    font-size: 12.5px;
    color: #8a5a00;
    background: #fff8e6;
    border: 1.5px solid #f0d38a;
    border-radius: 8px;
}
.sp-deposit-notice[hidden] { display: none; }

.sp-summary {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    background: #fff3e8;
    border: 1.5px solid var(--primary-light);
    border-radius: 12px;
    padding: 14px 18px;
    margin: 22px 0 18px;
}
.sp-summary-label { font-size: 13px; color: var(--text-muted); font-weight: 600; }
.sp-summary-amount { font-family: 'Playfair Display', serif; font-size: 26px; font-weight: 700; color: var(--primary-dark); }
.sp-summary-credits { font-size: 12.5px; color: var(--text-muted); }

.sp-actions { display: flex; align-items: center; gap: 10px; }

.sp-fees { display: flex; flex-direction: column; gap: 6px; }
.sp-fees-toggle { cursor: pointer; font-weight: 600; color: var(--primary); padding: 10px 14px; border: 1.5px dashed var(--border); border-radius: 10px; list-style: none; }
.sp-fees-toggle::-webkit-details-marker { display: none; }
.sp-fees-box[open] .sp-fees-toggle { border-style: solid; }
.sp-fee-amt { white-space: nowrap; }
.sp-fee { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;
    border: 1.5px solid var(--border); border-radius: 10px; background: var(--input-bg); padding: 8px 12px; }
.sp-fee.is-on { border-color: var(--primary); background: #fff3e8; }
.sp-fee-name { display: flex; align-items: center; gap: 10px; flex: 1 1 200px; cursor: pointer; margin: 0; font-weight: 500; }
.sp-fee-name input { width: 18px; height: 18px; accent-color: var(--primary); margin: 0; }
.sp-fee-amt { display: flex; align-items: center; gap: 6px; margin: 0; font-size: 13px; color: var(--text-muted); }
.sp-fee-amt input { width: 110px; margin: 0; }
.sp-fee-amt input:disabled { opacity: .55; }
</style>

<script>
const HELD_DEPOSITS_BY_STUDENT = <?php echo json_encode($heldDepositsByStudent, JSON_HEX_TAG); ?>;
const RATES_BY_LEVEL = <?php echo json_encode((object)$ratesByLevel, JSON_HEX_TAG); ?>;

(function () {
    var levelSelect     = document.getElementById('sp-level-select');
    var customFields    = document.getElementById('sp-custom-fields');
    var customCredits   = document.getElementById('sp-custom-credits');
    var customRate      = document.getElementById('sp-custom-rate');

    // Fill "Use the price of" with the chosen level's packages, as set in
    // Settings › Prices & packages (e.g. "4 classes / month — RM45.00 / class").
    function fillRates(levelId) {
        if (!customRate) return;
        var keep = customRate.value || customRate.getAttribute('data-selected');
        var rates = RATES_BY_LEVEL[levelId] || [];
        customRate.innerHTML = '';
        rates.forEach(function (r) {
            var opt = document.createElement('option');
            opt.value = r.id;
            opt.setAttribute('data-rate', Number(r.rate).toFixed(2));
            opt.textContent = r.label + ' — RM' + Number(r.rate).toFixed(2) + ' / class';
            customRate.appendChild(opt);
        });
        if (keep && rates.some(function (r) { return String(r.id) === String(keep); })) {
            customRate.value = String(keep);
        }
    }

    function selectedRate() {
        if (!customRate || customRate.selectedIndex < 0) return 0;
        return parseFloat(customRate.options[customRate.selectedIndex].getAttribute('data-rate')) || 0;
    }
    var cardGroups      = document.querySelectorAll('.sp-package-cards');
    var summaryAmount   = document.getElementById('sp-summary-amount');
    var summaryCredits  = document.getElementById('sp-summary-credits');
    var submitBtn       = document.getElementById('sp-submit-btn');
    var studentSelect   = document.getElementById('sp-student-select');
    var depositNotice   = document.getElementById('sp-deposit-notice');
    var chargeDeposit   = document.getElementById('sp-charge-deposit');
    var depositFields   = document.getElementById('sp-deposit-fields');
    var depositFeeSel   = document.getElementById('sp-deposit-fee');
    var depositAmountEl = document.getElementById('sp-deposit-amount');

    function depositTotal() {
        if (!chargeDeposit || !chargeDeposit.checked || !depositAmountEl) {
            return 0;
        }
        return parseFloat(depositAmountEl.value) || 0;
    }

    function feesTotal() {
        var sum = 0;
        document.querySelectorAll('.js-fee').forEach(function (cb) {
            var row = cb.closest('.sp-fee'), amt = row.querySelector('.js-fee-amt');
            amt.disabled = !cb.checked;
            row.classList.toggle('is-on', cb.checked);
            if (cb.checked) sum += parseFloat(amt.value) || 0;
        });
        return sum;
    }

    function updateSummary() {
        var checked = document.querySelector('input[name="package_id"]:checked');
        var deposit = depositTotal();
        var fees = feesTotal();
        var isCustom = !!(checked && checked.getAttribute('data-custom'));
        var isNone = !!(checked && checked.getAttribute('data-none'));

        if (customFields) {
            customFields.hidden = !isCustom;
            if (customCredits) customCredits.required = isCustom;
        }

        var price, credits;
        if (isCustom) {
            credits = parseInt(customCredits && customCredits.value, 10) || 0;
            var rate = selectedRate();
            if (credits < 1 || rate <= 0) {
                summaryAmount.textContent = '—';
                summaryCredits.textContent = 'Enter how many credits';
                submitBtn.textContent = 'Record payment';
                return;
            }
            price = credits * rate;
            summaryCredits.textContent = credits + ' × RM' + rate.toFixed(2) + ' = RM' + price.toFixed(2) + ' · ';
        }

        if (!checked) {
            summaryAmount.textContent = '—';
            summaryCredits.textContent = '';
            submitBtn.textContent = 'Record payment';
            return;
        }
        if (isNone) {
            var feesBox = document.getElementById('sp-fees-box');
            if (feesBox && !feesBox.open && !updateSummary.openedOnce) { feesBox.open = true; updateSummary.openedOnce = true; }
            var noneTotal = fees + deposit;
            summaryAmount.textContent = noneTotal > 0 ? 'RM' + noneTotal.toFixed(2) : '—';
            summaryCredits.textContent = noneTotal > 0 ? 'Fees only · no class credits' : 'Tick a one-time fee or the deposit';
            submitBtn.textContent = noneTotal > 0 ? 'Record payment — RM' + noneTotal.toFixed(2) : 'Record payment';
            return;
        }
        if (!isCustom) {
            price   = parseFloat(checked.getAttribute('data-price'));
            credits = checked.getAttribute('data-credits');
            summaryCredits.textContent = '';
        }
        var total   = price + deposit + fees;
        summaryAmount.textContent = 'RM' + total.toFixed(2);
        summaryCredits.textContent += credits + ' credits granted on save'
            + (fees > 0 ? ' · includes RM' + fees.toFixed(2) + ' one-time fees' : '')
            + (deposit > 0 ? ' · includes RM' + deposit.toFixed(2) + ' deposit' : '');
        submitBtn.textContent = 'Record payment — RM' + total.toFixed(2);
    }

    function showLevel(levelId) {
        cardGroups.forEach(function (group) {
            var isMatch = group.getAttribute('data-level') === String(levelId);
            group.hidden = !isMatch;
            group.querySelectorAll('input[name="package_id"]').forEach(function (input) {
                input.disabled = !isMatch;
                if (!isMatch) input.checked = false;
            });
        });
        fillRates(levelId);
        updateSummary();
    }

    document.querySelectorAll('.js-fee').forEach(function (cb) { cb.addEventListener('change', updateSummary); });
    document.querySelectorAll('.js-fee-amt').forEach(function (el) { el.addEventListener('input', updateSummary); });
    if (customCredits) customCredits.addEventListener('input', updateSummary);
    if (customRate) customRate.addEventListener('change', updateSummary);
    if (levelSelect) fillRates(levelSelect.value);

    if (levelSelect) {
        levelSelect.addEventListener('change', function () {
            showLevel(levelSelect.value);
        });
    }

    document.querySelectorAll('input[name="package_id"]').forEach(function (input) {
        input.addEventListener('change', updateSummary);
    });

    if (studentSelect && depositNotice) {
        studentSelect.addEventListener('change', function () {
            var held = HELD_DEPOSITS_BY_STUDENT[studentSelect.value];
            if (held && held.count > 0) {
                depositNotice.textContent = 'Heads up: this student already has RM' + held.total.toFixed(2)
                    + ' in deposit' + (held.count > 1 ? 's' : '') + ' on file.';
                depositNotice.hidden = false;
            } else {
                depositNotice.hidden = true;
            }
        });
    }

    if (chargeDeposit && depositFields) {
        chargeDeposit.addEventListener('change', function () {
            depositFields.hidden = !chargeDeposit.checked;
            updateSummary();
        });
    }

    if (depositFeeSel && depositAmountEl) {
        depositFeeSel.addEventListener('change', function () {
            var opt = depositFeeSel.options[depositFeeSel.selectedIndex];
            if (opt) {
                depositAmountEl.value = opt.getAttribute('data-amount');
            }
            updateSummary();
        });
    }

    if (depositAmountEl) {
        depositAmountEl.addEventListener('input', updateSummary);
    }

    updateSummary();
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
