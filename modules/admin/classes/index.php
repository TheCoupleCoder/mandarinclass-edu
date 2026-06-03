<?php
$pageTitle = 'Class Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT 
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        c.status,
        b.branch_name,
        u.full_name AS teacher_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE 1 = 1
";

$params = [];

if ($search !== '') {
    $sql .= "
        AND (
            c.class_code LIKE :search
            OR c.class_name LIKE :search
            OR b.branch_name LIKE :search
            OR u.full_name LIKE :search
        )
    ";
    $params['search'] = '%' . $search . '%';
}

$sql .= "
    GROUP BY 
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        c.status,
        b.branch_name,
        u.full_name
    ORDER BY c.id DESC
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
            <div class="page-title-row">
                <div>
                    <h2>Classes</h2>
                    <p class="muted-text">Manage class details, teacher assignment, fees, and weekly sessions.</p>
                </div>

                <a href="create.php" class="primary-btn">
                    + Add Class
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;display:flex;gap:10px;flex-wrap:wrap;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search class, branch, teacher..."
                    value="<?php echo e($search); ?>"
                    style="padding:10px;width:320px;"
                >
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    Search
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Code</th>
                        <th style="padding:12px;text-align:left;">Class Name</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Teacher</th>
                        <th style="padding:12px;text-align:left;">Sessions</th>
                        <th style="padding:12px;text-align:left;">Fee</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td colspan="8" style="padding:14px;">No classes found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($class['class_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['class_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['branch_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($class['teacher_name'] ?? '-'); ?></td>
                            <td style="padding:12px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">No sessions</span>'; ?>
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
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this class status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($class['id']); ?>">
                                    <button type="submit" style="background:none;border:none;color:#102a43;cursor:pointer;padding:0;font-size:inherit;">
                                        <?php echo $class['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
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