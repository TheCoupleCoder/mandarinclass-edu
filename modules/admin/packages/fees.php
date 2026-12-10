<?php
$pageTitle = 'One-time Fees';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('view', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_fee_catalog_schema($pdo); // DDL — outside any transaction

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('create', 'module_packages');

    $action     = $_POST['action'] ?? 'create';
    $id         = (int)($_POST['id'] ?? 0);
    $name       = trim($_POST['name'] ?? '');
    $category   = $_POST['category'] ?? 'OTHER';
    $amount     = $_POST['amount'] !== '' ? (float)$_POST['amount'] : 0.00;
    $refundable = isset($_POST['refundable']) ? 1 : 0;

    if ($action === 'toggle') {
        $stmt = $pdo->prepare("SELECT status FROM fee_catalog WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row) {
            $newStatus = $row['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
            $pdo->prepare("UPDATE fee_catalog SET status = :s WHERE id = :id")
                ->execute(['s' => $newStatus, 'id' => $id]);
            audit_log('TOGGLE_FEE', 'PACKAGES', ($newStatus === 'ACTIVE' ? 'Turned on' : 'Turned off') . ' fee #' . $id, [
                'changes' => [['Status', audit_words($row['status']), audit_words($newStatus)]],
            ]);
        }
        redirect('modules/admin/packages/fees.php');
    }

    if ($name === '') {
        $error = 'Fee name is required.';
    } elseif (!array_key_exists($category, fee_category_options())) {
        $error = 'Invalid category.';
    } elseif ($amount < 0) {
        $error = 'Amount cannot be negative.';
    } else {
        try {
            if ($action === 'update' && $id > 0) {
                $oldFee = $pdo->prepare("SELECT * FROM fee_catalog WHERE id = :id");
                $oldFee->execute(['id' => $id]);
                $oldFee = $oldFee->fetch() ?: [];
                $pdo->prepare("
                    UPDATE fee_catalog
                    SET name = :name, category = :category, amount = :amount, refundable = :refundable
                    WHERE id = :id
                ")->execute([
                    'name' => $name, 'category' => $category, 'amount' => $amount,
                    'refundable' => $refundable, 'id' => $id,
                ]);
                audit_log('UPDATE_FEE', 'PACKAGES', 'Edited the fee "' . $name . '"', [
                    'changes' => audit_changes($oldFee, [
                        'name' => $name, 'category' => $category, 'amount' => $amount, 'refundable' => $refundable,
                    ], [
                        'name' => 'Name', 'category' => ['Category', 'audit_words'],
                        'amount' => ['Amount', 'audit_money'], 'refundable' => ['Refundable', 'audit_yesno'],
                    ]),
                ]);
            } else {
                $pdo->prepare("
                    INSERT INTO fee_catalog (name, category, amount, refundable)
                    VALUES (:name, :category, :amount, :refundable)
                ")->execute([
                    'name' => $name, 'category' => $category, 'amount' => $amount, 'refundable' => $refundable,
                ]);
                audit_log('CREATE_FEE', 'PACKAGES', 'Added the fee "' . $name . '"', ['changes' => [
                    ['Amount', '—', audit_money($amount)], ['Refundable', '—', audit_yesno($refundable)],
                ]]);
            }
            redirect('modules/admin/packages/fees.php');
        } catch (PDOException $e) {
            $error = 'Failed to save. A fee with that name may already exist.';
        }
    }
}

$editId  = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM fee_catalog WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $editId]);
    $editRow = $stmt->fetch() ?: null;
}

$fees = $pdo->query("SELECT * FROM fee_catalog ORDER BY category, name")->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Packages', 'href' => BASE_URL . '/modules/admin/packages/index.php'],
                ['label' => 'One-time Fees'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>One-time Fees</h1>
        </div>
    </div>

    <div class="page-content">
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if (can('create', 'module_packages')): ?>
        <div class="content-card">
            <h3><?php echo $editRow ? 'Edit Fee' : 'Add Fee'; ?></h3>
            <p class="muted-text">Registration, materials, deposit, and exam fees that are charged once (not monthly).</p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="<?php echo $editRow ? 'update' : 'create'; ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?php echo e($editRow['id']); ?>">
                <?php endif; ?>

                <label>Fee Name *</label>
                <input name="name" required class="form-control" placeholder="e.g. Materials - Great Wall Chinese"
                       value="<?php echo e($editRow['name'] ?? ''); ?>">

                <label>Category *</label>
                <select name="category" required class="form-control">
                    <?php foreach (fee_category_options() as $val => $label): ?>
                        <option value="<?php echo e($val); ?>" <?php echo (($editRow['category'] ?? 'OTHER') === $val) ? 'selected' : ''; ?>>
                            <?php echo e($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Amount (RM) *</label>
                <input type="number" step="0.01" min="0" name="amount" required class="form-control-lg"
                       value="<?php echo e($editRow ? number_format((float)$editRow['amount'], 2, '.', '') : '0.00'); ?>">

                <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;">
                    <input type="checkbox" name="refundable" value="1"
                        <?php echo (($editRow['refundable'] ?? 0)) ? 'checked' : ''; ?>>
                    Refundable (e.g. deposit)
                </label>

                <button type="submit" class="primary-btn"><?php echo $editRow ? 'Update Fee' : 'Save Fee'; ?></button>
                <?php if ($editRow): ?>
                    <a href="fees.php" class="ml-10">Cancel</a>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <div class="content-card">
            <h3>All Fees</h3>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th>Category</th>
                        <th>Amount</th>
                        <th>Refundable</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($fees)): ?>
                        <tr><td data-label="" colspan="6">No fees yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($fees as $f): ?>
                        <tr>
                            <td data-label="Name"><?php echo e($f['name']); ?></td>
                            <td data-label="Category"><?php echo e(fee_category_options()[$f['category']] ?? $f['category']); ?></td>
                            <td data-label="Amount">RM<?php echo number_format((float)$f['amount'], 2); ?></td>
                            <td data-label="Refundable"><?php echo $f['refundable'] ? 'Yes' : '<span class="muted-text">No</span>'; ?></td>
                            <td data-label="Status"><?php echo e($f['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if (can('edit', 'module_packages')): ?>
                                    <a href="fees.php?edit=<?php echo e($f['id']); ?>">Edit</a>
                                    <form method="post" style="display:contents;" onsubmit="return confirm('Change fee status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?php echo e($f['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $f['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $f['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php else: ?>
                                        <span class="muted">View only</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
