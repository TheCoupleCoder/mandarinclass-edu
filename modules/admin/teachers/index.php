<?php
$pageTitle = 'Teacher Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_teachers');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT 
        t.*,
        u.full_name,
        u.email,
        u.mobile_number,
        GROUP_CONCAT(b.branch_name SEPARATOR ', ') AS branches
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
    LEFT JOIN branches b ON tb.branch_id = b.id
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE u.full_name LIKE :search
           OR u.email LIKE :search
           OR t.employee_code LIKE :search
           OR t.specialization LIKE :search
    ";
    $params['search'] = '%' . $search . '%';
}

$sql .= "
    GROUP BY t.id
    ORDER BY t.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$teachers = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="filter-form">
                <h2>Teachers</h2>
                <a href="create.php" class="primary-btn">
                    + Add Teacher
                </a>
            </div>

            <form method="get" class="filter-form">
                <input
                    type="text"
                    name="search"
                    placeholder="Search teacher..."
                    value="<?php echo e($search); ?>"
                    class="filter-input" style="width:320px;"
                >
                <button type="submit" class="btn-dark">
                    Search
                </button>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Employee Code</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Branches</th>
                        <th>Specialization</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($teachers)): ?>
                        <tr>
                            <td colspan="8">No teachers found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($teachers as $teacher): ?>
                        <tr>
                            <td><?php echo e($teacher['id']); ?></td>
                            <td><?php echo e($teacher['employee_code']); ?></td>
                            <td><?php echo e($teacher['full_name']); ?></td>
                            <td><?php echo e($teacher['email']); ?></td>
                            <td><?php echo e($teacher['branches']); ?></td>
                            <td><?php echo e($teacher['specialization']); ?></td>
                            <td><?php echo e($teacher['status']); ?></td>
                            <td>
                                <a href="view.php?id=<?php echo e($teacher['id']); ?>">View</a>
                                |
                                <a href="edit.php?id=<?php echo e($teacher['id']); ?>">Edit</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this teacher status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($teacher['id']); ?>">
                                    <button type="submit" class="btn-link">
                                        <?php echo $teacher['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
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