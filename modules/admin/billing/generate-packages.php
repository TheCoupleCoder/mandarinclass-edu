<?php
$pageTitle = 'Bill Packages';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo);        // DDL — outside any transaction
ensure_packages_schema($pdo);         // DDL
ensure_credits_schema($pdo);          // DDL
ensure_package_billing_columns($pdo); // DDL

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $studentId = (int)($_POST['student_id'] ?? 0);
    $packageId = (int)($_POST['package_id'] ?? 0);
    $period    = trim($_POST['period'] ?? '');          // YYYY-MM
    $dueDate   = (trim($_POST['due_date'] ?? '') !== '') ? trim($_POST['due_date']) : null;

    if ($studentId <= 0 || $packageId <= 0) {
        $error = 'Please choose a student and a package.';
    } elseif (!preg_match('/^\d{4}-\d{2}$/', $period)) {
        $error = 'Please choose a valid billing month.';
    } else {
        $pkgStmt = $pdo->prepare("
            SELECT pk.id, pk.branch_id, pk.level_id, pk.monthly_price, pk.class_count, pk.label
            FROM packages pk
            WHERE pk.id = :id AND pk.status = 'ACTIVE'
            LIMIT 1
        ");
        $pkgStmt->execute(['id' => $packageId]);
        $pkg = $pkgStmt->fetch();

        if (!$pkg) {
            $error = 'That package is not available.';
        } else {
            $periodStart = $period . '-01';
            $periodEnd   = date('Y-m-t', strtotime($periodStart));

            try {
                $pdo->beginTransaction();

                // Upsert the subscription (one package per level per month).
                $pdo->prepare("
                    INSERT INTO student_subscriptions
                        (student_id, package_id, branch_id, level_id, period, created_by)
                    VALUES
                        (:s, :p, :b, :l, :period, :by)
                    ON DUPLICATE KEY UPDATE
                        package_id = VALUES(package_id),
                        branch_id  = VALUES(branch_id),
                        status     = 'ACTIVE'
                ")->execute([
                    's'      => $studentId,
                    'p'      => $packageId,
                    'b'      => (int)$pkg['branch_id'],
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

                // Skip if a package invoice for this student/level/month already exists.
                $dupStmt = $pdo->prepare("
                    SELECT id FROM student_class_payments
                    WHERE student_id = :s
                      AND level_id = :l
                      AND billing_period_start = :start
                      AND billing_period_end   = :end
                      AND package_id IS NOT NULL
                    LIMIT 1
                ");
                $dupStmt->execute([
                    's' => $studentId, 'l' => (int)$pkg['level_id'],
                    'start' => $periodStart, 'end' => $periodEnd,
                ]);

                if ($dupStmt->fetch()) {
                    $pdo->commit();
                    $error = 'This student already has a package invoice for that level and month.';
                } else {
                    $pdo->prepare("
                        INSERT INTO student_class_payments (
                            student_id, class_id, package_id, subscription_id, branch_id, level_id,
                            billing_period_start, billing_period_end,
                            fee_type, amount_due, amount_paid, payment_status, due_date
                        ) VALUES (
                            :student_id, NULL, :package_id, :subscription_id, :branch_id, :level_id,
                            :start, :end,
                            'MONTHLY', :amount_due, 0.00, 'UNPAID', :due_date
                        )
                    ")->execute([
                        'student_id'      => $studentId,
                        'package_id'      => $packageId,
                        'subscription_id' => $subscriptionId,
                        'branch_id'       => (int)$pkg['branch_id'],
                        'level_id'        => (int)$pkg['level_id'],
                        'start'           => $periodStart,
                        'end'             => $periodEnd,
                        'amount_due'      => (float)$pkg['monthly_price'],
                        'due_date'        => $dueDate,
                    ]);
                    $newId = (int)$pdo->lastInsertId();
                    $pdo->commit();

                    audit_log('GENERATE_PACKAGE_INVOICE', 'BILLING',
                        'Billed package "' . $pkg['label'] . '" (RM' . number_format((float)$pkg['monthly_price'], 2)
                        . ', ' . (int)$pkg['class_count'] . ' credits) to student ID ' . $studentId . ' for ' . $period);

                    $success = 'Invoice created (RM' . number_format((float)$pkg['monthly_price'], 2)
                        . '). ' . (int)$pkg['class_count'] . ' credits will be granted when it is paid in full.';
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Failed to create the package invoice. Please try again.';
            }
        }
    }
}

$students = $pdo->query("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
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

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Bill Packages'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Bill Packages</h1>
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

            <h2>Create a Package Invoice</h2>
            <p class="muted-text">
                Bills a student the package's monthly price for a chosen month. When the invoice is
                paid in full, the package's credits are granted automatically.
            </p>

            <?php if (empty($students) || empty($packages)): ?>
                <p class="muted-text">
                    <?php echo empty($students) ? 'No active students. ' : ''; ?>
                    <?php echo empty($packages) ? 'No active packages — set them up under Packages first.' : ''; ?>
                </p>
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

                <label>Package *</label>
                <select name="package_id" required class="form-control">
                    <option value="">-- Select Package --</option>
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
                        <option value="<?php echo e($pk['id']); ?>"
                            <?php echo ((int)($_POST['package_id'] ?? 0) === (int)$pk['id']) ? 'selected' : ''; ?>>
                            <?php echo e($pk['label']); ?> — RM<?php echo number_format((float)$pk['monthly_price'], 2); ?> (<?php echo (int)$pk['class_count']; ?> credits)
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentGroup !== null) echo '</optgroup>'; ?>
                </select>

                <label>Billing Month *</label>
                <input type="month" name="period" required class="form-control"
                       value="<?php echo e($_POST['period'] ?? app_today('Y-m')); ?>">

                <label>Due Date</label>
                <input type="date" name="due_date" class="form-control"
                       value="<?php echo e($_POST['due_date'] ?? ''); ?>">
                <p class="muted-text">Optional. Leave blank for no specific due date.</p>

                <button type="submit" class="primary-btn">Create Invoice</button>
                <a href="index.php" class="ml-10">Done</a>
            </form>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
