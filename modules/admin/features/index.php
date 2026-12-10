<?php
$pageTitle = 'Feature Flags';

require_once __DIR__ . '/../../../includes/header.php';

if (!access_gate('@system.switches', current_user_role() === ROLE_SUPER_ADMIN)) {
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
    ['module_packages',   'Packages & Credits','Set up packages by level, credits and price; manage student credit balances.', 'Admin Modules'],
    ['module_attendance', 'Attendance',        'Take and review attendance for class sessions.',            'Admin Modules'],
    ['module_billing',    'Billing',           'Generate invoices, record payments, and waive fees.',       'Admin Modules'],
    ['module_reports',    'Reports',           'View attendance, billing, and student reports.',            'Admin Modules'],
    ['module_audit',      'Audit Logs',        'View system activity and login audit trail.',               'Admin Modules'],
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

// Email notifications ship OFF by default — opt in only once SMTP is verified.
$pdo->prepare("
    INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
    VALUES ('feature_email_notifications', 'Email Notifications',
            'Send automated emails (e.g. payment received) to students. The Super Admin Email Test tool stays available regardless.',
            'Notifications', 0)
")->execute();

// Teacher intro videos ship OFF — release once teachers are briefed and the
// uploads folder is confirmed writable in production.
$pdo->prepare("
    INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
    VALUES ('feature_teacher_videos', 'Teacher Intro Videos',
            'Let teachers add a self-introduction video (embed link or upload) to their profile.',
            'Portals', 0)
")->execute();

// Public online enrolment ships OFF: the form is built but submission is not
// wired yet (phase 2), and this page is on the open internet. Release it only
// once enrolment submissions are actually being received and reviewed.
$pdo->prepare("
    INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
    VALUES ('feature_public_enrollment', 'Public Online Enrolment',
            'Show the public enrolment form linked from the class schedule page. Leave off while enrolment submissions are not yet processed — visitors are sent to WhatsApp instead.',
            'Public Site', 0)
")->execute();

// Public teacher applications ship OFF — another unauthenticated form on the
// open internet. Applications only become accounts once an Admin approves them.
$pdo->prepare("
    INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
    VALUES ('feature_teacher_applications', 'Public Teacher Applications',
            'Show the public \"Teach with us\" application form. Applications wait for an Admin to approve them before any teacher account is created.',
            'Public Site', 0)
")->execute();

// The new Roles & permissions screens ship OFF (permission redesign, phase 2).
access_ensure_roles_editor_flag($pdo);

// Database Backup is a SUPER_ADMIN-only tool gated by role (not this flag), so its
// flag is meaningless here — remove it from release control. Safe and idempotent.
$pdo->prepare("DELETE FROM feature_flags WHERE flag_key = 'module_backup'")->execute();

// Permission matrix: create + seed the role_permissions table on first run.
ensure_role_permissions_table($pdo);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_permissions' && access_phase5_active()) {
    $error = 'Every area now uses the new Roles & permissions; the old permission table is no longer used.';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_permissions') {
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

    $checkStmt = $pdo->prepare("SELECT id, is_enabled FROM feature_flags WHERE flag_key = :flag_key LIMIT 1");
    $checkStmt->execute(['flag_key' => $flagKey]);
    $flagRow = $checkStmt->fetch();

    if (!$flagRow) {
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
            ($newStatus ? 'Turned on' : 'Turned off') . ' the feature "' . ($labelVal ?: $flagKey) . '" (' . $flagKey . ')',
            ['entity' => ['setting', 0, 'Features'],
             'changes' => [[$labelVal ?: $flagKey, (int)$flagRow['is_enabled'] ? 'On' : 'Off', $newStatus ? 'On' : 'Off']]]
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

$releasedCount = 0;
foreach ($flags as $flag) {
    if ($flag['is_enabled']) {
        $releasedCount++;
    }
}
$totalCount = count($flags);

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

<style>
    .feature-row { display:flex; align-items:center; gap:14px; padding:13px 14px;
                   border:1px solid var(--border-light); border-radius:10px; margin-bottom:8px;
                   background:var(--card-bg); }
    .feature-row .feature-meta { flex:1; min-width:0; }
    .feature-row .feature-name { font-weight:600; }
    .feature-row .feature-desc { color:var(--text-muted); font-size:13px; margin-top:2px; }
    .feature-row.is-hidden { opacity:0.72; }
    .perm-na { color:var(--text-muted); user-select:none; }
    tr.perm-row-hidden { opacity:0.5; }
    tr.perm-row-hidden td:first-child { font-style:italic; }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Feature Flags &amp; Permissions</h1>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error" style="margin-bottom:20px;"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert-success" style="margin-bottom:20px;"><?php echo e($success); ?></div>
        <?php endif; ?>

        <div class="content-card" style="margin-bottom:20px;">
            <div class="page-title-row">
                <div>
                    <h2 style="margin:0 0 4px;">Release Control</h2>
                    <p class="muted-text" style="margin:0;">
                        Switch features on or off, then fine-tune what each role can do below.
                        <strong><?php echo $releasedCount; ?> of <?php echo $totalCount; ?></strong> features released.
                    </p>
                </div>
            </div>
            <div class="alert-notice" style="margin-top:14px;margin-bottom:0;">
                <strong>How it works:</strong>
                <span class="pill pill-success">Released</span> = visible to Admin / Teacher / Student.
                <span class="pill pill-danger">Hidden</span> = removed from their sidebar and blocked by direct URL.
                <strong>SUPER_ADMIN always sees everything</strong>, regardless of these settings.
            </div>
        </div>

        <?php foreach ($grouped as $category => $items): ?>
        <?php
        $categoryBlurbs = [
            'Admin Modules'  => 'Control which admin modules are accessible to ADMIN-role users.',
            'Portals'        => 'Control which user portals are open for login and access.',
            'Online Classes' => 'Control the online class booking feature for teachers and students.',
            'Notifications'  => 'Control automated email notifications (requires SMTP set up in config/mail.php).',
        ];
        ?>
        <div class="content-card" style="margin-bottom:20px;">
            <h2 style="margin-bottom:2px;"><?php echo e($category); ?></h2>
            <p class="muted-text" style="margin:0 0 16px;"><?php echo e($categoryBlurbs[$category] ?? ''); ?></p>

            <?php foreach ($items as $flag): ?>
                <div class="feature-row <?php echo $flag['is_enabled'] ? '' : 'is-hidden'; ?>">
                    <div class="feature-meta">
                        <div class="feature-name"><?php echo e($flag['label']); ?></div>
                        <div class="feature-desc"><?php echo e($flag['description']); ?></div>
                    </div>
                    <span class="pill <?php echo $flag['is_enabled'] ? 'pill-success' : 'pill-danger'; ?>" style="white-space:nowrap;">
                        <?php echo $flag['is_enabled'] ? 'Released' : 'Hidden'; ?>
                    </span>
                    <form method="post" style="margin:0;">
                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                        <input type="hidden" name="flag_key" value="<?php echo e($flag['flag_key']); ?>">
                        <input type="hidden" name="is_enabled" value="<?php echo $flag['is_enabled'] ? '0' : '1'; ?>">
                        <button type="submit" class="<?php echo $flag['is_enabled'] ? 'btn-sm btn-sm-disable' : 'btn-sm btn-sm-enable'; ?>">
                            <?php echo $flag['is_enabled'] ? 'Hide' : 'Release'; ?>
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>

        <?php if (!access_phase5_active()): /* phase 5 lock: the old matrix no longer applies */ ?>
        <!-- ── Role permissions matrix ────────────────────────────────────── -->
        <div class="content-card" style="margin-bottom:24px;">
            <h2 style="margin-bottom:4px;" id="permissions">Role Permissions</h2>
            <p class="muted-text" style="margin-bottom:16px;">
                Fine-tune what each role can do inside every module: <strong>View</strong>,
                <strong>Create</strong>, <strong>Edit</strong> and <strong>Delete</strong>.
                A blank <span class="perm-na">—</span> means the action doesn't apply to that module.
                A role only gets an action when its module is also <em>Released</em> above.
                SUPER_ADMIN always has full access.
            </p>
            <?php if ($liveAreaLabels = array_map(fn($a) => access_areas()[$a]['label'], access_live_areas())): ?>
                <div class="alert-warning" style="margin-bottom:16px;">
                    These areas now use the new Roles &amp; permissions, so the ticks below no longer apply to them:
                    <strong><?php echo e(implode(', ', $liveAreaLabels)); ?></strong>.
                </div>
            <?php endif; ?>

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
                                        <th style="text-align:center;width:80px;"><?php echo e($aLabel); ?></th>
                                    <?php endforeach; ?>
                                    <th style="text-align:center;width:70px;">All</th>
                                </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($permModules as $moduleKey => $moduleLabel): ?>
                                    <?php
                                    $bits      = $permMap[$role][$moduleKey] ?? default_role_permission($role, $moduleKey);
                                    $isEnabled = is_feature_enabled($moduleKey);
                                    ?>
                                    <tr class="<?php echo $isEnabled ? '' : 'perm-row-hidden'; ?>">
                                        <td style="font-weight:600;">
                                            <?php echo e($moduleLabel); ?>
                                            <?php if (!$isEnabled): ?>
                                                <span class="pill pill-danger" style="margin-left:6px;font-weight:600;"
                                                      title="This module is Hidden, so these permissions are inactive until you Release it.">Hidden</span>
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
                                                    <span class="perm-na" title="Not applicable to this module">—</span>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td style="text-align:center;">
                                            <input type="checkbox" data-row-all
                                                   title="Tick/untick all applicable actions in this row"
                                                   aria-label="Toggle all actions for <?php echo e($moduleLabel); ?>">
                                        </td>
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
        <?php else: ?>
        <div class="content-card" style="margin-bottom:24px;">
            <h2 style="margin-bottom:4px;" id="permissions">Role Permissions</h2>
            <p class="muted-text" style="margin:0;">
                Every area now uses the new rules. Set what each role can do in
                <a href="<?php echo BASE_URL; ?>/modules/admin/roles/index.php">Settings → Roles &amp; permissions</a>.
            </p>
        </div>
        <?php endif; ?>

    </div>

<script>
(function () {
    // Role tab switching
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

    // Per-row "All" toggle: tick/untick every applicable checkbox in that row
    document.querySelectorAll('[data-row-all]').forEach(function (master) {
        master.addEventListener('change', function () {
            var row = master.closest('tr');
            row.querySelectorAll('input[type=checkbox]:not([data-row-all]):not([disabled])').forEach(function (cb) {
                cb.checked = master.checked;
            });
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
