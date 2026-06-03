<?php
$pageTitle = 'Audit Logs';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_audit');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');
$module = trim($_GET['module'] ?? '');

$sql = "
    SELECT 
        al.*,
        u.full_name,
        u.username,
        u.role
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    WHERE 1 = 1
";

$params = [];

if ($search !== '') {
    $sql .= "
        AND (
            al.action LIKE :search
            OR al.description LIKE :search
            OR u.full_name LIKE :search
            OR u.username LIKE :search
        )
    ";
    $params['search'] = '%' . $search . '%';
}

if ($module !== '') {
    $sql .= " AND al.module = :module ";
    $params['module'] = $module;
}

$sql .= " ORDER BY al.created_at DESC LIMIT 300";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$moduleStmt = $pdo->query("
    SELECT DISTINCT module
    FROM audit_logs
    ORDER BY module
");
$modules = $moduleStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Audit Logs</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>System Activity Logs</h2>
            <p class="muted-text">
                View recent important system actions. Showing latest 300 records.
            </p>

            <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search action, user, description..."
                    value="<?php echo e($search); ?>"
                    style="padding:10px;width:320px;"
                >

                <select name="module" style="padding:10px;">
                    <option value="">All Modules</option>
                    <?php foreach ($modules as $moduleRow): ?>
                        <option value="<?php echo e($moduleRow['module']); ?>" <?php echo $module === $moduleRow['module'] ? 'selected' : ''; ?>>
                            <?php echo e($moduleRow['module']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="primary-btn">
                    Filter
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Date/Time</th>
                        <th style="padding:12px;text-align:left;">User</th>
                        <th style="padding:12px;text-align:left;">Role</th>
                        <th style="padding:12px;text-align:left;">Module</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                        <th style="padding:12px;text-align:left;">Description</th>
                        <th style="padding:12px;text-align:left;">IP</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td colspan="7" style="padding:14px;">No audit logs found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($logs as $log): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($log['created_at']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($log['full_name'] ?? 'System/Unknown'); ?>
                                <br>
                                <small><?php echo e($log['username'] ?? '-'); ?></small>
                            </td>
                            <td style="padding:12px;"><?php echo e($log['role'] ?? '-'); ?></td>
                            <td style="padding:12px;"><?php echo e($log['module']); ?></td>
                            <td style="padding:12px;"><?php echo e($log['action']); ?></td>
                            <td style="padding:12px;"><?php echo e($log['description']); ?></td>
                            <td style="padding:12px;"><?php echo e($log['ip_address']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>