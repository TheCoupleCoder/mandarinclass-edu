<?php
$pageTitle = 'Add Package';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('create', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction

$error = '';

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
    WHERE l.status = 'ACTIVE' AND p.status = 'ACTIVE'
    ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchId       = (int)($_POST['branch_id'] ?? 0);
    $levelId        = (int)($_POST['level_id'] ?? 0);
    $classCount     = (int)($_POST['class_count'] ?? 0);
    $pricePerClass  = $_POST['price_per_class'] !== '' ? (float)$_POST['price_per_class'] : -1;
    $requiresDeposit = isset($_POST['requires_deposit']) ? 1 : 0;
    $label          = trim($_POST['label'] ?? '');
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
                INSERT INTO packages
                    (branch_id, level_id, label, class_count, price_per_class, monthly_price, requires_deposit)
                VALUES
                    (:branch_id, :level_id, :label, :cc, :ppc, :monthly, :dep)
            ")->execute([
                'branch_id' => $branchId,
                'level_id'  => $levelId,
                'label'     => $label,
                'cc'        => $classCount,
                'ppc'       => $pricePerClass,
                'monthly'   => $monthly,
                'dep'       => $requiresDeposit,
            ]);
            audit_log('CREATE_PACKAGE', 'PACKAGES',
                'Created package "' . $label . '" (' . $classCount . ' credits, RM' . number_format($monthly, 2) . ')');
            flash_set('success', 'Package saved successfully.');
            redirect('modules/admin/packages/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to save. This branch already has a package for that level and class count.';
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
                ['label' => 'Packages', 'href' => BASE_URL . '/modules/admin/packages/index.php'],
                ['label' => 'Add Package'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Add Package</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <?php if (empty($branches)): ?>
                <p class="muted-text">No active branches available. Add a branch first.</p>
                <a href="<?php echo BASE_URL; ?>/modules/admin/branches/index.php" class="primary-btn">Manage Branches</a>
            <?php elseif (empty($levels)): ?>
                <p class="muted-text">
                    No active levels available. Add a programme and at least one level first.
                </p>
                <a href="levels.php" class="primary-btn">Manage Levels</a>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Branch *</label>
                <select name="branch_id" required class="form-control">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?php echo e($br['id']); ?>"
                            <?php echo ((int)($_POST['branch_id'] ?? 0) === (int)$br['id']) ? 'selected' : ''; ?>>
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
                            <?php echo ((int)($_POST['level_id'] ?? 0) === (int)$l['id']) ? 'selected' : ''; ?>>
                            <?php echo e($l['level_name']); ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentProgramme !== null) echo '</optgroup>'; ?>
                </select>

                <label>Package Label</label>
                <input name="label" class="form-control" placeholder="Leave blank to auto-name (e.g. 4 classes / month)"
                       value="<?php echo e($_POST['label'] ?? ''); ?>">

                <label>Classes per Month / Credits Granted *</label>
                <input type="number" id="class_count" name="class_count" min="1" step="1" required class="form-control"
                       value="<?php echo e($_POST['class_count'] ?? '4'); ?>" oninput="recalcMonthly()">
                <p class="muted-text">This is also how many credits the student receives when they pay.</p>

                <label>Price per Class (RM) *</label>
                <input type="number" id="price_per_class" name="price_per_class" min="0" step="0.01" required class="form-control"
                       value="<?php echo e($_POST['price_per_class'] ?? '45.00'); ?>" oninput="recalcMonthly()">

                <p class="mb-20">Monthly price: <strong>RM<span id="monthly_preview">0.00</span></strong> <span class="muted-text">(price &times; classes)</span></p>

                <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;">
                    <input type="checkbox" name="requires_deposit" value="1"
                        <?php echo (!isset($_POST['requires_deposit']) || $_POST['requires_deposit']) ? 'checked' : ''; ?>>
                    Requires a refundable deposit
                </label>
                <p class="muted-text">Uncheck for the 10-class package (no deposit required).</p>

                <button type="submit" class="primary-btn">Save Package</button>
                <a href="index.php" class="ml-10">Cancel</a>
            </form>
            <?php endif; ?>
        </div>
    </div>

<script src="<?php echo BASE_URL; ?>/assets/js/package-form.js"></script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
