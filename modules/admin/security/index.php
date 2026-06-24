<?php
/**
 * Admin → Security (File Integrity Monitor dashboard).
 *
 * ADMIN + SUPER_ADMIN. Shows the current integrity state — webshell
 * canary, modified/new/missing files vs the baseline — plus the recent scan log,
 * and lets an admin re-baseline after a legitimate deploy.
 *
 * The authoritative, alerting scan still runs from cron (security/fim-scan.php);
 * this page is a live read-only view + the re-baseline control.
 */

$pageTitle = 'Security';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../security/file_integrity.php';
$fimCfg = require __DIR__ . '/../../../security/fim-config.php';

$notice = '';
$noticeType = 'success';

// header.php already enforced CSRF on POST.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rebaseline') {
    $snap = fim_snapshot($fimCfg);
    $inv  = !empty($fimCfg['fulltree']['enabled']) ? fim_full_inventory($fimCfg) : null;
    if (fim_save_baseline($fimCfg, $snap, $inv)) {
        audit_log('FIM_BASELINE', 'SECURITY', 'Re-baselined file integrity monitor: ' . count($snap) . ' files.');
        $notice = 'Baseline updated — ' . count($snap) . ' files re-hashed. Future scans compare against this state.';
    } else {
        $noticeType = 'error';
        $notice = 'Could not write the baseline file (' . e($fimCfg['baseline_file']) . '). Check that the security/ folder is writable by the web user.';
    }
}

// Live state.
$baseline = fim_load_baseline($fimCfg);
$canary   = fim_scan_forbidden($fimCfg);
$diff     = ['modified' => [], 'new' => [], 'missing' => []];
$ftNew    = [];
$watchCount = 0;

if ($baseline) {
    $current    = fim_snapshot($fimCfg);
    $watchCount = count($current);
    $diff       = fim_diff($baseline['files'] ?? [], $current);

    if (!empty($fimCfg['fulltree']['enabled']) && isset($baseline['inventory'])) {
        $ftNew = fim_inventory_new($baseline['inventory'], fim_full_inventory($fimCfg), $fimCfg);
    }
}

// Full-tree new-file detection (when available) supersedes the hashed-watch "new"
// list, which is a subset of it — so we don't double-count.
$fullTreeOn = !empty($fimCfg['fulltree']['enabled']) && isset($baseline['inventory']);
$newFiles   = $fullTreeOn ? $ftNew : $diff['new'];

$suspiciousNew = array_filter($newFiles, fn($f) => fim_is_suspicious_ext($f, $fimCfg));
$totalIssues   = count($canary) + count($newFiles) + count($diff['modified']) + count($diff['missing']);
$isCritical    = count($canary) > 0 || count($suspiciousNew) > 0;

// Recent log tail (last 60 lines).
$logTail = [];
if (is_file($fimCfg['log_file'])) {
    $lines = @file($fimCfg['log_file'], FILE_IGNORE_NEW_LINES) ?: [];
    $logTail = array_slice($lines, -60);
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Security — File Integrity</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($notice !== ''): ?>
            <div style="padding:12px 16px;border-radius:8px;margin-bottom:18px;font-size:14px;
                <?php echo $noticeType === 'error'
                    ? 'background:#ffe4e4;color:#b30024;'
                    : 'background:#e3f5e8;color:#1c7a3d;'; ?>">
                <?php echo e($notice); ?>
            </div>
        <?php endif; ?>

        <!-- Status banner -->
        <div class="content-card" style="border-left:6px solid <?php
            echo !$baseline ? '#b36633' : ($totalIssues === 0 ? '#1c7a3d' : ($isCritical ? '#b30024' : '#c47a00')); ?>;">
            <?php if (!$baseline): ?>
                <h2 style="margin-top:0;">No baseline yet</h2>
                <p class="muted-text">
                    The monitor needs a trusted snapshot to compare against. Create one now — do this only
                    when you are confident the current files are clean (e.g. right after a known-good deploy).
                </p>
            <?php elseif ($totalIssues === 0): ?>
                <h2 style="margin-top:0;color:#1c7a3d;">&#10003; All clear</h2>
                <p class="muted-text">
                    <?php echo (int)$watchCount; ?> watched files match the baseline taken
                    <?php echo e($baseline['created_at'] ?? '?'); ?>. No forbidden files in uploads.
                </p>
            <?php else: ?>
                <h2 style="margin-top:0;color:<?php echo $isCritical ? '#b30024' : '#c47a00'; ?>;">
                    <?php echo $isCritical ? '&#9888; CRITICAL — possible compromise' : '&#9888; Changes detected'; ?>
                </h2>
                <p class="muted-text">
                    <?php echo (int)$totalIssues; ?> issue(s) vs the baseline taken <?php echo e($baseline['created_at'] ?? '?'); ?>.
                    If this was your own deploy, review then re-baseline. If not, treat the server as compromised.
                </p>
            <?php endif; ?>

            <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;">
                <form method="post" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="rebaseline">
                    <button type="submit" class="primary-btn"
                        onclick="return confirm('Re-baseline now? This trusts ALL current files as clean. Only do this after a legitimate deploy.');">
                        <?php echo $baseline ? 'Re-baseline (trust current files)' : 'Create baseline now'; ?>
                    </button>
                </form>
                <a href="<?php echo BASE_URL; ?>/modules/admin/security/index.php" class="primary-btn"
                   style="background:#6e3415;">Rescan now</a>
            </div>
        </div>

        <!-- Issue breakdown -->
        <?php if ($baseline && $totalIssues > 0): ?>
        <div class="dashboard-grid">
            <div class="dashboard-card"><h3>Webshell canary</h3><div class="number" style="color:<?php echo count($canary)?'#b30024':'inherit';?>"><?php echo count($canary); ?></div></div>
            <div class="dashboard-card"><h3>New files<?php echo $fullTreeOn ? ' (whole tree)' : ''; ?></h3><div class="number" style="color:<?php echo count($suspiciousNew)?'#b30024':'inherit';?>"><?php echo count($newFiles); ?></div></div>
            <div class="dashboard-card"><h3>Modified</h3><div class="number"><?php echo count($diff['modified']); ?></div></div>
            <div class="dashboard-card"><h3>Missing</h3><div class="number"><?php echo count($diff['missing']); ?></div></div>
        </div>

        <div class="content-card">
            <h2>Flagged files</h2>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Type</th><th>File</th><th>Detail</th></tr></thead>
                    <tbody>
                    <?php foreach ($canary as $f): ?>
                        <tr><td><span class="pill pill-danger">CANARY</span></td><td><?php echo e($f); ?></td>
                            <td>Executable/script file inside uploads — classic webshell sign.</td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($newFiles as $f): ?>
                        <?php $susp = fim_is_suspicious_ext($f, $fimCfg); ?>
                        <tr><td><span class="pill <?php echo $susp ? 'pill-danger' : 'pill-warning'; ?>"><?php echo $susp ? 'NEW · SUSPICIOUS' : 'NEW'; ?></span></td>
                            <td><?php echo e($f); ?></td>
                            <td><?php echo $susp
                                ? 'New script/markup file — possible SEO-spam doorway page or webshell.'
                                : 'Not present when the baseline was taken.'; ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($diff['modified'] as $f => $d): ?>
                        <tr><td><span class="pill pill-warning">MODIFIED</span></td><td><?php echo e($f); ?></td>
                            <td><?php echo e($d['from'] . ' → ' . $d['to']); ?> · changed <?php echo e($d['mtime']); ?></td></tr>
                    <?php endforeach; ?>
                    <?php foreach ($diff['missing'] as $f): ?>
                        <tr><td><span class="pill pill-neutral">MISSING</span></td><td><?php echo e($f); ?></td>
                            <td>Was in the baseline, now gone.</td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- Recent scan log -->
        <div class="content-card">
            <div class="page-title-row">
                <div><h2>Recent scan log</h2>
                    <p class="muted-text">Last <?php echo count($logTail); ?> lines from the cron monitor (<code><?php echo e(basename($fimCfg['log_file'])); ?></code>).</p>
                </div>
            </div>
            <?php if (empty($logTail)): ?>
                <p class="muted-text">No log yet. The cron scan writes here; or it hasn't run on this server.</p>
            <?php else: ?>
                <pre style="background:#1e1e1e;color:#e0e0e0;padding:16px;border-radius:8px;overflow:auto;
                            max-height:360px;font-size:12.5px;line-height:1.5;white-space:pre-wrap;"><?php
                    echo e(implode("\n", $logTail));
                ?></pre>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>How this works</h2>
            <ul class="muted-text" style="line-height:1.7;">
                <li>A cron job runs <code>security/fim-scan.php scan</code> on a schedule and emails an alert on any change.</li>
                <li>This page is a live view of the same check, plus the re-baseline button.</li>
                <li><strong>After every legitimate deploy, click “Re-baseline”</strong> (or run <code>fim-scan.php update</code>) — otherwise the next scan flags your own changes.</li>
            </ul>
        </div>

    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
