<?php
$pageTitle = 'Levels';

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

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('create', 'module_packages');

    $action      = $_POST['action'] ?? 'create';
    $id          = (int)($_POST['id'] ?? 0);
    $programmeId = (int)($_POST['programme_id'] ?? 0);
    $name        = trim($_POST['name'] ?? '');
    $sortOrder   = (int)($_POST['sort_order'] ?? 0);

    if ($action === 'toggle') {
        $stmt = $pdo->prepare("SELECT status, programme_id FROM levels WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row) {
            $newStatus = $row['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
            $pdo->prepare("UPDATE levels SET status = :s WHERE id = :id")
                ->execute(['s' => $newStatus, 'id' => $id]);
            audit_log('TOGGLE_LEVEL', 'PACKAGES', ($newStatus === 'ACTIVE' ? 'Turned on' : 'Turned off') . ' level #' . $id, [
                'changes' => [['Status', audit_words($row['status']), audit_words($newStatus)]],
            ]);
            $programmeId = (int)$row['programme_id'];
        }
        redirect('modules/admin/packages/levels.php?programme_id=' . $programmeId);
    }

    if ($programmeId <= 0 || $name === '') {
        $error = 'Programme and level name are required.';
    } else {
        try {
            if ($action === 'update' && $id > 0) {
                $pdo->prepare("
                    UPDATE levels SET name = :name, sort_order = :so WHERE id = :id
                ")->execute(['name' => $name, 'so' => $sortOrder, 'id' => $id]);
                audit_log('UPDATE_LEVEL', 'PACKAGES', 'Updated level ' . $name . ' (ID ' . $id . ')');
            } else {
                $pdo->prepare("
                    INSERT INTO levels (programme_id, name, sort_order)
                    VALUES (:pid, :name, :so)
                ")->execute(['pid' => $programmeId, 'name' => $name, 'so' => $sortOrder]);
                audit_log('CREATE_LEVEL', 'PACKAGES', 'Created level ' . $name . ' in programme ' . $programmeId);
            }
            redirect('modules/admin/packages/levels.php?programme_id=' . $programmeId);
        } catch (PDOException $e) {
            $error = 'Failed to save. That level name may already exist for this programme.';
        }
    }
}

$programmes = $pdo->query("SELECT id, name FROM programmes ORDER BY name")->fetchAll();

$filterProgramme = (int)($_GET['programme_id'] ?? 0);

$editId  = (int)($_GET['edit'] ?? 0);
$editRow = null;
if ($editId > 0) {
    $stmt = $pdo->prepare("SELECT * FROM levels WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $editId]);
    $editRow = $stmt->fetch() ?: null;
    if ($editRow) {
        $filterProgramme = (int)$editRow['programme_id'];
    }
}

$sql = "
    SELECT l.*, p.name AS programme_name, COUNT(pk.id) AS package_count
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    LEFT JOIN packages pk ON pk.level_id = l.id
";
$params = [];
if ($filterProgramme > 0) {
    $sql .= " WHERE l.programme_id = :pid";
    $params['pid'] = $filterProgramme;
}
$sql .= " GROUP BY l.id ORDER BY p.name, l.sort_order, l.name";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$levels = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Packages', 'href' => BASE_URL . '/modules/admin/packages/index.php'],
                ['label' => 'Levels'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Levels</h1>
        </div>
    </div>

    <div class="page-content">
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if (empty($programmes)): ?>
            <div class="content-card">
                <p class="muted-text">Add a programme first before creating levels.</p>
                <a href="programmes.php" class="primary-btn">Manage Programmes</a>
            </div>
        <?php else: ?>

        <?php if (can('create', 'module_packages')): ?>
        <div class="content-card">
            <h3><?php echo $editRow ? 'Edit Level' : 'Add Level'; ?></h3>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="<?php echo $editRow ? 'update' : 'create'; ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?php echo e($editRow['id']); ?>">
                <?php endif; ?>

                <label>Programme *</label>
                <select name="programme_id" required class="form-control" <?php echo $editRow ? 'disabled' : ''; ?>>
                    <option value="">-- Select Programme --</option>
                    <?php foreach ($programmes as $pr): ?>
                        <option value="<?php echo e($pr['id']); ?>"
                            <?php echo ((int)($editRow['programme_id'] ?? $filterProgramme) === (int)$pr['id']) ? 'selected' : ''; ?>>
                            <?php echo e($pr['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($editRow): ?>
                    <input type="hidden" name="programme_id" value="<?php echo e($editRow['programme_id']); ?>">
                <?php endif; ?>

                <label>Level Name *</label>
                <input name="name" required class="form-control" placeholder="e.g. Level 1 or 100 - 200 words"
                       value="<?php echo e($editRow['name'] ?? ''); ?>">

                <label>Sort Order</label>
                <input type="number" name="sort_order" class="form-control" step="1"
                       value="<?php echo e($editRow['sort_order'] ?? '0'); ?>">
                <p class="muted-text">Lower numbers appear first.</p>

                <button type="submit" class="primary-btn"><?php echo $editRow ? 'Update Level' : 'Save Level'; ?></button>
                <?php if ($editRow): ?>
                    <a href="levels.php?programme_id=<?php echo e($editRow['programme_id']); ?>" class="ml-10">Cancel</a>
                <?php endif; ?>
            </form>
        </div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <h3>All Levels</h3>
                <form method="get">
                    <select name="programme_id" class="form-control" onchange="this.form.submit()">
                        <option value="0">All programmes</option>
                        <?php foreach ($programmes as $pr): ?>
                            <option value="<?php echo e($pr['id']); ?>" <?php echo $filterProgramme === (int)$pr['id'] ? 'selected' : ''; ?>>
                                <?php echo e($pr['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Programme</th>
                        <th>Level</th>
                        <th>Sort</th>
                        <th>Packages</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($levels)): ?>
                        <tr><td data-label="" colspan="6">No levels found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($levels as $l): ?>
                        <tr>
                            <td data-label="Programme"><?php echo e($l['programme_name']); ?></td>
                            <td data-label="Level"><?php echo e($l['name']); ?></td>
                            <td data-label="Sort"><?php echo (int)$l['sort_order']; ?></td>
                            <td data-label="Packages"><?php echo (int)$l['package_count']; ?></td>
                            <td data-label="Status"><?php echo e($l['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if (can('edit', 'module_packages')): ?>
                                    <a href="levels.php?edit=<?php echo e($l['id']); ?>">Edit</a>
                                    <form method="post" style="display:contents;" onsubmit="return confirm('Change level status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?php echo e($l['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $l['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $l['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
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

        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
