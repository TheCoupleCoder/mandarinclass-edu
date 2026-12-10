<?php
$pageTitle = 'Programmes';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('view', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('create', 'module_packages'); // create == edit for this lookup table

    $action       = $_POST['action'] ?? 'create';
    $id           = (int)($_POST['id'] ?? 0);
    $name         = trim($_POST['name'] ?? '');
    $audience     = $_POST['audience'] ?? 'GENERAL';
    $materialsFee = $_POST['materials_fee'] !== '' ? (float)$_POST['materials_fee'] : 0.00;

    if ($action === 'toggle') {
        $stmt = $pdo->prepare("SELECT status FROM programmes WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row) {
            $newStatus = $row['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
            $pdo->prepare("UPDATE programmes SET status = :s WHERE id = :id")
                ->execute(['s' => $newStatus, 'id' => $id]);
            audit_log('TOGGLE_PROGRAMME', 'PACKAGES', ($newStatus === 'ACTIVE' ? 'Turned on' : 'Turned off') . ' programme #' . $id, [
                'changes' => [['Status', audit_words($row['status']), audit_words($newStatus)]],
            ]);
        }
        redirect('modules/admin/packages/programmes.php');
    }

    if ($name === '') {
        $error = 'Programme name is required.';
    } elseif (!array_key_exists($audience, programme_audience_options())) {
        $error = 'Invalid audience.';
    } elseif ($materialsFee < 0) {
        $error = 'Materials fee cannot be negative.';
    } else {
        try {
            if ($action === 'update' && $id > 0) {
                $oldProg = $pdo->prepare("SELECT * FROM programmes WHERE id = :id");
                $oldProg->execute(['id' => $id]);
                $oldProg = $oldProg->fetch() ?: [];
                $pdo->prepare("
                    UPDATE programmes
                    SET name = :name, audience = :audience, materials_fee = :fee
                    WHERE id = :id
                ")->execute(['name' => $name, 'audience' => $audience, 'fee' => $materialsFee, 'id' => $id]);
                audit_log('UPDATE_PROGRAMME', 'PACKAGES', 'Edited the programme "' . $name . '"', [
                    'changes' => audit_changes($oldProg, [
                        'name' => $name, 'audience' => $audience, 'materials_fee' => $materialsFee,
                    ], [
                        'name' => 'Name', 'audience' => ['Audience', 'audit_words'],
                        'materials_fee' => ['Materials fee', 'audit_money'],
                    ]),
                ]);
            } else {
                $pdo->prepare("
                    INSERT INTO programmes (name, audience, materials_fee)
                    VALUES (:name, :audience, :fee)
                ")->execute(['name' => $name, 'audience' => $audience, 'fee' => $materialsFee]);
                audit_log('CREATE_PROGRAMME', 'PACKAGES', 'Created programme ' . $name);
            }
            redirect('modules/admin/packages/programmes.php');
        } catch (PDOException $e) {
            $error = 'Failed to save. A programme with that name may already exist.';
        }
    }
}

$editId = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM programmes WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $editId]);
    $editRow = $stmt->fetch() ?: null;
}

$programmes = $pdo->query("
    SELECT pr.*, COUNT(l.id) AS level_count
    FROM programmes pr
    LEFT JOIN levels l ON l.programme_id = pr.id
    GROUP BY pr.id
    ORDER BY pr.name
")->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Packages', 'href' => BASE_URL . '/modules/admin/packages/index.php'],
                ['label' => 'Programmes'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Programmes</h1>
        </div>
    </div>

    <div class="page-content">
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if (can('create', 'module_packages')): ?>
        <div class="content-card">
            <h3><?php echo $editRow ? 'Edit Programme' : 'Add Programme'; ?></h3>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="<?php echo $editRow ? 'update' : 'create'; ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?php echo e($editRow['id']); ?>">
                <?php endif; ?>

                <label>Programme Name *</label>
                <input name="name" required class="form-control" placeholder="e.g. Great Wall Chinese"
                       value="<?php echo e($editRow['name'] ?? ($_POST['name'] ?? '')); ?>">

                <label>Audience *</label>
                <select name="audience" required class="form-control">
                    <?php foreach (programme_audience_options() as $val => $label): ?>
                        <option value="<?php echo e($val); ?>"
                            <?php echo (($editRow['audience'] ?? 'GENERAL') === $val) ? 'selected' : ''; ?>>
                            <?php echo e($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Materials Fee (RM)</label>
                <input type="number" step="0.01" min="0" name="materials_fee" class="form-control-lg"
                       value="<?php echo e($editRow['materials_fee'] ?? '0.00'); ?>">
                <p class="muted-text">One-time materials charge per level for this programme (e.g. RM124 / RM70).</p>

                <button type="submit" class="primary-btn"><?php echo $editRow ? 'Update Programme' : 'Save Programme'; ?></button>
                <?php if ($editRow): ?>
                    <a href="programmes.php" class="ml-10">Cancel</a>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <div class="content-card">
            <h3>All Programmes</h3>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th>Audience</th>
                        <th>Materials Fee</th>
                        <th>Levels</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($programmes)): ?>
                        <tr><td data-label="" colspan="6">No programmes yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($programmes as $pr): ?>
                        <tr>
                            <td data-label="Name"><?php echo e($pr['name']); ?></td>
                            <td data-label="Audience"><?php echo e(programme_audience_options()[$pr['audience']] ?? $pr['audience']); ?></td>
                            <td data-label="Materials Fee">RM<?php echo number_format((float)$pr['materials_fee'], 2); ?></td>
                            <td data-label="Levels">
                                <a href="levels.php?programme_id=<?php echo e($pr['id']); ?>"><?php echo (int)$pr['level_count']; ?> level(s)</a>
                            </td>
                            <td data-label="Status"><?php echo e($pr['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if (can('edit', 'module_packages')): ?>
                                    <a href="programmes.php?edit=<?php echo e($pr['id']); ?>">Edit</a>
                                    <form method="post" style="display:contents;" onsubmit="return confirm('Change programme status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?php echo e($pr['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $pr['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $pr['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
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
