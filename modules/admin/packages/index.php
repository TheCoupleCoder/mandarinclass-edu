<?php
$pageTitle = 'Packages & Credits';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('view', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name
")->fetchAll();

$filterBranch = (int)($_GET['branch_id'] ?? 0);

$sql = "
    SELECT
        pk.id,
        pk.label,
        pk.class_count,
        pk.price_per_class,
        pk.monthly_price,
        pk.requires_deposit,
        pk.status,
        b.id    AS branch_id,
        b.branch_name,
        l.name  AS level_name,
        l.sort_order,
        p.name  AS programme_name,
        p.audience
    FROM packages pk
    INNER JOIN branches   b ON pk.branch_id = b.id
    INNER JOIN levels     l ON pk.level_id  = l.id
    INNER JOIN programmes p ON l.programme_id = p.id
";
$params = [];
if ($filterBranch > 0) {
    $sql .= " WHERE b.id = :bid";
    $params['bid'] = $filterBranch;
}
$sql .= " ORDER BY b.branch_name, p.name, l.sort_order, l.name, pk.class_count";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$packages = $stmt->fetchAll();

// Group by branch → programme → level for a readable layout.
$grouped = [];
foreach ($packages as $row) {
    $grouped[$row['branch_name']][$row['programme_name']][$row['level_name']][] = $row;
}

$flashSuccess = isset($_GET['saved'])   ? 'Package saved successfully.'
    : (isset($_GET['deleted']) ? 'Package deleted successfully.'
    : (isset($_GET['toggled']) ? 'Package status updated.' : ''));
$flashError   = isset($_GET['error']) ? urldecode($_GET['error']) : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Packages &amp; Credits</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>
        <?php if ($flashError): ?>
            <div class="alert-error"><?php echo e($flashError); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Packages</h2>
                    <p class="muted-text">
                        Each package grants <strong>credits equal to its class count</strong> when a student pays.
                        One credit is spent per class attended.
                    </p>
                </div>
                <div class="table-actions">
                    <a href="programmes.php">Manage Programmes</a>
                    <a href="levels.php">Manage Levels</a>
                    <a href="fees.php">One-time Fees</a>
                    <a href="credits.php">Student Credits</a>
                    <?php if (can('create', 'module_packages')): ?>
                    <a href="create.php" class="primary-btn">+ Add Package</a>
                    <?php endif; ?>
                </div>
            </div>

            <form method="get" class="mb-20">
                <label>Branch</label>
                <select name="branch_id" class="form-control" onchange="this.form.submit()">
                    <option value="0">All branches</option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?php echo e($br['id']); ?>" <?php echo $filterBranch === (int)$br['id'] ? 'selected' : ''; ?>>
                            <?php echo e($br['branch_name']); ?> (<?php echo e($br['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <?php if (empty($grouped)): ?>
                <p class="muted-text">
                    No packages yet<?php echo $filterBranch > 0 ? ' for this branch' : ''; ?>.
                    Start by adding a programme and its levels, then create packages —
                    or run the PDF seed migration to load the 2026 catalogue.
                </p>
            <?php endif; ?>

            <?php foreach ($grouped as $branchName => $programmes): ?>
                <h2 style="margin-top:18px;border-bottom:2px solid var(--border,#e2e2e2);padding-bottom:6px;"><?php echo e($branchName); ?></h2>
                <?php foreach ($programmes as $programmeName => $levels): ?>
                    <h3><?php echo e($programmeName); ?></h3>
                    <div class="table-scroll">
                        <table>
                            <thead>
                            <tr>
                                <th>Level</th>
                                <th>Package</th>
                                <th>Classes / Credits</th>
                                <th>Price / Class</th>
                                <th>Monthly Price</th>
                                <th>Deposit</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($levels as $levelName => $rows): ?>
                                <?php foreach ($rows as $i => $pk): ?>
                                    <tr>
                                        <td data-label="Level"><?php echo $i === 0 ? e($levelName) : ''; ?></td>
                                        <td data-label="Package"><?php echo e($pk['label']); ?></td>
                                        <td data-label="Classes / Credits"><?php echo (int)$pk['class_count']; ?></td>
                                        <td data-label="Price / Class">RM<?php echo number_format((float)$pk['price_per_class'], 2); ?></td>
                                        <td data-label="Monthly Price"><strong>RM<?php echo number_format((float)$pk['monthly_price'], 2); ?></strong></td>
                                        <td data-label="Deposit"><?php echo $pk['requires_deposit'] ? 'Required' : '<span class="muted-text">None</span>'; ?></td>
                                        <td data-label="Status"><?php echo e($pk['status']); ?></td>
                                        <td data-label="">
                                            <div class="table-actions">
                                                <?php if (can('edit', 'module_packages')): ?>
                                                <a href="edit.php?id=<?php echo e($pk['id']); ?>">Edit</a>
                                                <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this package status?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                                    <input type="hidden" name="id" value="<?php echo e($pk['id']); ?>">
                                                    <button type="submit" class="btn-link <?php echo $pk['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                                        <?php echo $pk['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                                    </button>
                                                </form>
                                                <?php endif; ?>
                                                <?php if (can('delete', 'module_packages')): ?>
                                                <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this package? This cannot be undone.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                                    <input type="hidden" name="id" value="<?php echo e($pk['id']); ?>">
                                                    <button type="submit" class="btn-link action-danger">Delete</button>
                                                </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
