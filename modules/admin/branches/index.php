<?php
$pageTitle = 'Branch Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

if ($search !== '') {
    $stmt = $pdo->prepare("
        SELECT *
        FROM branches
        WHERE branch_code LIKE :search
           OR branch_name LIKE :search
           OR contact_number LIKE :search
           OR email LIKE :search
        ORDER BY id DESC
    ");
    $stmt->execute([
        'search' => '%' . $search . '%'
    ]);
} else {
    $stmt = $pdo->query("
        SELECT *
        FROM branches
        ORDER BY id DESC
    ");
}

$branches = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Branch Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <h2>Branches</h2>
                <a href="create.php" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                    + Add Branch
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search by code, name, contact, email..."
                    value="<?php echo e($search); ?>"
                    style="padding:10px;width:320px;border:1px solid #ddd;border-radius:8px;"
                >
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    Search
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">ID</th>
                        <th style="padding:12px;text-align:left;">Code</th>
                        <th style="padding:12px;text-align:left;">Branch Name</th>
                        <th style="padding:12px;text-align:left;">Contact</th>
                        <th style="padding:12px;text-align:left;">Email</th>
                        <th style="padding:12px;text-align:left;">Postcode</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($branches)): ?>
                        <tr>
                            <td colspan="8" style="padding:14px;">No branches found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($branches as $branch): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($branch['id']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['branch_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['branch_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['contact_number']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['email']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['postcode']); ?></td>
                            <td style="padding:12px;"><?php echo e($branch['status']); ?></td>
                            <td style="padding:12px;">
                                <a href="edit.php?id=<?php echo e($branch['id']); ?>">Edit</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this branch status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($branch['id']); ?>">
                                    <button type="submit" style="background:none;border:none;color:#102a43;cursor:pointer;padding:0;font-size:inherit;">
                                        <?php echo $branch['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>