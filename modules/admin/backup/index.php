<?php
$pageTitle = 'Database Backup';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_backup');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';

function backupSqlValue($value)
{
    if ($value === null) {
        return 'NULL';
    }

    return "'" . str_replace(
        ["\\", "\0", "\n", "\r", "'", '"', "\x1a"],
        ["\\\\", "\\0", "\\n", "\\r", "\\'", '\\"', "\\Z"],
        $value
    ) . "'";
}

function generateDatabaseBackup(PDO $pdo)
{
    $sqlDump = '';
    $sqlDump .= "-- Mandarin EDU Portal Database Backup\n";
    $sqlDump .= "-- Generated At: " . date('Y-m-d H:i:s') . "\n";
    $sqlDump .= "-- ------------------------------------------------------\n\n";
    $sqlDump .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

    $tablesStmt = $pdo->query("SHOW TABLES");
    $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        $sqlDump .= "-- ------------------------------------------------------\n";
        $sqlDump .= "-- Table structure for `$table`\n";
        $sqlDump .= "-- ------------------------------------------------------\n\n";

        $createStmt = $pdo->query("SHOW CREATE TABLE `$table`");
        $createRow = $createStmt->fetch(PDO::FETCH_ASSOC);

        $createTableSql = $createRow['Create Table'] ?? array_values($createRow)[1];

        $sqlDump .= "DROP TABLE IF EXISTS `$table`;\n";
        $sqlDump .= $createTableSql . ";\n\n";

        $sqlDump .= "-- ------------------------------------------------------\n";
        $sqlDump .= "-- Data for `$table`\n";
        $sqlDump .= "-- ------------------------------------------------------\n\n";

        $rowsStmt = $pdo->query("SELECT * FROM `$table`");
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $columns = array_map(function ($column) {
                return "`$column`";
            }, array_keys($row));

            $values = array_map('backupSqlValue', array_values($row));

            $sqlDump .= "INSERT INTO `$table` (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $values) . ");\n";
        }

        $sqlDump .= "\n";
    }

    $sqlDump .= "SET FOREIGN_KEY_CHECKS=1;\n";

    return $sqlDump;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $backupContent = generateDatabaseBackup($pdo);

        $filename = 'mandarin_edu_backup_' . date('Ymd_His') . '.sql';

        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($backupContent));
        
        audit_log('DOWNLOAD_BACKUP', 'BACKUP', 'Downloaded database backup file.');
        echo $backupContent;
        exit;
    } catch (Exception $e) {
        $error = 'Failed to generate database backup.';
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Database Backup</h1>

        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Database Backup</h2>
                    <p class="muted-text">
                        Download a SQL backup of the current portal database before making major changes.
                    </p>
                </div>
            </div>

            <?php if ($error): ?>
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <div class="alert-warning">
                Please keep backup files private. They may contain user details, student information, billing records, and attendance data.
            </div>

            <form method="post" onsubmit="return confirm('Download database backup now?');">
                <button type="submit" class="primary-btn">
                    Download Database Backup
                </button>
            </form>
        </div>

        <div class="content-card">
            <h2>Recommended Backup Practice</h2>

            <ul>
                <li>Download a backup before changing database structure.</li>
                <li>Download a backup before uploading new PHP files.</li>
                <li>Keep at least one weekly backup outside cPanel.</li>
                <li>Do not share SQL backup files through WhatsApp unless necessary.</li>
            </ul>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>