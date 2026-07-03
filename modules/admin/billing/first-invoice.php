<?php
$pageTitle = 'New Student Invoice';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);        // DDL
ensure_packages_schema($pdo);         // DDL
ensure_credits_schema($pdo);          // DDL
ensure_package_billing_columns($pdo); // DDL
ensure_fee_catalog_schema($pdo);      // DDL

$error   = '';
$success = '';
$createdTotal = 0.0;
$createdCount = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId = (int)($_POST['student_id'] ?? 0);
    $packageId = (int)($_POST['package_id'] ?? 0);
    $period    = trim($_POST['period'] ?? '');
    $feeIds    = array_map('intval', $_POST['fee_ids'] ?? []);
    $dueDate   = (trim($_POST['due_date'] ?? '') !== '') ? trim($_POST['due_date']) : null;

    if ($studentId <= 0) {
        $error = 'Please choose a student.';
    } elseif ($packageId === 0 && empty($feeIds)) {
        $error = 'Select a package, one or more fees, or both.';
    } elseif ($packageId > 0 && !preg_match('/^\d{4}-\d{2}$/', $period)) {
        $error = 'Please choose a valid billing month for the package.';
    } else {
        $periodStart = $packageId > 0 ? $period . '-01' : date('Y-m-01');
        $periodEnd   = date('Y-m-t', strtotime($periodStart));

        try {
            $pdo->beginTransaction();

            // 1) Package invoice (+ subscription), if a package was chosen.
            if ($packageId > 0) {
                $pkgStmt = $pdo->prepare("
                    SELECT branch_id, level_id, monthly_price, label
                    FROM packages WHERE id = :id AND status = 'ACTIVE' LIMIT 1
                ");
                $pkgStmt->execute(['id' => $packageId]);
                $pkg = $pkgStmt->fetch();

                if (!$pkg) {
                    throw new RuntimeException('Selected package is unavailable.');
                }

                $pdo->prepare("
                    INSERT INTO student_subscriptions (student_id, package_id, branch_id, level_id, period, created_by)
                    VALUES (:s, :p, :b, :l, :period, :by)
                    ON DUPLICATE KEY UPDATE package_id = VALUES(package_id), branch_id = VALUES(branch_id), status = 'ACTIVE'
                ")->execute([
                    's' => $studentId, 'p' => $packageId, 'b' => (int)$pkg['branch_id'],
                    'l' => (int)$pkg['level_id'], 'period' => $period, 'by' => $_SESSION['user_id'] ?? null,
                ]);

                $subStmt = $pdo->prepare("SELECT id FROM student_subscriptions WHERE student_id=:s AND level_id=:l AND period=:period LIMIT 1");
                $subStmt->execute(['s' => $studentId, 'l' => (int)$pkg['level_id'], 'period' => $period]);
                $subscriptionId = (int)$subStmt->fetchColumn();

                $dup = $pdo->prepare("
                    SELECT id FROM student_class_payments
                    WHERE student_id = :s AND level_id = :l
                      AND billing_period_start = :start AND billing_period_end = :end
                      AND package_id IS NOT NULL LIMIT 1
                ");
                $dup->execute(['s' => $studentId, 'l' => (int)$pkg['level_id'], 'start' => $periodStart, 'end' => $periodEnd]);

                if (!$dup->fetch()) {
                    $pdo->prepare("
                        INSERT INTO student_class_payments
                            (student_id, class_id, package_id, subscription_id, branch_id, level_id,
                             billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date)
                        VALUES
                            (:s, NULL, :pkg, :sub, :b, :l, :start, :end, 'MONTHLY', :amt, 0.00, 'UNPAID', :due)
                    ")->execute([
                        's' => $studentId, 'pkg' => $packageId, 'sub' => $subscriptionId,
                        'b' => (int)$pkg['branch_id'], 'l' => (int)$pkg['level_id'],
                        'start' => $periodStart, 'end' => $periodEnd,
                        'amt' => (float)$pkg['monthly_price'], 'due' => $dueDate,
                    ]);
                    $createdTotal += (float)$pkg['monthly_price'];
                    $createdCount++;
                }
                $feeBranchId = (int)$pkg['branch_id'];
            } else {
                $feeBranchId = null;
            }

            // 2) One-time fee invoices.
            if (!empty($feeIds)) {
                $feeRow = $pdo->prepare("SELECT name, amount FROM fee_catalog WHERE id = :id AND status = 'ACTIVE' LIMIT 1");
                $insFee = $pdo->prepare("
                    INSERT INTO student_class_payments
                        (student_id, class_id, package_id, branch_id, level_id, item_label,
                         billing_period_start, billing_period_end, fee_type, amount_due, amount_paid, payment_status, due_date)
                    VALUES
                        (:s, NULL, NULL, :b, NULL, :label, :start, :end, 'ONE_TIME', :amt, 0.00, 'UNPAID', :due)
                ");
                foreach ($feeIds as $fid) {
                    $feeRow->execute(['id' => $fid]);
                    $fee = $feeRow->fetch();
                    if (!$fee) {
                        continue;
                    }
                    $insFee->execute([
                        's' => $studentId, 'b' => $feeBranchId, 'label' => $fee['name'],
                        'start' => $periodStart, 'end' => $periodEnd,
                        'amt' => (float)$fee['amount'], 'due' => $dueDate,
                    ]);
                    $createdTotal += (float)$fee['amount'];
                    $createdCount++;
                }
            }

            $pdo->commit();

            audit_log('GENERATE_FIRST_INVOICE', 'BILLING',
                'Created ' . $createdCount . ' invoice line(s), total RM' . number_format($createdTotal, 2)
                . ' for student ID ' . $studentId);

            if ($createdCount > 0) {
                $success = $createdCount . ' invoice line(s) created — grand total RM' . number_format($createdTotal, 2)
                    . '. Credits are granted when the package invoice is paid in full.';
            } else {
                $error = 'Nothing new was created (the package invoice for that month may already exist).';
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to create invoices. ' . ($e instanceof RuntimeException ? $e->getMessage() : 'Please try again.');
        }
    }
}

$students = $pdo->query("
    SELECT s.id, s.student_code, u.full_name
    FROM students s INNER JOIN users u ON s.user_id = u.id
    WHERE s.status = 'ACTIVE'
    ORDER BY u.full_name
")->fetchAll();

$packages = $pdo->query("
    SELECT pk.id, pk.label, pk.class_count, pk.monthly_price,
           b.branch_name, l.name AS level_name, p.name AS programme_name
    FROM packages pk
    INNER JOIN branches   b ON pk.branch_id = b.id
    INNER JOIN levels     l ON pk.level_id  = l.id
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE pk.status = 'ACTIVE'
    ORDER BY b.branch_name, p.name, l.sort_order, l.name, pk.class_count
")->fetchAll();

$fees = $pdo->query("SELECT * FROM fee_catalog WHERE status = 'ACTIVE' ORDER BY category, name")->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'New Student Invoice'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>New Student Invoice</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($success): ?>
                <div class="alert-success"><?php echo e($success); ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <h2>First Payment Builder</h2>
            <p class="muted-text">
                Mirrors the marketing-kit first payment: 1st-month package + registration + materials + deposit.
                Each item becomes its own invoice line so they can be paid and tracked separately.
            </p>

            <?php if (empty($students)): ?>
                <p class="muted-text">No active students.</p>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Student *</label>
                <select name="student_id" required class="form-control">
                    <option value="">-- Select Student --</option>
                    <?php foreach ($students as $st): ?>
                        <option value="<?php echo e($st['id']); ?>"
                            <?php echo ((int)($_POST['student_id'] ?? 0) === (int)$st['id']) ? 'selected' : ''; ?>>
                            <?php echo e($st['full_name']); ?> (<?php echo e($st['student_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <h3>1st Month Package (optional)</h3>
                <label>Package</label>
                <select name="package_id" class="form-control">
                    <option value="0">-- No package this invoice --</option>
                    <?php
                    $currentGroup = null;
                    foreach ($packages as $pk):
                        $group = $pk['branch_name'] . ' · ' . $pk['programme_name'] . ' · ' . $pk['level_name'];
                        if ($group !== $currentGroup):
                            if ($currentGroup !== null) echo '</optgroup>';
                            $currentGroup = $group;
                            echo '<optgroup label="' . e($group) . '">';
                        endif;
                    ?>
                        <option value="<?php echo e($pk['id']); ?>">
                            <?php echo e($pk['label']); ?> — RM<?php echo number_format((float)$pk['monthly_price'], 2); ?> (<?php echo (int)$pk['class_count']; ?> credits)
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentGroup !== null) echo '</optgroup>'; ?>
                </select>

                <label>Billing Month <span class="muted-text">(for the package)</span></label>
                <input type="month" name="period" class="form-control" value="<?php echo e($_POST['period'] ?? date('Y-m')); ?>">

                <h3>One-time Fees</h3>
                <?php if (empty($fees)): ?>
                    <p class="muted-text">No fees set up. <a href="<?php echo BASE_URL; ?>/modules/admin/packages/fees.php">Add fees</a> first.</p>
                <?php else: ?>
                    <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                        <?php foreach ($fees as $f): ?>
                            <label class="checkbox-item" style="display:flex;align-items:center;gap:10px;">
                                <input type="checkbox" name="fee_ids[]" value="<?php echo e($f['id']); ?>">
                                <span>
                                    <strong><?php echo e($f['name']); ?></strong>
                                    — RM<?php echo number_format((float)$f['amount'], 2); ?>
                                    <span class="muted-text">(<?php echo e(fee_category_options()[$f['category']] ?? $f['category']); ?><?php echo $f['refundable'] ? ', refundable' : ''; ?>)</span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <label>Due Date (applies to all lines)</label>
                <input type="date" name="due_date" class="form-control" value="<?php echo e($_POST['due_date'] ?? ''); ?>">

                <button type="submit" class="primary-btn">Create Invoices</button>
                <a href="index.php" class="ml-10">Done</a>
            </form>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
