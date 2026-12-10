<?php
/**
 * Load production copy — Owner only, staging site only (2026-12).
 *
 * Replaces the staging database with the live portal's data, so the next
 * release can be tried on real data before it goes live. Two ways:
 *
 *  1) Copy straight from the live database. The From (live) and To (staging)
 *     databases are set in config/staging.php on the staging server (see
 *     config/staging.sample.php). The live database is only read.
 *  2) Upload the .sql file downloaded from Backup on the live portal.
 *
 * The live portal is never written to: this page only works on a site whose
 * config/app.php says define('APP_ENV', 'staging').
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

// Owner only, as themselves (not through "Log in as").
if (!access_gate('@system.backup', current_user_role() === ROLE_SUPER_ADMIN) || !empty($_SESSION['impersonator_id'])) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$isStaging = app_is_staging();
$limit     = staging_upload_limit();
$error     = '';
$done      = null;
$who       = (string)($_SESSION['full_name'] ?? 'Owner');

/*
 * From / To settings (staging only). Each side gets a status line; the
 * direct copy is offered only when both connect and are different databases.
 */
$cfg    = $isStaging ? staging_config() : null;
$side   = ['from' => null, 'to' => null];   // ['ok' => bool, 'label' => string, 'note' => string]
$canDirect = false;
$fromPdo = $toPdo = null;
if ($cfg !== null) {
    if ($cfg['from'] === null) {
        $side['from'] = ['ok' => false, 'label' => 'Not set', 'note' => 'Fill in "from" (the live database) in config/staging.php.'];
    } else {
        $label = $cfg['from']['dbName'] . ' on ' . $cfg['from']['host'] . ' (user ' . ($cfg['from']['username'] ?: '—') . ')';
        try {
            $fromPdo = staging_connect($cfg['from'], 'From');
            $o = staging_list_objects($fromPdo);
            $side['from'] = ['ok' => true, 'label' => $label, 'note' => 'Connected · ' . count($o['tables']) . ' tables'];
        } catch (RuntimeException $e) {
            $side['from'] = ['ok' => false, 'label' => $label, 'note' => $e->getMessage()];
        }
    }

    $label = 'To';
    try {
        if ($cfg['to'] === null) {
            $toPdo = (new Database())->connect();
            $ownName = (string)$toPdo->query('SELECT DATABASE()')->fetchColumn();
            $label = $ownName . ' (this staging site\'s own database)';
        } else {
            $label = $cfg['to']['dbName'] . ' on ' . $cfg['to']['host'] . ' (user ' . ($cfg['to']['username'] ?: '—') . ')';
            $toPdo = staging_connect($cfg['to'], 'To');
        }
        $o = staging_list_objects($toPdo);
        $side['to'] = ['ok' => true, 'label' => $label, 'note' => 'Connected · ' . count($o['tables']) . ' tables now'];
    } catch (RuntimeException $e) {
        $side['to'] = ['ok' => false, 'label' => $label, 'note' => $e->getMessage()];
    }

    if ($fromPdo && $toPdo && staging_db_identity($fromPdo) === staging_db_identity($toPdo)) {
        $side['to']['ok'] = false;
        $side['to']['note'] = 'From and To point at the same database. To must be the staging database.';
    }
    $canDirect = $side['from']['ok'] && $side['to']['ok'];
}
$toIsOwn = $cfg === null || $cfg['to'] === null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $how = (string)($_POST['how'] ?? 'file');

    if (!$isStaging) {
        $error = 'This is the live portal. A production copy can only be loaded on the staging site.';
    } elseif (trim((string)($_POST['confirm'] ?? '')) !== 'REPLACE') {
        $error = 'Type REPLACE in the box to confirm.';
    } elseif ($how === 'direct') {
        if (!$canDirect) {
            $error = 'The From / To databases are not ready (see above). Nothing was changed.';
        } else {
            try {
                $r = staging_copy_database($fromPdo, $toPdo);
                $done = ['how' => 'direct', 'tables' => $r['tables'], 'rows' => $r['rows'], 'toOwn' => $toIsOwn,
                         'from' => $side['from']['label'], 'to' => $side['to']['label']];
                audit_log('STAGING_LOAD_COPY', 'SYSTEM',
                    $who . ' copied the live database "' . $cfg['from']['dbName'] . '" into staging ('
                    . $r['tables'] . ' tables, ' . number_format($r['rows']) . ' rows). Everything that was in the staging database before was replaced.',
                    ['changes' => [['Staging data', 'Previous staging data', 'Copy of ' . $cfg['from']['dbName'] . ' (live)']]]);
            } catch (Throwable $e) {
                $error = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Copying stopped part-way: ' . $e->getMessage() . ' Staging may now be incomplete; copy again.';
                error_log('Staging direct copy failed: ' . $e->getMessage());
            }
        }
    } else {
        $file = $_FILES['backup_file'] ?? null;
        $name = (string)($file['name'] ?? '');
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $error = 'Choose the .sql file you downloaded from Backup on the live portal.';
        } elseif (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            $error = 'That file is larger than this server accepts (' . number_format($limit / 1048576, 0) . ' MB). '
                . 'Raise upload_max_filesize and post_max_size in cPanel > MultiPHP INI Editor for the staging site, or upload the file as .sql.gz.';
        } elseif ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $error = 'The upload did not arrive in full. Please try again.';
        } elseif (!preg_match('/\.sql(\.gz)?$/i', $name)) {
            $error = 'Only .sql or .sql.gz files from Backup can be loaded.';
        } else {
            $pdo = (new Database())->connect();
            try {
                // 1) Read the whole file first: nothing is deleted if it is cut off
                //    or is not a backup of this portal.
                [, $tableCount] = staging_check_sql($file['tmp_name']);

                // 2) Empty this staging database and load the copy.
                staging_import_sql($pdo, $file['tmp_name']);

                $done = ['how' => 'file', 'file' => $name, 'size' => (int)$file['size'], 'tables' => $tableCount, 'toOwn' => true];
                $sizeText = number_format(((int)$file['size']) / 1048576, 1) . ' MB';
                audit_log('STAGING_LOAD_COPY', 'SYSTEM',
                    $who . ' loaded the production copy "' . $name . '" into staging (' . $tableCount . ' tables, '
                    . $sizeText . '). Everything that was on staging before was replaced.',
                    ['changes' => [['Staging data', 'Previous staging data', 'Copy of ' . $name]]]);
            } catch (Throwable $e) {
                $error = $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'Loading stopped part-way: ' . $e->getMessage() . ' Staging may now be incomplete; load the file again.';
                error_log('Staging load failed: ' . $e->getMessage());
            } finally {
                @unlink($file['tmp_name']);
            }
        }
    }
}

$pageTitle = 'Load production copy';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Load production copy</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if (!$isStaging): ?>
                <h2>This is the live portal</h2>
                <p>Production data can only be <em>loaded</em> on the staging site, so nothing here can overwrite the live portal.</p>
                <ol>
                    <li>Sign in to the staging site as the Owner and open Settings &gt; <strong>Load production copy</strong>.</li>
                    <li>Copy straight from the live database (set up in staging's <code>config/staging.php</code>),
                        or download the .sql file from <a href="<?php echo BASE_URL; ?>/modules/admin/backup/index.php">Backup</a> here and upload it there.</li>
                </ol>
                <p class="muted-text">A site counts as staging when its own <code>config/app.php</code> has
                    <code>define('APP_ENV', 'staging');</code>.</p>
            <?php elseif ($done): ?>
                <div class="alert-success">
                    <?php if ($done['how'] === 'direct'): ?>
                        Copied the live database into staging:
                        <?php echo (int)$done['tables']; ?> tables, <?php echo number_format((int)$done['rows']); ?> rows.<br>
                        <small>From <?php echo e($done['from']); ?> → To <?php echo e($done['to']); ?></small>
                    <?php else: ?>
                        Staging now holds the production copy <strong><?php echo e($done['file']); ?></strong>
                        (<?php echo (int)$done['tables']; ?> tables, <?php echo number_format($done['size'] / 1048576, 1); ?> MB).
                    <?php endif; ?>
                </div>
                <h2>Next</h2>
                <ol>
                    <?php if ($done['toOwn']): ?>
                        <li>Staging's accounts and passwords are now the live portal's. If this page signs you out, sign in with your <strong>live</strong> password.</li>
                    <?php endif; ?>
                    <li>Run the new release's SQL here first, exactly as you will on the live portal (see <code>deployemnt_folder/README.md</code>).</li>
                    <li>Check the pages and flows the release changes. Emails are never sent from staging; they show as "Skipped" in Settings &gt; Email.</li>
                    <li>When everything works, deploy to the live portal.</li>
                </ol>
                <p class="muted-text">Uploaded files (receipts, profile pictures, videos) are not in the database, so they can show as missing on staging.</p>
            <?php else: ?>
                <p>Replace <strong>everything</strong> in the staging database with the live portal's data,
                    so you can test the next release on real data before deploying it.</p>

                <?php if ($error): ?>
                    <div class="alert-error"><?php echo e($error); ?></div>
                <?php endif; ?>

                <div class="alert-warning">
                    All staging data (and any testing done on it) is deleted and replaced. The live portal is only read, never changed.
                </div>

                <h2>1. Copy straight from the live database</h2>
                <?php if ($cfg === null): ?>
                    <p>Not set up yet. On the staging server, copy <code>config/staging.sample.php</code> to
                        <code>config/staging.php</code> and fill in:</p>
                    <ul>
                        <li><strong>from</strong>: the live portal's database (best with a MySQL user that can only read it);</li>
                        <li><strong>to</strong>: the staging database. Leave its <code>dbName</code> empty to use this site's own database.</li>
                    </ul>
                    <p class="muted-text">Until then, use the upload below.</p>
                <?php else: ?>
                    <table class="data-table" style="max-width:820px">
                        <tbody>
                        <?php foreach (['from' => 'From (live, read only)', 'to' => 'To (staging, replaced)'] as $k => $title): ?>
                            <tr>
                                <th style="width:200px;text-align:left"><?php echo e($title); ?></th>
                                <td>
                                    <?php echo e($side[$k]['label']); ?><br>
                                    <small style="color:<?php echo $side[$k]['ok'] ? '#15803d' : '#b91c1c'; ?>">
                                        <?php echo $side[$k]['ok'] ? '✓ ' : '✗ '; ?><?php echo e($side[$k]['note']); ?>
                                    </small>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="muted-text">Change these in <code>config/staging.php</code> on the staging server.</p>

                    <?php if ($canDirect): ?>
                        <form method="post"
                              onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Copying… keep this page open';">
                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                            <input type="hidden" name="how" value="direct">
                            <p>
                                <label for="confirm_direct"><strong>Type REPLACE to confirm</strong></label><br>
                                <input type="text" id="confirm_direct" name="confirm" class="filter-input" autocomplete="off" required pattern="REPLACE">
                            </p>
                            <button type="submit" class="primary-btn">Copy live data to staging</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>

                <h2 style="margin-top:28px">2. Or upload a backup file</h2>
                <ol>
                    <li>On the <strong>live</strong> portal, open Settings &gt; Backup and download the .sql file.</li>
                    <li>Upload it below. The whole file is checked first; if it is cut off or is not a backup of this portal, nothing is changed.</li>
                </ol>
                <p class="muted-text">The file holds real students' details: delete it from your computer when you are done.</p>

                <form method="post" enctype="multipart/form-data"
                      onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Loading… keep this page open';">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="how" value="file">
                    <p>
                        <label for="backup_file"><strong>Backup file</strong> (.sql or .sql.gz)</label><br>
                        <input type="file" id="backup_file" name="backup_file" accept=".sql,.gz" required>
                        <br><small class="muted-text">Largest file this server accepts: <?php echo $limit ? number_format($limit / 1048576, 0) . ' MB' : 'unknown'; ?>.</small>
                    </p>
                    <p>
                        <label for="confirm"><strong>Type REPLACE to confirm</strong></label><br>
                        <input type="text" id="confirm" name="confirm" class="filter-input" autocomplete="off" required pattern="REPLACE">
                    </p>
                    <button type="submit" class="primary-btn">Replace staging data</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
