<?php
$pageTitle = 'Class Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT 
        c.*,
        b.branch_name,
        u.full_name AS teacher_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
";

$params = [];

if ($search !== '') {
    $sql .= "
        WHERE c.class_code LIKE :search
           OR c.class_name LIKE :search
           OR b.branch_name LIKE :search
           OR u.full_name LIKE :search
    ";
    $params['search'] = '%' . $search . '%';
}

$sql .= "
    ORDER BY 
        FIELD(c.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
        c.start_time
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$classes = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Class Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <h2>Classes</h2>
                <a href="create.php" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                    + Add Class
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search class, branch, teacher..."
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
                        <th style="padding:12px;text-align:left;">Code</th>
                        <th style="padding:12px;text-align:left;">Class Name</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Teacher</th>
                        <th style="padding:12px;text-align:left;">Day</th>
                        <th style="padding:12px;text-align:left;">Time</th>
                        <th style="padding:12px;text-align:left;">Fee</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td colspan="9" style="padding:14px;">No classes found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($class['class_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['class_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['branch_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['teacher_name'] ?? '-'); ?></td>
                            <td style="padding:12px;"><?php echo e($class['day_of_week']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($class['end_time'], 0, 5)); ?>
                            </td>
                            <td style="padding:12px;">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?>
                                <br>
                                <small><?php echo e($class['fee_type']); ?></small>
                            </td>
                            <td style="padding:12px;"><?php echo e($class['status']); ?></td>
                            <td style="padding:12px;">
                                <a href="edit.php?id=<?php echo e($class['id']); ?>">Edit</a>
                                |
                                <a href="toggle-status.php?id=<?php echo e($class['id']); ?>"
                                   onclick="return confirm('Change this class status?');">
                                    <?php echo $class['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>