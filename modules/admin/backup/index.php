<?php

require_once __DIR__ . '/../../../includes/auth.php';
require_login();

// Full database backup is a SUPER_ADMIN-only tool (not a flag/permission-gated
// module). Block everyone else, including ADMIN, at the page level.
if (!access_gate('@system.backup', current_user_role() === ROLE_SUPER_ADMIN)) {
    redirect('index.php');
}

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
        (string)$value
    ) . "'";
}

function generateDatabaseBackup(PDO $pdo)
{
    $sqlDump  = "-- Mandarin EDU Portal Database Backup\n";
    $sqlDump .= "-- Generated At: " . date('Y-m-d H:i:s') . "\n";
    $sqlDump .= "-- ------------------------------------------------------\n\n";
    $sqlDump .= "SET NAMES utf8mb4;\n";
    $sqlDump .= "SET FOREIGN_KEY_CHECKS=0;\n";
    $sqlDump .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n\n";

    $tablesStmt = $pdo->query("SHOW TABLES");
    $tables = $tablesStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($tables as $table) {
        $sqlDump .= "-- ------------------------------------------------------\n";
        $sqlDump .= "-- Table structure for `$table`\n";
        $sqlDump .= "-- ------------------------------------------------------\n\n";

        $createStmt = $pdo->query("SHOW CREATE TABLE `$table`");
        $createRow = $createStmt->fetch(PDO::FETCH_ASSOC);

        $createTableSql = $createRow['Create Table'] ?? array_values($createRow)[1];

        // MySQL 8.0 emits utf8mb4_0900_* collations that MySQL 5.7 / MariaDB do not
        // recognise (causes error 1273). Normalise to the widely-compatible one.
        $createTableSql = preg_replace('/utf8mb4_0900_\w+/', 'utf8mb4_unicode_ci', $createTableSql);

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

// Stream the download BEFORE any HTML is sent so the .sql file contains only SQL.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    try {
        $backupContent = generateDatabaseBackup($pdo);
        $filename = 'mandarin_edu_backup_' . date('Ymd_His') . '.sql';

        // Drop any buffered output to guarantee a clean SQL file.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($backupContent));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');

        audit_log('DOWNLOAD_BACKUP', 'BACKUP', 'Downloaded database backup file.');

        echo $backupContent;
        exit;
    } catch (Exception $e) {
        $error = 'Failed to generate database backup.';
    }
}

$pageTitle = 'Database Backup';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Database Backup</h1>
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
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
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
                <li>To try a release on real data first: download a backup here, then load it on the staging site
                    (staging: Settings &gt; Load production copy).</li>
            </ul>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
