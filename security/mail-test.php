<?php
/**
 * SMTP diagnostic (CLI only).
 *
 * Loads config/mail.php for credentials, then tries every sensible host / port /
 * TLS / cert-verification combination and reports which one actually delivers.
 * Stops at the first success and prints the exact config block to use.
 *
 * Usage:
 *   php security/mail-test.php you@example.com
 *   (omit the address to send the probe to your own username)
 *
 * It never prints your password. Failed attempts send nothing; at most one real
 * email goes out (the first working combo).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    die('CLI only.');
}

@include_once dirname(__DIR__) . '/config/app.php';
require dirname(__DIR__) . '/includes/mailer.php';

$cfgPath = dirname(__DIR__) . '/config/mail.php';
if (!is_file($cfgPath)) {
    fwrite(STDERR, "config/mail.php not found. Copy config/mail.sample.php first.\n");
    exit(2);
}
$base = require $cfgPath;

if (empty($base['username']) || empty($base['password'])) {
    fwrite(STDERR, "config/mail.php is missing username/password.\n");
    exit(2);
}

$to = $argv[1] ?? $base['username'];
fwrite(STDOUT, "Probing SMTP delivery to: $to\n");
fwrite(STDOUT, str_repeat('-', 64) . "\n");

$configuredHost = $base['host'] ?? 'localhost';

// Candidate hosts: what's configured, plus same-server options.
$hosts = array_values(array_unique(array_filter([
    $configuredHost,
    'localhost',
    gethostname() ?: null,
])));

// Candidate transports.
$transports = [
    ['secure' => 'ssl', 'port' => 465],
    ['secure' => 'tls', 'port' => 587],
];

$success = null;

foreach ($hosts as $host) {
    foreach ($transports as $t) {
        // Try relaxed cert verification first (typical for same-server relay),
        // then strict — so we learn the most permissive working combo.
        foreach ([false, true] as $verify) {
            $cfg = array_merge($base, [
                'host'        => $host,
                'port'        => $t['port'],
                'secure'      => $t['secure'],
                'verify_peer' => $verify,
            ]);

            $label = sprintf('host=%-28s port=%-3d %s verify_peer=%s',
                $host, $t['port'], strtoupper($t['secure']), $verify ? 'true ' : 'false');

            $mailer = new SmtpMailer($cfg);
            $ok = $mailer->send(
                $cfg['from_email'] ?? $cfg['username'],
                $cfg['from_name'] ?? 'Mail Test',
                $to, 'Diagnostic',
                'SMTP diagnostic — ' . APP_NAME ?? 'portal',
                '<p>SMTP diagnostic test — this combination works.</p>',
                'SMTP diagnostic test — this combination works.',
                $cfg['reply_to'] ?? ''
            );

            if ($ok) {
                fwrite(STDOUT, "  [ OK ]   $label\n");
                $success = $cfg;
                break 3;
            }
            fwrite(STDOUT, "  [FAIL]   $label\n");
            fwrite(STDOUT, "           -> " . $mailer->error . "\n");
        }
    }
}

fwrite(STDOUT, str_repeat('-', 64) . "\n");

if (!$success) {
    fwrite(STDOUT, "No combination worked.\n");
    fwrite(STDOUT, "Next checks:\n");
    fwrite(STDOUT, "  - In cPanel > Email Accounts > Connect Devices, confirm the exact\n");
    fwrite(STDOUT, "    Outgoing (SMTP) hostname + port, and that SMTP is enabled.\n");
    fwrite(STDOUT, "  - 'Authentication Failed' => wrong mailbox password / not a real mailbox.\n");
    fwrite(STDOUT, "  - 'Connection refused/timeout' => host firewall blocks that port outbound.\n");
    exit(1);
}

fwrite(STDOUT, "SUCCESS — a test email was sent. Put this in config/mail.php:\n\n");
fwrite(STDOUT, "    'host'        => '" . $success['host'] . "',\n");
fwrite(STDOUT, "    'port'        => " . $success['port'] . ",\n");
fwrite(STDOUT, "    'secure'      => '" . $success['secure'] . "',\n");
fwrite(STDOUT, "    'verify_peer' => " . ($success['verify_peer'] ? 'true' : 'false') . ",\n");
fwrite(STDOUT, "\nLeave username/password/from_email/etc. as they are.\n");
exit(0);
