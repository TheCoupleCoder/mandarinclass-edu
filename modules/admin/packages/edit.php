<?php
$pageTitle = 'Edit Package';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('edit', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) {
    redirect('modules/admin/packages/index.php');
}

$stmt = $pdo->prepare("SELECT * FROM packages WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$package = $stmt->fetch();
if (!$package) {
    redirect('modules/admin/packages/index.php');
}

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
")->fetchAll();

$levels = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchId        = (int)($_POST['branch_id'] ?? 0);
    $levelId         = (int)($_POST['level_id'] ?? 0);
    $classCount      = (int)($_POST['class_count'] ?? 0);
    $pricePerClass   = $_POST['price_per_class'] !== '' ? (float)$_POST['price_per_class'] : -1;
    $requiresDeposit = isset($_POST['requires_deposit']) ? 1 : 0;
    $status          = ($_POST['status'] ?? 'ACTIVE') === 'INACTIVE' ? 'INACTIVE' : 'ACTIVE';
    $label           = trim($_POST['label'] ?? '');
    if ($label === '' && $classCount > 0) {
        $label = $classCount . ' classes / month';
    }

    if ($branchId <= 0) {
        $error = 'Please select a branch.';
    } elseif ($levelId <= 0) {
        $error = 'Please select a level.';
    } elseif ($classCount < 1) {
        $error = 'Class count (credits) must be at least 1.';
    } elseif ($pricePerClass < 0) {
        $error = 'Price per class must be zero or more.';
    } else {
        $monthly = round($classCount * $pricePerClass, 2);
        try {
            $pdo->prepare("
                UPDATE packages
                SET branch_id = :branch_id, level_id = :level_id, label = :label, class_count = :cc,
                    price_per_class = :ppc, monthly_price = :monthly,
                    requires_deposit = :dep, status = :status
                WHERE id = :id
            ")->execute([
                'branch_id' => $branchId,
                'level_id'  => $levelId,
                'label'     => $label,
                'cc'        => $classCount,
                'ppc'       => $pricePerClass,
                'monthly'   => $monthly,
                'dep'       => $requiresDeposit,
                'status'    => $status,
                'id'        => $id,
            ]);
            audit_log('UPDATE_PACKAGE', 'PACKAGES', 'Updated package ID ' . $id . ' ("' . $label . '")');
            flash_set('success', 'Package saved successfully.');
            redirect('modules/admin/packages/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to save. This branch already has a package for that level and class count.';
        }
    }
    // Re-show submitted values on error.
    $package = array_merge($package, [
        'branch_id' => $branchId, 'level_id' => $levelId, 'label' => $label, 'class_count' => $classCount,
        'price_per_class' => $pricePerClass, 'requires_deposit' => $requiresDeposit, 'status' => $status,
    ]);
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Packages', 'href' => BASE_URL . '/modules/admin/packages/index.php'],
                ['label' => !empty($package['label']) ? $package['label'] : 'Edit Package'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Edit Package</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="id" value="<?php echo e($id); ?>">

                <label>Branch *</label>
                <select name="branch_id" required class="form-control">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?php echo e($br['id']); ?>"
                            <?php echo ((int)$package['branch_id'] === (int)$br['id']) ? 'selected' : ''; ?>>
                            <?php echo e($br['branch_name']); ?> (<?php echo e($br['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Level *</label>
                <select name="level_id" required class="form-control">
                    <option value="">-- Select Level --</option>
                    <?php
                    $currentProgramme = null;
                    foreach ($levels as $l):
                        if ($l['programme_name'] !== $currentProgramme):
                            if ($currentProgramme !== null) echo '</optgroup>';
                            $currentProgramme = $l['programme_name'];
                            echo '<optgroup label="' . e($currentProgramme) . '">';
                        endif;
                    ?>
                        <option value="<?php echo e($l['id']); ?>"
                            <?php echo ((int)$package['level_id'] === (int)$l['id']) ? 'selected' : ''; ?>>
                            <?php echo e($l['level_name']); ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentProgramme !== null) echo '</optgroup>'; ?>
                </select>

                <label>Package Label</label>
                <input name="label" class="form-control" value="<?php echo e($package['label']); ?>">

                <label>Classes per Month / Credits Granted *</label>
                <input type="number" id="class_count" name="class_count" min="1" step="1" required class="form-control"
                       value="<?php echo e($package['class_count']); ?>" oninput="recalcMonthly()">

                <label>Price per Class (RM) *</label>
                <input type="number" id="price_per_class" name="price_per_class" min="0" step="0.01" required class="form-control"
                       value="<?php echo e(number_format((float)$package['price_per_class'], 2, '.', '')); ?>" oninput="recalcMonthly()">

                <p class="mb-20">Monthly price: <strong>RM<span id="monthly_preview">0.00</span></strong> <span class="muted-text">(price &times; classes)</span></p>

                <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;">
                    <input type="checkbox" name="requires_deposit" value="1" <?php echo $package['requires_deposit'] ? 'checked' : ''; ?>>
                    Requires a refundable deposit
                </label>

                <label>Status *</label>
                <select name="status" required class="form-control">
                    <option value="ACTIVE"   <?php echo $package['status'] === 'ACTIVE'   ? 'selected' : ''; ?>>Active</option>
                    <option value="INACTIVE" <?php echo $package['status'] === 'INACTIVE' ? 'selected' : ''; ?>>Inactive</option>
                </select>

                <button type="submit" class="primary-btn">Update Package</button>
                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<script src="<?php echo BASE_URL; ?>/assets/js/package-form.js"></script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
