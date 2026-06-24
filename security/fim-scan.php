<?php
/**
 * File Integrity Monitor — runner (CLI, for cron).
 *
 * Usage:
 *   php security/fim-scan.php update   # (re)build the baseline — run once, and after every legit deploy
 *   php security/fim-scan.php scan     # compare against baseline; alert + log on changes  (default)
 *   php security/fim-scan.php status   # print baseline info, no scan
 *
 * Exit codes:  0 = clean   1 = changes/canary detected   2 = error/misconfig
 *
 * cPanel cron (every 15 min — note: use a slash-15 spec, written here as
 * an explicit list to keep this PHP comment valid):
 *   0,15,30,45 * * * *  php /home/USER/public_html/portal/security/fim-scan.php scan >/dev/null 2>&1
 *
 * Security alerts deliberately BYPASS the "Email Notifications" feature flag:
 * they go out whenever config/mail.php is configured, by calling SmtpMailer
 * directly (same approach as the admin Email Test tool).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('This tool runs from the command line / cron only.');
}

date_default_timezone_set('Asia/Kuala_Lumpur');

$cfg    = require __DIR__ . '/fim-config.php';
require __DIR__ . '/file_integrity.php';

// Optional bootstrap for app name + mailer (best-effort; FIM works without it).
@include_once dirname(__DIR__) . '/config/app.php';
@include_once dirname(__DIR__) . '/includes/mailer.php';

$command = $argv[1] ?? 'scan';

/* ----------------------------------------------------------------------- */

function fim_log(array $cfg, string $line): void
{
    $stamp = '[' . date('Y-m-d H:i:s') . '] ';
    @file_put_contents($cfg['log_file'], $stamp . $line . "\n", FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, $line . "\n");
}

/** Send the security alert directly via SMTP (bypasses the notifications flag). */
function fim_alert(array $cfg, string $subject, string $textReport): void
{
    $recipients = $cfg['alert_emails'] ?? [];
    if (!$recipients) {
        fim_log($cfg, 'No alert_emails configured — alert not emailed.');
        return;
    }

    // No mailer available / not configured → log only (cron output + fim.log).
    if (!function_exists('mail_config') || !function_exists('mail_is_configured') || !mail_is_configured()) {
        fim_log($cfg, 'Mail not configured — alert logged only (not emailed).');
        return;
    }

    $mailCfg = mail_config();
    $appName = defined('APP_NAME') ? APP_NAME : 'Portal';
    $htmlBody = function_exists('email_layout')
        ? email_layout('File Integrity Alert', '<pre style="white-space:pre-wrap;font-family:monospace;font-size:13px;color:#b00020;">'
            . htmlspecialchars($textReport, ENT_QUOTES, 'UTF-8') . '</pre>')
        : '<pre>' . htmlspecialchars($textReport, ENT_QUOTES, 'UTF-8') . '</pre>';

    foreach ($recipients as $to) {
        try {
            $mailer = new SmtpMailer($mailCfg);
            $ok = $mailer->send(
                $mailCfg['from_email'] ?? $mailCfg['username'],
                $mailCfg['from_name'] ?? $appName,
                $to, 'Security', $subject, $htmlBody, $textReport,
                $mailCfg['reply_to'] ?? ''
            );
            fim_log($cfg, ($ok ? 'Alert emailed to ' : 'Alert FAILED to ') . $to . ($ok ? '' : ' — ' . $mailer->error));
        } catch (\Throwable $e) {
            fim_log($cfg, 'Alert exception for ' . $to . ': ' . $e->getMessage());
        }
    }
}

/* --------------------------------- update -------------------------------- */
if ($command === 'update') {
    $snap = fim_snapshot($cfg);
    $inv  = !empty($cfg['fulltree']['enabled']) ? fim_full_inventory($cfg) : null;
    if (fim_save_baseline($cfg, $snap, $inv)) {
        fim_log($cfg, 'Baseline updated: ' . count($snap) . ' files hashed (' . ($cfg['algo'] ?? 'sha256') . ')'
            . ($inv !== null ? ', ' . count($inv) . ' files inventoried (full-tree).' : '.'));
        exit(0);
    }
    fim_log($cfg, 'ERROR: could not write baseline to ' . $cfg['baseline_file']);
    exit(2);
}

/* --------------------------------- status -------------------------------- */
if ($command === 'status') {
    $base = fim_load_baseline($cfg);
    if (!$base) {
        fim_log($cfg, 'No baseline yet. Run: php security/fim-scan.php update');
        exit(2);
    }
    fim_log($cfg, 'Baseline created ' . ($base['created_at'] ?? '?') . ' — ' . ($base['count'] ?? count($base['files'] ?? [])) . ' files.');
    exit(0);
}

/* ---------------------------------- scan --------------------------------- */
$base = fim_load_baseline($cfg);
if (!$base) {
    fim_log($cfg, 'No baseline found — cannot scan. Run: php security/fim-scan.php update');
    exit(2);
}

$baselineFiles = $base['files'] ?? [];
$current       = fim_snapshot($cfg);
$diff          = fim_diff($baselineFiles, $current);
$canary        = fim_scan_forbidden($cfg);

// Full-tree new-file detection (Slot Injection / SEO-spam doorway pages).
// When active it supersedes the hashed-watch "new" list (a subset of it).
$ftNew      = [];
$baseInv    = $base['inventory'] ?? null;
$fullTreeOn = !empty($cfg['fulltree']['enabled']) && $baseInv !== null;
if (!empty($cfg['fulltree']['enabled']) && $baseInv === null) {
    fim_log($cfg, 'NOTE: baseline predates full-tree detection — run "update" to enable new-file scanning.');
}
if ($fullTreeOn) {
    $ftNew = fim_inventory_new($baseInv, fim_full_inventory($cfg), $cfg);
}
$newFiles = $fullTreeOn ? $ftNew : $diff['new'];

$hasChanges = $diff['modified'] || $diff['missing'] || $canary || $newFiles;

if (!$hasChanges) {
    fim_log($cfg, 'OK — ' . count($current) . ' files match baseline. No forbidden or new files.');
    exit(0);
}

/* Build a human-readable report. */
$lines = [];
$lines[] = 'FILE INTEGRITY ALERT — ' . (defined('APP_NAME') ? APP_NAME : 'Portal');
$lines[] = 'Host: ' . (gethostname() ?: '?') . '   Time: ' . date('Y-m-d H:i:s T');
$lines[] = str_repeat('=', 60);

if ($canary) {
    $lines[] = '';
    $lines[] = '!!! CRITICAL — forbidden script files found (possible webshell):';
    foreach ($canary as $f) { $lines[] = '    [CANARY] ' . $f; }
}
if ($newFiles) {
    $lines[] = '';
    $lines[] = $fullTreeOn
        ? 'NEW files anywhere in the web root (possible SEO-spam / doorway pages):'
        : 'NEW files (not in baseline):';
    foreach ($newFiles as $f) {
        $tag = fim_is_suspicious_ext($f, $cfg) ? '[NEW *SUSPICIOUS*]' : '[NEW]';
        $lines[] = '    ' . $tag . ' ' . $f;
    }
}
if ($diff['modified']) {
    $lines[] = '';
    $lines[] = 'MODIFIED files:';
    foreach ($diff['modified'] as $f => $d) {
        $lines[] = '    [MOD] ' . $f . '  (' . $d['from'] . ' -> ' . $d['to'] . ', mtime ' . $d['mtime'] . ')';
    }
}
if ($diff['missing']) {
    $lines[] = '';
    $lines[] = 'MISSING files (in baseline, now gone):';
    foreach ($diff['missing'] as $f) { $lines[] = '    [DEL] ' . $f; }
}
$lines[] = '';
$lines[] = str_repeat('=', 60);
$lines[] = 'If this change was an intentional deploy, re-baseline with:';
$lines[] = '    php security/fim-scan.php update';
$lines[] = 'If NOT, treat the server as compromised: take it offline, inspect the';
$lines[] = 'flagged files, rotate DB + mail credentials, and restore from a clean backup.';

$report = implode("\n", $lines);

$suspiciousNew = array_filter($newFiles, fn($f) => fim_is_suspicious_ext($f, $cfg));
$counts = sprintf('canary=%d newfile=%d modified=%d missing=%d',
    count($canary), count($newFiles), count($diff['modified']), count($diff['missing']));
$severity = ($canary || $suspiciousNew) ? 'CRITICAL' : 'WARNING';

fim_log($cfg, $severity . ' — file integrity changes detected (' . $counts . ').');
foreach (explode("\n", $report) as $l) {
    @file_put_contents($cfg['log_file'], '    ' . $l . "\n", FILE_APPEND | LOCK_EX);
}

fim_alert($cfg, '[' . $severity . '] File integrity alert — ' . (defined('APP_NAME') ? APP_NAME : 'Portal') . ' (' . $counts . ')', $report);

exit(1);
