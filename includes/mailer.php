<?php
/**
 * Minimal, dependency-free SMTP mailer for transactional notifications.
 *
 * Built for Zoho SMTP (smtp.zoho.com) — no Composer / PHPMailer required. Bodies
 * are sent base64-encoded (sidesteps SMTP dot-stuffing and line-length limits).
 *
 * Credentials live in config/mail.php (gitignored). send_email() is best-effort:
 * it never throws, logs every attempt to `email_log`, and silently no-ops when
 * mail isn't configured — so a mail failure can never break a page/transaction.
 */

/** Loads config/mail.php once. Returns the config array, or null if absent. */
function mail_config(): ?array
{
    static $cfg = null;
    static $loaded = false;
    if ($loaded) {
        return $cfg;
    }
    $loaded = true;
    $path = __DIR__ . '/../config/mail.php';
    if (is_file($path)) {
        $c = require $path;
        if (is_array($c)) {
            $cfg = $c;
        }
    }
    return $cfg;
}

/** True when mail is configured and switched on. */
function mail_is_configured(): bool
{
    $c = mail_config();
    return $c && !empty($c['enabled']) && !empty($c['host'])
        && !empty($c['username']) && !empty($c['password']);
}

/**
 * True only when the "Email Notifications" feature flag is EXPLICITLY enabled.
 * Default OFF: a missing flag (not yet seeded) counts as off, so automated email
 * is opt-in. (Unlike is_feature_enabled(), which defaults missing flags to on.)
 */
function email_notifications_enabled(): bool
{
    if (!function_exists('get_feature_flags')) {
        return false;
    }
    $flags = get_feature_flags();
    return !empty($flags['feature_email_notifications']);
}

/** Wraps body content in a simple branded HTML shell. */
function email_layout(string $heading, string $bodyHtml): string
{
    $appName = defined('APP_NAME') ? APP_NAME : 'EDU Mandarin (KL)';
    return '<div style="background:#f4f1ec;padding:24px 0;font-family:Arial,Helvetica,sans-serif;">'
        . '<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e6e1d8;">'
        . '<div style="background:#8b451e;color:#fff;padding:18px 24px;font-size:18px;font-weight:bold;">' . htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') . '</div>'
        . '<div style="padding:24px;color:#2b2b2b;font-size:15px;line-height:1.6;">'
        . '<h2 style="margin:0 0 14px;font-size:20px;color:#8b451e;">' . htmlspecialchars($heading, ENT_QUOTES, 'UTF-8') . '</h2>'
        . $bodyHtml
        . '</div>'
        . '<div style="padding:14px 24px;background:#faf7f2;color:#8a8170;font-size:12px;border-top:1px solid #efeae0;">'
        . 'This is an automated message from ' . htmlspecialchars($appName, ENT_QUOTES, 'UTF-8') . '. Please do not reply.'
        . '</div></div></div>';
}

/** Creates the email_log table if missing. Idempotent. */
function ensure_email_log_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS email_log (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            to_email     VARCHAR(190) NOT NULL,
            subject      VARCHAR(255) NOT NULL DEFAULT '',
            status       ENUM('SENT','FAILED','SKIPPED') NOT NULL DEFAULT 'SENT',
            error        VARCHAR(500) NOT NULL DEFAULT '',
            related_type VARCHAR(40)  NULL,
            related_id   INT          NULL,
            created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email_log_created (created_at),
            INDEX idx_email_log_related (related_type, related_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Records one send attempt. Never throws (logging must not break sending). */
function email_log_record(string $to, string $subject, string $status, string $error = '', ?string $relType = null, ?int $relId = null): void
{
    try {
        require_once __DIR__ . '/../config/database.php';
        $pdo = (new Database())->connect();
        ensure_email_log_table($pdo);
        $pdo->prepare("
            INSERT INTO email_log (to_email, subject, status, error, related_type, related_id)
            VALUES (:t, :s, :st, :e, :rt, :ri)
        ")->execute([
            't'  => mb_substr($to, 0, 190),
            's'  => mb_substr($subject, 0, 255),
            'st' => in_array($status, ['SENT', 'FAILED', 'SKIPPED'], true) ? $status : 'FAILED',
            'e'  => mb_substr($error, 0, 500),
            'rt' => $relType,
            'ri' => $relId,
        ]);
    } catch (\Throwable $e) {
        // swallow — a logging failure must never affect the caller
    }
}

/**
 * Sends one transactional email. Returns true on success.
 * $opts: text (plain alternative), related_type, related_id (for the log).
 */
function send_email(string $toEmail, string $toName, string $subject, string $htmlBody, array $opts = []): bool
{
    $relType = $opts['related_type'] ?? null;
    $relId   = $opts['related_id'] ?? null;

    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        email_log_record($toEmail, $subject, 'FAILED', 'Invalid recipient email', $relType, $relId);
        return false;
    }
    // Staging holds a copy of real people's addresses: it never sends.
    // The email is still recorded, so testers can see it would have gone out.
    if (function_exists('app_is_staging') && app_is_staging()) {
        email_log_record($toEmail, $subject, 'SKIPPED', 'Staging site: emails are never sent from staging.', $relType, $relId);
        return false;
    }
    // Release control: automated email is OFF until a super admin enables the
    // "Email Notifications" flag (default off). The Email Test tool bypasses this
    // (it calls SmtpMailer directly).
    // 'force' => true is for mail to the team itself (e.g. portal feedback),
    // which should arrive even while user-facing notifications are off.
    if (empty($opts['force']) && !email_notifications_enabled()) {
        email_log_record($toEmail, $subject, 'SKIPPED', 'Email notifications are turned off (Feature Flags).', $relType, $relId);
        return false;
    }
    if (!mail_is_configured()) {
        email_log_record($toEmail, $subject, 'SKIPPED', 'Mail not configured (see config/mail.php)', $relType, $relId);
        return false;
    }

    $cfg    = mail_config();
    $mailer = new SmtpMailer($cfg);
    $ok = $mailer->send(
        $cfg['from_email'] ?? $cfg['username'],
        $cfg['from_name'] ?? '',
        $toEmail,
        $toName,
        $subject,
        $htmlBody,
        $opts['text'] ?? '',
        $opts['reply_to'] ?? ($cfg['reply_to'] ?? ''),
        $opts['attachments'] ?? []   // list of ['path' => file, 'name' => shown name, 'mime' => type]
    );

    email_log_record($toEmail, $subject, $ok ? 'SENT' : 'FAILED', $ok ? '' : $mailer->error, $relType, $relId);
    return $ok;
}

/**
 * Tiny SMTP client: SSL (465) or STARTTLS (587), AUTH LOGIN, one recipient,
 * multipart/alternative (text + HTML). Enough for transactional notifications.
 */
class SmtpMailer
{
    private string $host;
    private int $port;
    private string $secure;
    private string $user;
    private string $pass;
    private int $timeout;
    private bool $verifyPeer;
    private bool $allowSelfSigned;
    public string $error = '';

    public function __construct(array $cfg)
    {
        $this->host    = $cfg['host'];
        $this->port    = (int)($cfg['port'] ?? 465);
        $this->secure  = $cfg['secure'] ?? 'ssl';   // 'ssl' for 465, 'tls' for 587
        $this->user    = $cfg['username'];
        $this->pass    = $cfg['password'];
        $this->timeout = (int)($cfg['timeout'] ?? 20);
        // Relax cert checks for same-server relays (e.g. cPanel localhost / a mail
        // host whose TLS cert name doesn't match). Defaults stay strict.
        $this->verifyPeer      = (bool)($cfg['verify_peer'] ?? true);
        $this->allowSelfSigned = (bool)($cfg['allow_self_signed'] ?? !$this->verifyPeer);
    }

    public function send(string $fromEmail, string $fromName, string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody = '', string $replyTo = '', array $attachments = []): bool
    {
        $transport = ($this->secure === 'ssl') ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create(['ssl' => [
            'verify_peer'       => $this->verifyPeer,
            'verify_peer_name'  => $this->verifyPeer,
            'allow_self_signed' => $this->allowSelfSigned,
        ]]);
        $conn = @stream_socket_client(
            $transport . $this->host . ':' . $this->port,
            $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx
        );
        if (!$conn) {
            // errno 0 / empty errstr usually means a TLS handshake/cert failure —
            // surface the real OpenSSL message PHP raised as a warning.
            $last = error_get_last();
            $detail = ($errstr !== '' ? $errstr : ($last['message'] ?? 'unknown'));
            $this->error = "Connection failed: $detail ($errno)";
            return false;
        }
        stream_set_timeout($conn, $this->timeout);

        try {
            if (!$this->expect($conn, '220')) return false;

            $ehlo = $this->ehloHost();
            $this->put($conn, "EHLO $ehlo");
            if (!$this->expect($conn, '250')) return false;

            if ($this->secure === 'tls') {
                $this->put($conn, 'STARTTLS');
                if (!$this->expect($conn, '220')) return false;
                $crypto = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (!@stream_socket_enable_crypto($conn, true, $crypto)) {
                    $this->error = 'STARTTLS negotiation failed';
                    return false;
                }
                $this->put($conn, "EHLO $ehlo");
                if (!$this->expect($conn, '250')) return false;
            }

            $this->put($conn, 'AUTH LOGIN');
            if (!$this->expect($conn, '334')) return false;
            $this->put($conn, base64_encode($this->user));
            if (!$this->expect($conn, '334')) return false;
            $this->put($conn, base64_encode($this->pass));
            if (!$this->expect($conn, '235')) {
                $this->error = 'Authentication failed. ' . $this->error;
                return false;
            }

            $this->put($conn, 'MAIL FROM:<' . $fromEmail . '>');
            if (!$this->expect($conn, '250')) return false;
            $this->put($conn, 'RCPT TO:<' . $toEmail . '>');
            if (!$this->expect($conn, '25')) return false; // 250 or 251
            $this->put($conn, 'DATA');
            if (!$this->expect($conn, '354')) return false;

            $message = $this->buildMessage($fromEmail, $fromName, $toEmail, $toName, $subject, $htmlBody, $textBody, $replyTo, $ehlo, $attachments);
            fwrite($conn, $message . "\r\n.\r\n");
            if (!$this->expect($conn, '250')) return false;

            $this->put($conn, 'QUIT');
            fclose($conn);
            return true;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            @fclose($conn);
            return false;
        }
    }

    private function ehloHost(): string
    {
        $h = $_SERVER['SERVER_NAME'] ?? (gethostname() ?: 'localhost');
        return preg_replace('/[^A-Za-z0-9.\-]/', '', $h) ?: 'localhost';
    }

    private function put($conn, string $line): void
    {
        fwrite($conn, $line . "\r\n");
    }

    /** Reads a (possibly multiline) SMTP reply and checks its code prefix. */
    private function expect($conn, string $codePrefix): bool
    {
        $data = '';
        while (($line = fgets($conn, 515)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break; // last line of the reply
            }
        }
        if ($data === '') {
            $this->error = 'No SMTP response (timeout?)';
            return false;
        }
        if (strncmp($data, $codePrefix, strlen($codePrefix)) === 0) {
            return true;
        }
        $this->error = 'Unexpected SMTP reply: ' . trim($data);
        return false;
    }

    private function encodeHeader(string $text): string
    {
        if (preg_match('/[^\x20-\x7E]/', $text)) {
            return '=?UTF-8?B?' . base64_encode($text) . '?=';
        }
        return $text;
    }

    private function formatAddress(string $email, string $name): string
    {
        return $name === '' ? '<' . $email . '>' : $this->encodeHeader($name) . ' <' . $email . '>';
    }

    private function buildMessage(string $fromEmail, string $fromName, string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, string $replyTo, string $ehlo, array $attachments = []): string
    {
        if ($textBody === '') {
            $textBody = trim(preg_replace('/[ \t]+/', ' ',
                strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], "\n", $htmlBody))));
        }

        $boundary = 'b_' . bin2hex(random_bytes(12));

        $headers = [
            'Date: ' . date('r'),
            'From: ' . $this->formatAddress($fromEmail, $fromName),
            'To: ' . $this->formatAddress($toEmail, $toName),
        ];
        if ($replyTo !== '') {
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }
        $headers[] = 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $ehlo . '>';
        $headers[] = 'Subject: ' . $this->encodeHeader($subject);
        $headers[] = 'MIME-Version: 1.0';
        // Readable attachments only; a missing file is skipped, never fatal.
        $files = [];
        foreach ($attachments as $a) {
            if (!empty($a['path']) && is_file($a['path']) && is_readable($a['path'])) {
                $files[] = $a;
            }
        }
        $mixed = 'm_' . bin2hex(random_bytes(12));
        $headers[] = $files
            ? 'Content-Type: multipart/mixed; boundary="' . $mixed . '"'
            : 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';

        $body  = '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($textBody)) . "\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
        $body .= '--' . $boundary . "--\r\n";

        // With attachments: text+HTML become the first part of a multipart/mixed.
        if ($files) {
            $wrapped  = '--' . $mixed . "\r\n";
            $wrapped .= 'Content-Type: multipart/alternative; boundary="' . $boundary . '"' . "\r\n\r\n";
            $wrapped .= $body . "\r\n";
            foreach ($files as $a) {
                $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($a['name'] ?? basename($a['path'])));
                $mime = preg_match('#^[a-z]+/[a-z0-9.+-]+$#i', (string)($a['mime'] ?? '')) ? $a['mime'] : 'application/octet-stream';
                $wrapped .= '--' . $mixed . "\r\n";
                $wrapped .= 'Content-Type: ' . $mime . '; name="' . $name . '"' . "\r\n";
                $wrapped .= "Content-Transfer-Encoding: base64\r\n";
                $wrapped .= 'Content-Disposition: attachment; filename="' . $name . '"' . "\r\n\r\n";
                $wrapped .= chunk_split(base64_encode((string)file_get_contents($a['path']))) . "\r\n";
            }
            $wrapped .= '--' . $mixed . "--\r\n";
            $body = $wrapped;
        }

        $message = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        return preg_replace('/\r\n|\r|\n/', "\r\n", $message);
    }
}
