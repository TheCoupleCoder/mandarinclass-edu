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

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

        <div class="content-card" style="margin-bottom:20px;background:#fffbeb;border-left:4px solid #f59e0b;padding:16px 20px;">
            <strong>Note:</strong> SUPER_ADMIN always has full access regardless of these settings.
            Disabling a feature hides it from the sidebar and blocks direct URL access for Admin, Teacher, and Student roles.
        </div>

        <?php foreach ($grouped as $category => $items): ?>
        <div class="content-card" style="margin-bottom:24px;">
            <h2 style="margin-bottom:4px;"><?php echo e($category); ?></h2>
            <p class="muted-text" style="margin-bottom:20px;">
                <?php echo $category === 'Admin Modules' ? 'Control which admin modules are accessible to ADMIN-role users.' : 'Control which user portals are open for login and access.'; ?>
            </p>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Module / Feature</th>
                        <th style="padding:12px;text-align:left;">Description</th>
                        <th style="padding:12px;text-align:center;width:110px;">Status</th>
                        <th style="padding:12px;text-align:center;width:120px;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($items as $flag): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:14px;font-weight:600;"><?php echo e($flag['label']); ?></td>
                            <td style="padding:14px;color:#555;"><?php echo e($flag['description']); ?></td>
                            <td style="padding:14px;text-align:center;">
                                <?php if ($flag['is_enabled']): ?>
                                    <span style="background:#d1fae5;color:#065f46;padding:4px 12px;border-radius:20px;font-size:13px;font-weight:600;">
                                        Released
                                    </span>
                                <?php else: ?>
                                    <span style="background:#fee2e2;color:#991b1b;padding:4px 12px;border-radius:20px;font-size:13px;font-weight:600;">
                                        Hidden
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td style="padding:14px;text-align:center;">
                                <form method="post" style="display:inline;">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="flag_key" value="<?php echo e($flag['flag_key']); ?>">
                                    <input type="hidden" name="is_enabled" value="<?php echo $flag['is_enabled'] ? '0' : '1'; ?>">
                                    <button type="submit"
                                        style="padding:7px 16px;border:none;border-radius:6px;cursor:pointer;font-weight:600;font-size:13px;
                                               <?php echo $flag['is_enabled']
                                                   ? 'background:#fee2e2;color:#991b1b;'
                                                   : 'background:#d1fae5;color:#065f46;'; ?>">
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

    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
