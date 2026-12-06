<?php
/**
 * Portal feedback — staff (teachers and admins) tell the team what's hard,
 * what to improve and what's broken, from the Feedback item in the menu.
 *
 * Every submission is saved to `portal_feedback` first, so nothing is lost if
 * mail is down; then it is emailed to FEEDBACK_EMAIL. The email is sent even
 * while the "Email Notifications" flag is off (it goes to the team, never to
 * students or parents), but still needs config/mail.php to be set up.
 */

require_once __DIR__ . '/mailer.php';

if (!defined('FEEDBACK_EMAIL')) {
    define('FEEDBACK_EMAIL', 'henryying6001@gmail.com');
}

/** Creates the portal_feedback table if missing. Idempotent. */
function ensure_feedback_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS portal_feedback (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            user_id       INT          NOT NULL,
            role          VARCHAR(20)  NOT NULL DEFAULT '',
            full_name     VARCHAR(100) NOT NULL DEFAULT '',
            email         VARCHAR(100) NOT NULL DEFAULT '',
            page_area     VARCHAR(40)  NOT NULL DEFAULT '',
            problem       TEXT         NULL,
            improvement   TEXT         NULL,
            bug           TEXT         NULL,
            screenshots   TEXT         NULL,
            user_agent    VARCHAR(255) NOT NULL DEFAULT '',
            email_status  ENUM('SENT','FAILED','SKIPPED') NOT NULL DEFAULT 'SKIPPED',
            created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pf_user_created (user_id, created_at),
            INDEX idx_pf_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    // Installs from before screenshots were added.
    $has = $pdo->query("SHOW COLUMNS FROM portal_feedback LIKE 'screenshots'")->fetch();
    if (!$has) {
        $pdo->exec("ALTER TABLE portal_feedback ADD COLUMN screenshots TEXT NULL AFTER bug");
    }
}

/* =========================================================================
   Screenshots — up to FEEDBACK_MAX_SHOTS images, stored in uploads/feedback/
   (denied to the web by its .htaccess) and opened only through
   modules/account/feedback-file.php by the sender or an admin.
   ========================================================================= */

const FEEDBACK_MAX_SHOTS = 3;
const FEEDBACK_MAX_SHOT_BYTES = 5 * 1024 * 1024;

function feedback_upload_dir(): string
{
    return __DIR__ . '/../uploads/feedback';
}

/** Allowed image types: detected MIME => file extension. */
function feedback_shot_types(): array
{
    return ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
}

/**
 * Validates and stores the uploaded screenshots from $_FILES[$field].
 * Returns ['files' => [stored names], 'error' => ''] — on any error nothing is kept.
 */
function feedback_store_screenshots(string $field = 'screenshots'): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f || !is_array($f['name'] ?? null)) {
        return ['files' => [], 'error' => ''];
    }
    $picked = [];
    foreach ($f['name'] as $i => $name) {
        $err = (int)($f['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            return ['files' => [], 'error' => 'One of the screenshots is too big. Each can be up to 5 MB.'];
        }
        if ($err !== UPLOAD_ERR_OK) {
            return ['files' => [], 'error' => 'A screenshot didn’t upload properly. Please try again.'];
        }
        $picked[] = ['tmp' => (string)$f['tmp_name'][$i], 'size' => (int)$f['size'][$i]];
    }
    if (count($picked) > FEEDBACK_MAX_SHOTS) {
        return ['files' => [], 'error' => 'You can attach up to ' . FEEDBACK_MAX_SHOTS . ' screenshots.'];
    }

    $types = feedback_shot_types();
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    foreach ($picked as $k => $p) {
        if ($p['size'] <= 0 || $p['size'] > FEEDBACK_MAX_SHOT_BYTES) {
            return ['files' => [], 'error' => 'One of the screenshots is too big. Each can be up to 5 MB.'];
        }
        $mime = (string)$finfo->file($p['tmp']);
        if (!isset($types[$mime]) || @getimagesize($p['tmp']) === false) {
            return ['files' => [], 'error' => 'Screenshots must be pictures (JPG, PNG, WEBP or GIF).'];
        }
        $picked[$k]['ext'] = $types[$mime];
    }

    $dir = feedback_upload_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $stored = [];
    foreach ($picked as $p) {
        $name = 'fb_' . date('Ymd', app_now()) . '_' . bin2hex(random_bytes(10)) . '.' . $p['ext'];
        if (!is_uploaded_file($p['tmp']) || !move_uploaded_file($p['tmp'], $dir . '/' . $name)) {
            foreach ($stored as $s) {
                @unlink($dir . '/' . $s);
            }
            return ['files' => [], 'error' => 'We couldn’t save your screenshot. Please try again.'];
        }
        $stored[] = $name;
    }
    return ['files' => $stored, 'error' => ''];
}

/** Stored screenshot names for a feedback row (safe names only). */
function feedback_screenshot_list(?string $json): array
{
    $list = json_decode((string)$json, true);
    if (!is_array($list)) {
        return [];
    }
    return array_values(array_filter($list, static fn($n) => is_string($n) && preg_match('/^fb_\d{8}_[a-f0-9]{20}\.(jpg|png|webp|gif)$/', $n)));
}

/** Where in the portal the feedback is about. Key => label. */
function feedback_area_options(): array
{
    return [
        ''           => 'Not sure / general',
        'LOGIN'      => 'Signing in or password',
        'DASHBOARD'  => 'Dashboard',
        'CHECKIN'    => 'Check in / check out (location)',
        'ATTENDANCE' => 'Taking attendance',
        'CLASSES'    => 'My classes / online classes',
        'HOURS'      => 'My hours',
        'STUDENTS'   => 'Students',
        'PROFILE'    => 'My profile',
        'OTHER'      => 'Something else',
    ];
}

/** How many feedback messages this user sent in the last hour (spam guard). */
function feedback_recent_count(PDO $pdo, int $userId): int
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM portal_feedback WHERE user_id = :u AND created_at >= (NOW() - INTERVAL 1 HOUR)");
    $q->execute(['u' => $userId]);
    return (int)$q->fetchColumn();
}

/** Emails one saved feedback row to the team. Returns SENT / FAILED / SKIPPED. */
function send_feedback_email(array $fb): string
{
    $areas = feedback_area_options();
    $area  = $areas[$fb['page_area']] ?? $fb['page_area'];
    $who   = trim($fb['full_name']) !== '' ? $fb['full_name'] : 'A user';
    $kinds = [];
    if (trim((string)$fb['bug']) !== '') {
        $kinds[] = 'Bug';
    }
    if (trim((string)$fb['problem']) !== '') {
        $kinds[] = 'Problem';
    }
    if (trim((string)$fb['improvement']) !== '') {
        $kinds[] = 'Improvement';
    }
    $subject = 'Portal feedback #' . $fb['id'] . ' (' . implode(', ', $kinds) . ') from ' . $who;

    $esc   = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $block = static function (string $title, ?string $text) use ($esc): string {
        $text = trim((string)$text);
        if ($text === '') {
            return '';
        }
        return '<h3 style="margin:18px 0 6px;font-size:16px;color:#8b451e;">' . $esc($title) . '</h3>'
            . '<div style="background:#faf7f2;border:1px solid #efeae0;border-radius:8px;padding:10px 12px;white-space:pre-wrap;">' . $esc($text) . '</div>';
    };

    $body = '<table style="border-collapse:collapse;font-size:14px;">'
        . '<tr><td style="padding:2px 12px 2px 0;color:#8a8170;">From</td><td><b>' . $esc($who) . '</b> (' . $esc(role_label((string)$fb['role'])) . ')</td></tr>'
        . '<tr><td style="padding:2px 12px 2px 0;color:#8a8170;">Email</td><td>' . $esc($fb['email'] ?: '—') . '</td></tr>'
        . '<tr><td style="padding:2px 12px 2px 0;color:#8a8170;">About</td><td>' . $esc($area) . '</td></tr>'
        . '<tr><td style="padding:2px 12px 2px 0;color:#8a8170;">Sent</td><td>' . $esc(date('j M Y, g:i A', app_now())) . '</td></tr>'
        . '<tr><td style="padding:2px 12px 2px 0;color:#8a8170;">Device</td><td style="font-size:12px;">' . $esc($fb['user_agent'] ?: '—') . '</td></tr>'
        . '</table>'
        . $block('🐞 Bug: what went wrong', $fb['bug'])
        . $block('Problem they are facing', $fb['problem'])
        . $block('What we should improve', $fb['improvement']);

    $shots = feedback_screenshot_list($fb['screenshots'] ?? null);
    $attachments = [];
    $mimes = array_flip(feedback_shot_types());
    foreach ($shots as $n => $file) {
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $attachments[] = ['path' => feedback_upload_dir() . '/' . $file, 'name' => 'feedback-' . $fb['id'] . '-screenshot-' . ($n + 1) . '.' . $ext, 'mime' => $mimes[$ext] ?? 'image/jpeg'];
    }
    if ($shots) {
        $body .= '<p style="margin:18px 0 0;">📎 ' . count($shots) . ' screenshot' . (count($shots) > 1 ? 's' : '') . ' attached.</p>';
    }

    $text = "From: {$who} ({$fb['role']}), {$fb['email']}\nAbout: {$area}\n\n"
        . (trim((string)$fb['bug']) !== '' ? "BUG:\n{$fb['bug']}\n\n" : '')
        . (trim((string)$fb['problem']) !== '' ? "PROBLEM:\n{$fb['problem']}\n\n" : '')
        . (trim((string)$fb['improvement']) !== '' ? "IMPROVE:\n{$fb['improvement']}\n" : '');

    if (!mail_is_configured()) {
        send_email(FEEDBACK_EMAIL, 'Portal team', $subject, '', ['related_type' => 'feedback', 'related_id' => (int)$fb['id'], 'force' => true]);
        return 'SKIPPED';
    }
    $ok = send_email(FEEDBACK_EMAIL, 'Portal team', $subject, email_layout('New portal feedback', $body), [
        'text'         => $text,
        'related_type' => 'feedback',
        'related_id'   => (int)$fb['id'],
        'force'        => true,
        'attachments'  => $attachments,
        'reply_to'     => filter_var($fb['email'], FILTER_VALIDATE_EMAIL) ? $fb['email'] : '',
    ]);
    return $ok ? 'SENT' : 'FAILED';
}
