<?php
$pageTitle = 'User Management';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('view', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$homeRoleSql = access_home_role_sql('users.id');
$sql    = "SELECT users.*, {$homeRoleSql} AS home_role FROM users WHERE 1 = 1";
$params = [];

if (current_user_role() !== ROLE_SUPER_ADMIN) {
    $sql .= " AND NOT ({$homeRoleSql} <=> 'SUPER_ADMIN')";
}

// A branch admin manages only the two branch-level roles, and only at their
// own branch — every admin-tier account is filtered out here.
$sql .= branch_scope_users_sql('id', $params);

if ($search !== '') {
    $sql .= " AND (username LIKE :s1 OR email LIKE :s2 OR full_name LIKE :s3 OR mobile_number LIKE :s4)";
    $like = '%' . $search . '%';
    $params['s1'] = $like; $params['s2'] = $like; $params['s3'] = $like; $params['s4'] = $like;
}

// Role filter: one pill per role, each with how many accounts match the
// search (and the viewer's scope) — so "Teacher (13)" is clickable at a glance.
$roleCounts = [];
$rcStmt = $pdo->prepare("SELECT home_role, COUNT(*) FROM (" . $sql . ") AS u GROUP BY home_role");
$rcStmt->execute($params);
foreach ($rcStmt->fetchAll(PDO::FETCH_NUM) as [$r, $n]) {
    $roleCounts[$r] = (int)$n;
}
$roleOrder = [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_BRANCH_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
$roleTabs  = array_values(array_filter($roleOrder, fn($r) => isset($roleCounts[$r])
    || in_array($r, [ROLE_ADMIN, ROLE_BRANCH_ADMIN, ROLE_TEACHER, ROLE_STUDENT], true) && current_user_role() !== ROLE_BRANCH_ADMIN));
$roleFilter = strtoupper(trim($_GET['role'] ?? ''));
if (!in_array($roleFilter, $roleOrder, true)) {
    $roleFilter = '';
}
if ($roleFilter !== '') {
    $sql .= " AND {$homeRoleSql} = :role_filter";
    $params['role_filter'] = $roleFilter;
}

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY id DESC');

$users      = array_map(function ($u) { $u['role'] = (string)$u['home_role']; return $u; }, $pag['rows']);
$page       = $pag['page'];
$totalPages = $pag['totalPages'];
$total      = $pag['total'];


require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>User Management</h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Users</h2>
                </div>

                <a href="create.php" class="primary-btn">
                    + Add User
                </a>
            </div>

            <form method="get">
                <input type="hidden" name="role" value="<?php echo e($roleFilter); ?>">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search by name, username, email, mobile..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                    <?php if ($search !== '' || $roleFilter !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="rd-pills" role="group" aria-label="Show accounts of one role" style="margin:4px 0 14px;">
                <?php $rq = $search !== '' ? ['search' => $search] : []; ?>
                <a class="rd-pill" href="?<?php echo e(http_build_query($rq)); ?>" aria-pressed="<?php echo $roleFilter === '' ? 'true' : 'false'; ?>">All <span class="rd-pill-sub">(<?php echo array_sum($roleCounts); ?>)</span></a>
                <?php foreach ($roleTabs as $rt): ?>
                    <a class="rd-pill" href="?<?php echo e(http_build_query($rq + ['role' => $rt])); ?>" aria-pressed="<?php echo $roleFilter === $rt ? 'true' : 'false'; ?>"><?php echo e(role_label($rt)); ?> <span class="rd-pill-sub">(<?php echo $roleCounts[$rt] ?? 0; ?>)</span></a>
                <?php endforeach; ?>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>ID</th>
                        <th>Name</th>
                        <th>Username</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Last Login</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($users)): ?>
                        <tr>
                            <td data-label="" colspan="8">No users found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($users as $user): ?>
                        <tr>
                            <td data-label="ID"><?php echo e($user['id']); ?></td>
                            <td data-label="Name"><?php echo e($user['full_name']); ?></td>
                            <td data-label="Username"><?php echo e($user['username']); ?></td>
                            <td data-label="Email"><?php echo e($user['email']); ?></td>
                            <td data-label="Role"><?php echo e(role_label((string)$user['role'])); ?></td>
                            <td data-label="Status"><?php echo e($user['status']); ?></td>
                            <td data-label="Last Login"><?php echo e($user['last_login']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if ($user['role'] === ROLE_STUDENT): ?>
                                        <?php if (current_user_role() === ROLE_SUPER_ADMIN || is_feature_enabled('module_students')): ?>
                                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?user_id=<?php echo e($user['id']); ?>">View</a>
                                        <?php endif; ?>
                                    <?php elseif ($user['role'] === ROLE_TEACHER): ?>
                                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?user_id=<?php echo e($user['id']); ?>">View</a>
                                    <?php else: ?>
                                        <a href="view.php?id=<?php echo e($user['id']); ?>">View</a>
                                    <?php endif; ?>
                                    <a href="edit.php?id=<?php echo e($user['id']); ?>">Edit</a>
                                    <a href="reset-password.php?id=<?php echo e($user['id']); ?>">Reset Password</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this user status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $user['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $user['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php if (can('delete', 'module_users') && (int)$user['id'] !== (int)$_SESSION['user_id']): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this user? This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($user['id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>