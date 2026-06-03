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
            <div class="filter-form">
                <h2>Branches</h2>
                <a href="create.php" class="primary-btn">
                    + Add Branch
                </a>
            </div>

            <form method="get">
                <div class="search-bar">
                    <input type="text" name="search" placeholder="Search by code, name, contact, email..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Code</th>
                        <th>Branch Name</th>
                        <th>Contact</th>
                        <th>Email</th>
                        <th>Postcode</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($branches)): ?>
                        <tr>
                            <td colspan="8">No branches found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($branches as $branch): ?>
                        <tr>
                            <td><?php echo e($branch['id']); ?></td>
                            <td><?php echo e($branch['branch_code']); ?></td>
                            <td><?php echo e($branch['branch_name']); ?></td>
                            <td><?php echo e($branch['contact_number']); ?></td>
                            <td><?php echo e($branch['email']); ?></td>
                            <td><?php echo e($branch['postcode']); ?></td>
                            <td><?php echo e($branch['status']); ?></td>
                            <td>
                                <div class="table-actions">
                                    <a href="edit.php?id=<?php echo e($branch['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this branch status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($branch['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $branch['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $branch['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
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