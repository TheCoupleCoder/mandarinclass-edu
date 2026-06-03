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
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <h2>Teachers</h2>
                <a href="create.php" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                    + Add Teacher
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search teacher..."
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
                        <th style="padding:12px;text-align:left;">Employee Code</th>
                        <th style="padding:12px;text-align:left;">Name</th>
                        <th style="padding:12px;text-align:left;">Email</th>
                        <th style="padding:12px;text-align:left;">Branches</th>
                        <th style="padding:12px;text-align:left;">Specialization</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($teachers)): ?>
                        <tr>
                            <td colspan="8" style="padding:14px;">No teachers found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($teachers as $teacher): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($teacher['id']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['employee_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['full_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['email']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['branches']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['specialization']); ?></td>
                            <td style="padding:12px;"><?php echo e($teacher['status']); ?></td>
                            <td style="padding:12px;">
                                <a href="view.php?id=<?php echo e($teacher['id']); ?>">View</a>
                                |
                                <a href="edit.php?id=<?php echo e($teacher['id']); ?>">Edit</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this teacher status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($teacher['id']); ?>">
                                    <button type="submit" style="background:none;border:none;color:#102a43;cursor:pointer;padding:0;font-size:inherit;">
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