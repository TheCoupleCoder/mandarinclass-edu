<?php
$pageTitle = 'Feature Flags';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

// Bootstrap: create table and seed defaults on first run
$pdo->exec("
    CREATE TABLE IF NOT EXISTS feature_flags (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        flag_key    VARCHAR(100)  NOT NULL UNIQUE,
        label       VARCHAR(255)  NOT NULL,
        description VARCHAR(500)  NOT NULL DEFAULT '',
        category    VARCHAR(100)  NOT NULL DEFAULT 'General',
        is_enabled  TINYINT(1)    NOT NULL DEFAULT 1,
        updated_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$defaults = [
    ['module_users',      'User Management',   'Create, edit and manage system user accounts.',            'Admin Modules'],
    ['module_teachers',   'Teacher Management','View and manage teacher records.',                          'Admin Modules'],
    ['module_students',   'Student Management','View and manage student records.',                          'Admin Modules'],
    ['module_branches',   'Branch Management', 'Create and manage school branches.',                        'Admin Modules'],
    ['module_classes',    'Class Management',  'Create and manage classes and weekly sessions.',            'Admin Modules'],
    ['module_attendance', 'Attendance',        'Take and review attendance for class sessions.',            'Admin Modules'],
    ['module_billing',    'Billing',           'Generate invoices, record payments, and waive fees.',       'Admin Modules'],
    ['module_reports',    'Reports',           'View attendance, billing, and student reports.',            'Admin Modules'],
    ['module_audit',      'Audit Logs',        'View system activity and login audit trail.',               'Admin Modules'],
    ['module_backup',     'Database Backup',   'Download a full database backup.',                         'Admin Modules'],
    ['portal_teacher',    'Teacher Portal',    'Allow teachers to log in and access their dashboard.',      'Portals'],
    ['portal_student',    'Student Portal',    'Allow students to log in and access their dashboard.',      'Portals'],
    ['module_online_classes', 'Online Classes', 'Teachers publish weekly availability; students book a recurring online slot.', 'Online Classes'],
];

$insertStmt = $pdo->prepare("
    INSERT IGNORE INTO feature_flags (flag_key, label, description, category)
    VALUES (:flag_key, :label, :description, :category)
");
foreach ($defaults as [$key, $label, $desc, $cat]) {
    $insertStmt->execute([
        'flag_key'    => $key,
        'label'       => $label,
        'description' => $desc,
        'category'    => $cat,
    ]);
}

// Permission matrix: create + seed the role_permissions table on first run.
ensure_role_permissions_table($pdo);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_permissions') {
    // ── Save a single role's full CRUD matrix ─────────────────────────────────
    $role = $_POST['role'] ?? '';

    if (!in_array($role, permission_roles(), true)) {
        $error = 'Invalid role.';
    } else {
        $submitted = $_POST['perm'] ?? [];

        $upsert = $pdo->prepare("
            INSERT INTO role_permissions
                (role, module_key, can_view, can_create, can_edit, can_delete)
            VALUES (:role, :module_key, :can_view, :can_create, :can_edit, :can_delete)
            ON DUPLICATE KEY UPDATE
                can_view = VALUES(can_view), can_create = VALUES(can_create),
                can_edit = VALUES(can_edit), can_delete = VALUES(can_delete)
        ");

        foreach (array_keys(permission_modules()) as $moduleKey) {
            $bits = $submitted[$moduleKey] ?? [];
            // Only store bits for actions the module actually supports.
            $set = fn(string $a) => (isset($bits[$a]) && action_applies($moduleKey, $a)) ? 1 : 0;
            $upsert->execute([
                'role'       => $role,
                'module_key' => $moduleKey,
                'can_view'   => $set('view'),
                'can_create' => $set('create'),
                'can_edit'   => $set('edit'),
                'can_delete' => $set('delete'),
            ]);
        }

        audit_log('PERMISSIONS_UPDATE', 'FEATURES', 'Updated CRUD permissions for role: ' . $role);

        $success = 'Permissions for ' . htmlspecialchars($role, ENT_QUOTES, 'UTF-8') . ' have been saved.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ── Toggle a single feature flag on/off ───────────────────────────────────
    $flagKey   = $_POST['flag_key'] ?? '';
    $newStatus = (int)($_POST['is_enabled'] ?? 0);

    $checkStmt = $pdo->prepare("SELECT id FROM feature_flags WHERE flag_key = :flag_key LIMIT 1");
    $checkStmt->execute(['flag_key' => $flagKey]);

    if (!$checkStmt->fetch()) {
        $error = 'Invalid feature flag.';
    } else {
        $updateStmt = $pdo->prepare("
            UPDATE feature_flags SET is_enabled = :is_enabled WHERE flag_key = :flag_key
        ");
        $updateStmt->execute(['is_enabled' => $newStatus, 'flag_key' => $flagKey]);

        $label = $pdo->prepare("SELECT label FROM feature_flags WHERE flag_key = :k LIMIT 1");
        $label->execute(['k' => $flagKey]);
        $labelVal = $label->fetchColumn();

        audit_log(
            'FEATURE_FLAG_TOGGLE',
            'FEATURES',
            ($newStatus ? 'Enabled' : 'Disabled') . ' feature: ' . $flagKey
        );

        $success = '"' . htmlspecialchars($labelVal, ENT_QUOTES, 'UTF-8') . '" has been ' . ($newStatus ? 'enabled' : 'disabled') . '.';
    }
}

$flagsStmt = $pdo->query("SELECT * FROM feature_flags ORDER BY category, label");
$flags = $flagsStmt->fetchAll();

$grouped = [];
foreach ($flags as $flag) {
    $grouped[$flag['category']][] = $flag;
}

// Saved permission matrix for rendering the editor (falls back to defaults).
$permMap     = get_role_permissions();
$permModules = permission_modules();
$permActions = permission_actions();
$roleLabels  = [
    ROLE_ADMIN   => 'Admin',
    ROLE_TEACHER => 'Teacher',
    ROLE_STUDENT => 'Student',
    ROLE_PARENT  => 'Parent',
];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Feature Flags</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error" style="margin-bottom:20px;"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert-success" style="margin-bottom:20px;"><?php echo e($success); ?></div>
        <?php endif; ?>

        <div class="alert-notice">
            <strong>Note:</strong> SUPER_ADMIN always has full access regardless of these settings.
            Disabling a feature hides it from the sidebar and blocks direct URL access for Admin, Teacher, and Student roles.
        </div>

        <?php foreach ($grouped as $category => $items): ?>
        <div class="content-card" style="margin-bottom:24px;">
            <h2 style="margin-bottom:4px;"><?php echo e($category); ?></h2>
            <p class="muted-text" style="margin-bottom:20px;">
                <?php
                $categoryBlurbs = [
                    'Admin Modules'  => 'Control which admin modules are accessible to ADMIN-role users.',
                    'Portals'        => 'Control which user portals are open for login and access.',
                    'Online Classes' => 'Control the online class booking feature for teachers and students.',
                ];
                echo $categoryBlurbs[$category] ?? '';
                ?>
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Module / Feature</th>
                        <th>Description</th>
                        <th style="text-align:center;width:110px;">Status</th>
                        <th style="text-align:center;width:120px;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $flag): ?>
                        <tr>
                            <td style="font-weight:600;"><?php echo e($flag['label']); ?></td>
                            <td style="color:#555;"><?php echo e($flag['description']); ?></td>
                            <td style="text-align:center;">
                                <?php if ($flag['is_enabled']): ?>
                                    <span class="pill pill-success">
                                        Released
                                    </span>
                                <?php else: ?>
                                    <span class="pill pill-danger">
                                        Hidden
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center;">
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="flag_key" value="<?php echo e($flag['flag_key']); ?>">
                                    <input type="hidden" name="is_enabled" value="<?php echo $flag['is_enabled'] ? '0' : '1'; ?>">
                                    <button type="submit"
                                        class="<?php echo $flag['is_enabled'] ? 'btn-sm btn-sm-disable' : 'btn-sm btn-sm-enable'; ?>">
                                        <?php echo $flag['is_enabled'] ? 'Disable' : 'Enable'; ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endforeach; ?>

        <!-- ── Role permissions matrix ────────────────────────────────────── -->
        <div class="content-card" style="margin-bottom:24px;">
            <h2 style="margin-bottom:4px;">Role Permissions</h2>
            <p class="muted-text" style="margin-bottom:16px;">
                Fine-tune what each role can do inside every module: <strong>View</strong>,
                <strong>Create</strong>, <strong>Edit</strong> and <strong>Delete</strong>.
                A role only gets an action when its module above is also enabled.
                SUPER_ADMIN always has full access.
            </p>

            <div class="perm-tabs" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px;">
                <?php foreach (permission_roles() as $i => $role): ?>
                    <button type="button"
                            class="btn-sm perm-tab <?php echo $i === 0 ? 'perm-tab-active' : ''; ?>"
                            data-role-tab="<?php echo e($role); ?>"
                            style="<?php echo $i === 0 ? 'background:var(--text-body,#102a43);color:#fff;' : ''; ?>">
                        <?php echo e($roleLabels[$role] ?? $role); ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <?php foreach (permission_roles() as $i => $role): ?>
                <div class="perm-panel" data-role-panel="<?php echo e($role); ?>"
                     style="<?php echo $i === 0 ? '' : 'display:none;'; ?>">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="action" value="save_permissions">
                        <input type="hidden" name="role" value="<?php echo e($role); ?>">

                        <div class="table-scroll">
                            <table>
                                <thead>
                                <tr>
                                    <th>Module</th>
                                    <?php foreach ($permActions as $aKey => $aLabel): ?>
                                        <th style="text-align:center;width:90px;"><?php echo e($aLabel); ?></th>
                                    <?php endforeach; ?>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($permModules as $moduleKey => $moduleLabel): ?>
                                    <?php
                                    $bits      = $permMap[$role][$moduleKey] ?? default_role_permission($role, $moduleKey);
                                    $isEnabled = is_feature_enabled($moduleKey);
                                    ?>
                                    <tr>
                                        <td style="font-weight:600;">
                                            <?php echo e($moduleLabel); ?>
                                            <?php if ($isEnabled): ?>
                                                <span class="pill pill-success" style="margin-left:6px;font-weight:600;">Released</span>
                                            <?php else: ?>
                                                <span class="pill pill-danger" style="margin-left:6px;font-weight:600;">Hidden</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php foreach ($permActions as $aKey => $aLabel): ?>
                                            <?php $applies = action_applies($moduleKey, $aKey); ?>
                                            <td style="text-align:center;">
                                                <?php if ($applies): ?>
                                                    <input type="checkbox"
                                                           name="perm[<?php echo e($moduleKey); ?>][<?php echo e($aKey); ?>]"
                                                           value="1"
                                                           <?php echo !empty($bits[$aKey]) ? 'checked' : ''; ?>
                                                           aria-label="<?php echo e($moduleLabel . ' — ' . $aLabel); ?>">
                                                <?php else: ?>
                                                    <input type="checkbox" disabled
                                                           title="Not applicable to this module"
                                                           aria-label="<?php echo e($moduleLabel . ' — ' . $aLabel . ' (not applicable)'); ?>">
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div style="margin-top:16px;display:flex;gap:8px;align-items:center;">
                            <button type="submit" class="primary-btn">Save <?php echo e($roleLabels[$role] ?? $role); ?> Permissions</button>
                            <span class="muted-text" style="font-size:12px;">Saving applies only to this role's tab.</span>
                        </div>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>

    </div>

<script>
(function () {
    var tabs = document.querySelectorAll('.perm-tab');
    var panels = document.querySelectorAll('.perm-panel');

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            var role = tab.getAttribute('data-role-tab');

            tabs.forEach(function (t) {
                var on = t === tab;
                t.classList.toggle('perm-tab-active', on);
                t.style.background = on ? 'var(--text-body, #102a43)' : '';
                t.style.color = on ? '#fff' : '';
            });

            panels.forEach(function (p) {
                p.style.display = p.getAttribute('data-role-panel') === role ? '' : 'none';
            });
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
