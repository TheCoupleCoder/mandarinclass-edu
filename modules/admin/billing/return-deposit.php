<?php
$pageTitle = 'Return Deposit';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing'); // returning money is the same tier as recording a payment

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_deposits_schema($pdo);         // DDL
ensure_package_billing_columns($pdo); // DDL — item_label / fee_catalog_id on student_class_payments

$id    = (int)($_GET['id'] ?? 0);
$error = '';

/* ---------------- Single deposit — return form ---------------- */
if ($id > 0) {
    $depStmt = $pdo->prepare("
        SELECT sd.*, s.student_code, u.full_name AS student_name, scp.item_label
        FROM student_deposits sd
        INNER JOIN students s ON sd.student_id = s.id
        INNER JOIN users    u ON s.user_id      = u.id
        LEFT JOIN student_class_payments scp ON sd.student_class_payment_id = scp.id
        WHERE sd.id = :id
        LIMIT 1
    ");
    $depStmt->execute(['id' => $id]);
    $deposit = $depStmt->fetch();

    if (!$deposit) {
        redirect('modules/admin/billing/return-deposit.php');
    }

    // Branch admin: only deposits held for their own branch's students.
    require_student_branch_access($pdo, (int)$deposit['student_id']);
    if ($deposit['status'] !== 'HELD') {
        flash_set('error', 'That deposit has already been returned.');
        redirect('modules/admin/billing/return-deposit.php');
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        enforce_csrf_protection();

        $returnedAmount = $_POST['returned_amount'] !== '' ? (float)$_POST['returned_amount'] : 0.0;
        $method         = $_POST['returned_method'] ?? 'CASH';
        $note           = trim($_POST['note'] ?? '');

        if ($returnedAmount <= 0) {
            $error = 'Returned amount must be greater than 0.';
        } else {
            try {
                $ok = deposit_return($pdo, $id, $returnedAmount, $method, $note, (int)$_SESSION['user_id']);
            } catch (PDOException $e) {
                $ok = false;
            }

            if ($ok) {
                audit_log('RETURN_DEPOSIT', 'BILLING',
                    'Returned deposit RM' . number_format($returnedAmount, 2) . ' (' . audit_words($method) . ') to ' . $deposit['student_name']
                    . ' (' . $deposit['student_code'] . '), originally RM' . number_format((float)$deposit['amount'], 2)
                    . ($note !== '' ? '. Note: ' . $note : ''),
                    ['entity' => ['student', (int)$deposit['student_id']], 'changes' => [
                        ['Deposit', 'Held ' . audit_money($deposit['amount']), 'Returned ' . audit_money($returnedAmount)],
                    ]]);
                flash_set('success', 'Deposit marked as returned.');
                redirect(rd_return_or('modules/admin/billing/return-deposit.php'));
            } else {
                $error = 'Could not return this deposit — it may have already been processed.';
            }
        }
    }

    require_once __DIR__ . '/../../../includes/sidebar.php';
    ?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Return Deposit', 'href' => BASE_URL . '/modules/admin/billing/return-deposit.php'],
                ['label' => $deposit['student_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Return Deposit</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <h2><?php echo e($deposit['student_name']); ?></h2>
            <p class="muted-text" style="margin-top:-6px;"><?php echo e($deposit['student_code']); ?></p>

            <p><strong>Deposit:</strong> <?php echo e($deposit['item_label'] ?: 'Deposit (refundable)'); ?></p>
            <p><strong>Amount collected:</strong> RM<?php echo number_format((float)$deposit['amount'], 2); ?></p>
            <p><strong>Collected on:</strong> <?php echo e(format_datetime_smart($deposit['collected_at'])); ?></p>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Returned Amount (RM) *</label>
                <input type="number" step="0.01" min="0.01" name="returned_amount"
                       value="<?php echo e(number_format((float)$deposit['amount'], 2, '.', '')); ?>"
                       required class="form-control">
                <p class="muted-text" style="margin-top:-8px;">Adjust if any amount is withheld (e.g. damages).</p>

                <label>Method *</label>
                <select name="returned_method" required class="form-control">
                    <?php foreach (['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'] as $method): ?>
                        <option value="<?php echo $method; ?>"><?php echo $method; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Note</label>
                <textarea name="note" rows="3" class="form-control-lg"></textarea>

                <button type="submit" class="primary-btn">Confirm Return</button>
                <a href="return-deposit.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
    <?php
    exit;
}

/* ---------------- List — all currently-HELD deposits ---------------- */
$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT sd.id, sd.amount, sd.collected_at, s.student_code, u.full_name AS student_name, scp.item_label
    FROM student_deposits sd
    INNER JOIN students s ON sd.student_id = s.id
    INNER JOIN users    u ON s.user_id      = u.id
    LEFT JOIN student_class_payments scp ON sd.student_class_payment_id = scp.id
    WHERE sd.status = 'HELD'
";
$params = [];

// Branch admin: deposits held for their own branch's students only.
$sql .= branch_scope_student_sql('sd.student_id', $params);

if ($search !== '') {
    $sql .= " AND (u.full_name LIKE :s1 OR s.student_code LIKE :s2) ";
    $like = '%' . $search . '%';
    $params['s1'] = $like;
    $params['s2'] = $like;
}
$sql .= " ORDER BY sd.collected_at ASC, sd.id ASC";

$listStmt = $pdo->prepare($sql);
$listStmt->execute($params);
$deposits = $listStmt->fetchAll();

$totalHeld = 0.0;
foreach ($deposits as $d) {
    $totalHeld += (float)$d['amount'];
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Return Deposit'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Return Deposit</h1>
        </div>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <div class="content-card">
            <div class="page-title-row" style="margin-bottom:14px;">
                <div>
                    <h2 style="margin:0 0 2px;">Deposits currently held</h2>
                    <p class="muted-text" style="margin:0;">
                        <?php echo count($deposits); ?> deposit<?php echo count($deposits) === 1 ? '' : 's'; ?>
                        · RM<?php echo number_format($totalHeld, 2); ?> total
                    </p>
                </div>
            </div>

            <form method="get" style="margin-bottom:16px;max-width:320px;">
                <input type="text" name="search" placeholder="Student name or code…"
                       value="<?php echo e($search); ?>" class="filter-input" style="height:40px;width:100%;">
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Deposit</th>
                        <th>Amount</th>
                        <th>Collected</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($deposits)): ?>
                        <tr>
                            <td colspan="5" style="text-align:center;padding:40px 20px;color:var(--text-muted);">
                                <?php echo $search !== '' ? 'No held deposits match your search.' : 'No deposits are currently held.'; ?>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($deposits as $d): ?>
                        <tr>
                            <td data-label="Student">
                                <span style="font-weight:600;"><?php echo e($d['student_name']); ?></span><br>
                                <small style="color:var(--text-muted);"><?php echo e($d['student_code']); ?></small>
                            </td>
                            <td data-label="Deposit"><?php echo e($d['item_label'] ?: 'Deposit (refundable)'); ?></td>
                            <td data-label="Amount" style="white-space:nowrap;">
                                <span style="font-weight:700;">RM<?php echo number_format((float)$d['amount'], 2); ?></span>
                            </td>
                            <td data-label="Collected"><?php echo e($d['collected_at']); ?></td>
                            <td data-label="" class="no-wrap">
                                <a href="return-deposit.php?id=<?php echo e($d['id']); ?>" class="primary-btn" style="padding:6px 14px;font-size:13px;">Return</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
