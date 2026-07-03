<?php
$pageTitle = 'Audit Logs';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_audit');
require_permission('view', 'module_audit');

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
            al.action LIKE :s1
            OR al.description LIKE :s2
            OR u.full_name LIKE :s3
            OR u.username LIKE :s4
        )
    ";
    // Distinct placeholders — :search can't be reused with EMULATE_PREPARES=false.
    $like = '%' . $search . '%';
    $params['s1'] = $like;
    $params['s2'] = $like;
    $params['s3'] = $like;
    $params['s4'] = $like;
}

if ($module !== '') {
    $sql .= " AND al.module = :module ";
    $params['module'] = $module;
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50; // audit rows are compact — reads well denser than the 25/page default
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY al.created_at DESC');

$logs       = $pag['rows'];
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];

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
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>System Activity Logs</h2>
            <p class="muted-text">
                View important system actions.
            </p>

            <form method="get" class="filter-form">
                <input
                    type="text"
                    name="search"
                    placeholder="Search action, user, description..."
                    value="<?php echo e($search); ?>"
                    class="filter-input"
                >

                <select name="module" class="filter-input" onchange="this.form.submit()">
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
                <?php if ($search !== '' || $module !== ''): ?>
                    <a href="<?php echo BASE_URL; ?>/modules/admin/audit/index.php" class="btn-link">Clear ✕</a>
                <?php endif; ?>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date/Time</th>
                        <th>User</th>
                        <th>Role</th>
                        <th>Module</th>
                        <th>Action</th>
                        <th>Description</th>
                        <th>IP</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($logs)): ?>
                        <tr>
                            <td data-label="" colspan="7">No audit logs found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td data-label="Date/Time"><?php echo e($log['created_at']); ?></td>
                            <td data-label="User">
                                <?php echo e($log['full_name'] ?? 'System/Unknown'); ?>
                                <br>
                                <small><?php echo e($log['username'] ?? '-'); ?></small>
                            </td>
                            <td data-label="Role"><?php echo e($log['role'] ?? '-'); ?></td>
                            <td data-label="Module"><?php echo e($log['module']); ?></td>
                            <td data-label="Action"><?php echo e($log['action']); ?></td>
                            <td data-label="Description"><?php echo e($log['description']); ?></td>
                            <td data-label="IP"><?php echo e($log['ip_address']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>