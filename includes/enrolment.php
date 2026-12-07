<?php
/**
 * Public enrolment — schema, vocabulary, payment details, uploads and emails.
 *
 * Everything the public enrolment flow needs that is not page markup lives
 * here, so modules/public/enroll.php and modules/public/enrol-payment.php stay
 * readable and can never disagree about what a valid value is.
 *
 * THE OPTION MAPS ARE THE POINT. enrolment_goal_options(), _gender_options()
 * and friends are used three times each: to render the <select>, to validate
 * the POST (anything not a key is rejected), and to label the stored value back
 * to a human. One source means a new gender option or referral channel cannot
 * be added to the form and then silently rejected by the handler.
 *
 * Nothing here requires a login. These functions run for anonymous visitors, so
 * every one of them treats its input as hostile.
 */

require_once __DIR__ . '/functions.php';

/* =========================================================================
   Schema
   ========================================================================= */

/**
 * Creates the enrolment tables if missing. Idempotent.
 * Mirrors database/migrations/2026-09-15_enrolment_submissions.sql — see that
 * file for why reference_code and access_token are separate, and why there are
 * no foreign keys.
 */
function ensure_enrolment_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS enrolment_submissions (
            id                    INT AUTO_INCREMENT PRIMARY KEY,
            reference_code        VARCHAR(20)  NULL,
            access_token          CHAR(64)     NOT NULL,
            status                ENUM('PENDING','PAID','AMEND','COMPLETED','REJECTED','CANCELLED')
                                  NOT NULL DEFAULT 'PENDING',
            branch_id             INT          NULL,
            class_session_id      INT          NULL,
            programme_id          INT          NULL,
            preferred_start       DATE         NULL,
            class_format          ENUM('PHYSICAL','ONLINE','EITHER') NOT NULL DEFAULT 'PHYSICAL',
            enrol_for             ENUM('SELF','CHILD') NOT NULL DEFAULT 'SELF',
            full_name             VARCHAR(100) NOT NULL,
            preferred_name        VARCHAR(60)  NULL,
            chinese_name          VARCHAR(60)  NULL,
            date_of_birth         DATE         NOT NULL,
            gender                ENUM('MALE','FEMALE','OTHER') NULL,
            id_number             VARCHAR(50)  NULL,
            nationality           VARCHAR(60)  NULL,
            school_name           VARCHAR(120) NULL,
            guardian_name         VARCHAR(100) NULL,
            guardian_relationship ENUM('MOTHER','FATHER','GRANDPARENT','GUARDIAN','OTHER') NULL,
            guardian_mobile       VARCHAR(30)  NULL,
            guardian_email        VARCHAR(100) NULL,
            mobile_number         VARCHAR(30)  NOT NULL,
            email                 VARCHAR(100) NOT NULL,
            address1              VARCHAR(255) NULL,
            address2              VARCHAR(255) NULL,
            postcode              VARCHAR(20)  NULL,
            city                  VARCHAR(100) NULL,
            state                 VARCHAR(100) NULL,
            experience            ENUM('NONE','BASIC','INTERMEDIATE','ADVANCED') NOT NULL,
            prior_study           VARCHAR(150) NULL,
            hsk_level             VARCHAR(10)  NULL,
            goals                 VARCHAR(255) NOT NULL DEFAULT '',
            referral_source       VARCHAR(20)  NULL,
            referral_name         VARCHAR(100) NULL,
            notes                 TEXT         NULL,
            consent_pdpa          TINYINT(1)   NOT NULL DEFAULT 0,
            consent_terms         TINYINT(1)   NOT NULL DEFAULT 0,
            consent_media         TINYINT(1)   NOT NULL DEFAULT 0,
            amount_due            DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            amount_paid           DECIMAL(10,2) NULL,
            paid_at               DATETIME     NULL,
            payer_note            VARCHAR(255) NULL,
            created_user_id       INT          NULL,
            created_student_id    INT          NULL,
            created_payment_id    INT          NULL,
            converted_at          DATETIME     NULL,
            admin_notes           TEXT         NULL,
            rejection_reason      VARCHAR(500) NULL,
            rejection_count       INT          NOT NULL DEFAULT 0,
            reviewed_by           INT          NULL,
            reviewed_at           DATETIME     NULL,
            submitted_ip          VARCHAR(45)  NOT NULL DEFAULT '',
            user_agent            VARCHAR(255) NOT NULL DEFAULT '',
            created_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_es_reference (reference_code),
            UNIQUE KEY uniq_es_token (access_token),
            INDEX idx_es_status (status),
            INDEX idx_es_email (email),
            INDEX idx_es_created (created_at),
            INDEX idx_es_status_created (status, created_at),
            INDEX idx_es_ip_created (submitted_ip, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS enrolment_payment_proofs (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            submission_id INT          NOT NULL,
            filename      VARCHAR(255) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            mime_type     VARCHAR(100) NOT NULL DEFAULT '',
            size_bytes    INT          NOT NULL DEFAULT 0,
            uploaded_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_epp_submission (submission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* =========================================================================
   Vocabulary — rendered, validated and labelled from these maps
   ========================================================================= */

function enrolment_goal_options(): array
{
    return [
        'SCHOOL'   => 'Support school work',
        'EXAM'     => 'Sit the HSK exam',
        'BUSINESS' => 'Work / business use',
        'TRAVEL'   => 'Travel & daily conversation',
        'HERITAGE' => 'Family / heritage language',
        'INTEREST' => 'Personal interest',
    ];
}

function enrolment_experience_options(): array
{
    return [
        'NONE'         => 'Complete beginner — no Mandarin at all',
        'BASIC'        => 'Knows some words and phrases',
        'INTERMEDIATE' => 'Can hold a simple conversation',
        'ADVANCED'     => 'Comfortable speaking, wants to improve reading/writing',
    ];
}

function enrolment_gender_options(): array
{
    return ['MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other'];
}

function enrolment_relationship_options(): array
{
    return [
        'MOTHER'      => 'Mother',
        'FATHER'      => 'Father',
        'GRANDPARENT' => 'Grandparent',
        'GUARDIAN'    => 'Legal guardian',
        'OTHER'       => 'Other',
    ];
}

function enrolment_class_format_options(): array
{
    return [
        'PHYSICAL' => 'In person at the centre',
        'ONLINE'   => 'Online',
        'EITHER'   => 'Either is fine',
    ];
}

function enrolment_referral_options(): array
{
    return [
        'GOOGLE'           => 'Google search',
        'FACEBOOK'         => 'Facebook',
        'INSTAGRAM'        => 'Instagram',
        'FRIEND'           => 'Friend or family',
        'EXISTING_STUDENT' => 'Already a student here',
        'WALK_IN'          => 'Walked past the centre',
        'OTHER'            => 'Other',
    ];
}

function enrolment_hsk_options(): array
{
    return ['HSK 1' => 'HSK 1', 'HSK 2' => 'HSK 2', 'HSK 3' => 'HSK 3',
            'HSK 4' => 'HSK 4', 'HSK 5' => 'HSK 5', 'HSK 6' => 'HSK 6'];
}

/**
 * Malaysian states. A free-text state field produces "KL", "K.L.", "Kuala
 * Lumpur" and "Wilayah Persekutuan" for the same place, which is painful to
 * clean up later.
 */
function enrolment_state_options(): array
{
    $states = [
        'Johor', 'Kedah', 'Kelantan', 'Melaka', 'Negeri Sembilan', 'Pahang',
        'Perak', 'Perlis', 'Pulau Pinang', 'Sabah', 'Sarawak', 'Selangor',
        'Terengganu', 'W.P. Kuala Lumpur', 'W.P. Labuan', 'W.P. Putrajaya',
        'Outside Malaysia',
    ];
    return array_combine($states, $states);
}

function enrolment_status_label(string $status): string
{
    $map = [
        'PENDING'   => 'Awaiting payment',
        'PAID'      => 'Awaiting review',
        'AMEND'     => 'New proof — awaiting review',
        'COMPLETED' => 'Completed',
        'REJECTED'  => 'More proof needed',
        'CANCELLED' => 'Cancelled',
    ];
    return $map[$status] ?? $status;
}

/** Status pill HTML, reusing the shared .pill classes. */
function enrolment_status_pill(string $status): string
{
    $map = [
        'PENDING'   => 'pill-warning',
        'PAID'      => 'pill-info',
        'AMEND'     => 'pill-info',
        'COMPLETED' => 'pill-success',
        'REJECTED'  => 'pill-danger',
        'CANCELLED' => 'pill-neutral',
    ];
    $cls = $map[$status] ?? 'pill-neutral';
    return '<span class="pill ' . $cls . '">' . e(enrolment_status_label($status)) . '</span>';
}

/** Labels a stored CSV of goal keys. Unknown keys are dropped, not echoed. */
function enrolment_goal_labels(?string $csv): array
{
    $opts = enrolment_goal_options();
    $out  = [];
    foreach (array_filter(array_map('trim', explode(',', (string)$csv))) as $key) {
        if (isset($opts[$key])) {
            $out[] = $opts[$key];
        }
    }
    return $out;
}

/* =========================================================================
   Money and payment details
   ========================================================================= */

/**
 * The registration fee quoted on the payment page, in RM.
 *
 * Set by the office on Settings → Online registration (app_settings key
 * enrolment_registration_fee). Until it is saved there — or if the settings
 * table can't be read — the config/app.php value is used, so a deploy changes
 * nothing until someone edits it.
 *
 * Every constant here is read through defined() so a deploy whose config/app.php
 * predates this feature degrades to a sane default instead of a fatal error —
 * config and code do not always land in the same push.
 */
function enrolment_registration_fee_default(): float
{
    return defined('ENROLMENT_REGISTRATION_FEE')
        ? (float)ENROLMENT_REGISTRATION_FEE
        : 100.00;
}

function enrolment_registration_fee(?PDO $pdo = null): float
{
    $default = enrolment_registration_fee_default();
    if ($pdo === null) {
        return $default;
    }
    try {
        $saved = get_app_setting($pdo, 'enrolment_registration_fee');
    } catch (Throwable $e) {
        error_log('enrolment_registration_fee: ' . $e->getMessage());
        return $default;
    }
    if ($saved === null || !is_numeric($saved) || (float)$saved < 0) {
        return $default;
    }
    return round((float)$saved, 2);
}

/** Bank/payee details shown beside (or instead of) the QR. */
function enrolment_payee_details(): array
{
    return [
        'name'    => defined('ENROLMENT_PAYEE_NAME') ? ENROLMENT_PAYEE_NAME : APP_NAME,
        'bank'    => defined('ENROLMENT_BANK_NAME') ? ENROLMENT_BANK_NAME : '',
        'account' => defined('ENROLMENT_BANK_ACCOUNT') ? ENROLMENT_BANK_ACCOUNT : '',
    ];
}

/**
 * Public URL of the DuitNow QR image, or null when no file has been supplied.
 *
 * The image is a static asset dropped in by an admin rather than an uploadable
 * setting: it changes roughly never, and an upload screen for it would be more
 * moving parts than the thing it manages. Any of the listed extensions works,
 * so whatever the bank app exported can be saved as-is. When it is missing the
 * payment page falls back to bank-transfer instructions — a QR-less page still
 * lets someone pay, a broken image icon does not.
 */
function enrolment_qr_image_url(): ?string
{
    $dir = dirname(__DIR__) . '/assets/images';
    foreach (['png', 'jpg', 'jpeg', 'webp'] as $ext) {
        if (is_file($dir . '/duitnow-qr.' . $ext)) {
            $v = @filemtime($dir . '/duitnow-qr.' . $ext) ?: 0;
            return rtrim(BASE_URL, '/') . '/assets/images/duitnow-qr.' . $ext . '?v=' . $v;
        }
    }
    return null;
}

/* =========================================================================
   Identity: reference code and access token
   ========================================================================= */

/**
 * A fresh, unguessable token for the status/payment URL.
 * 32 random bytes — this is the only thing standing between a URL and someone
 * else's IC number, so it is sized like a session id, not like a coupon code.
 */
function enrolment_new_access_token(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * Derives "ENR00042" from the row's own AUTO_INCREMENT id and stores it.
 *
 * Called immediately after the INSERT rather than before it. Computing MAX()+1
 * up front races: two visitors submitting in the same second both read the same
 * maximum and one insert dies on the unique index. The id the insert just
 * produced is already unique by construction, so deriving from it cannot clash.
 */
function enrolment_assign_reference_code(PDO $pdo, int $submissionId): string
{
    $code = 'ENR' . str_pad((string)$submissionId, 5, '0', STR_PAD_LEFT);
    $pdo->prepare("UPDATE enrolment_submissions SET reference_code = :c WHERE id = :id")
        ->execute(['c' => $code, 'id' => $submissionId]);
    return $code;
}

/** Absolute URL of the visitor's status/payment page. Contains the secret. */
function enrolment_status_url(string $accessToken): string
{
    return rtrim(BASE_URL, '/') . '/modules/public/enrol-payment.php?t=' . urlencode($accessToken);
}

/**
 * Looks up a submission by its access token, or null.
 *
 * The length check short-circuits before the query so a junk or truncated token
 * cannot be used to probe timing, and hash_equals-style constant-time matching
 * is unnecessary: the token is 64 hex chars of entropy, not a secret compared
 * against a known value.
 */
function enrolment_find_by_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT * FROM enrolment_submissions WHERE access_token = :t LIMIT 1");
    $stmt->execute(['t' => $token]);
    return $stmt->fetch() ?: null;
}

/**
 * How many submissions this IP has made in the last hour.
 *
 * The form sits on the open internet with no login, so it is a free INSERT
 * endpoint for anyone who finds it. This plus the honeypot field is the whole
 * defence — enough to stop casual scripted abuse without a CAPTCHA that would
 * cost real parents more than it costs a bot.
 */
function enrolment_recent_submission_count(PDO $pdo, string $ip): int
{
    if ($ip === '') {
        return 0;
    }
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM enrolment_submissions
        WHERE submitted_ip = :ip AND created_at >= (NOW() - INTERVAL 1 HOUR)
    ");
    $stmt->execute(['ip' => $ip]);
    return (int)$stmt->fetchColumn();
}

/** Submissions allowed from one IP per hour before the form stops accepting. */
function enrolment_submission_rate_limit(): int
{
    return 5;
}

/* =========================================================================
   Proof-of-payment uploads
   ========================================================================= */

function enrolment_proof_upload_dir(): string
{
    return dirname(__DIR__) . '/uploads/enrolment_proofs';
}

function enrolment_proof_url(string $filename): string
{
    return rtrim(BASE_URL, '/') . '/uploads/enrolment_proofs/' . rawurlencode($filename);
}

/**
 * Validates and stores one uploaded proof file for a submission.
 *
 * Shares save_validated_upload() and payment_proof_allowed_types() with the
 * logged-in student proof flow, so "what counts as an acceptable receipt" is
 * answered in exactly one place. Throws RuntimeException with a user-safe
 * message on rejection.
 */
function save_enrolment_proof_upload(array $file, int $submissionId): array
{
    return save_validated_upload(
        $file,
        enrolment_proof_upload_dir(),
        'enrol_' . $submissionId,
        payment_proof_allowed_types(),
        5 * 1024 * 1024 // 5 MB
    );
}

/** Every proof uploaded against a submission, newest first. */
function enrolment_proofs_for_submission(PDO $pdo, int $submissionId): array
{
    $stmt = $pdo->prepare("
        SELECT id, filename, original_name, mime_type, size_bytes, uploaded_at
        FROM enrolment_payment_proofs
        WHERE submission_id = :id
        ORDER BY uploaded_at DESC, id DESC
    ");
    $stmt->execute(['id' => $submissionId]);
    return $stmt->fetchAll();
}

/* =========================================================================
   Class lookups
   ========================================================================= */

/** The class a weekly session belongs to, with enough detail to show a human. */
function enrolment_class_for_session(PDO $pdo, int $classSessionId): ?array
{
    $stmt = $pdo->prepare("
        SELECT c.id AS class_id, c.class_name, c.class_code, c.is_online, c.branch_id,
               cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c  ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :id
        LIMIT 1
    ");
    $stmt->execute(['id' => $classSessionId]);
    return $stmt->fetch() ?: null;
}

/** "Thursday 8:30 pm–10:00 pm · Mandarin — Kajang" for a session row. */
function enrolment_session_label(array $row): string
{
    $label = ucfirst(strtolower((string)$row['day_of_week'])) . ' '
        . date('g:i a', strtotime((string)$row['start_time'])) . '–'
        . date('g:i a', strtotime((string)$row['end_time']))
        . ' · ' . $row['class_name'];
    if (!empty($row['is_online'])) {
        $label .= ' (Online)';
    }
    return $label;
}

/**
 * Every weekly session of one class — what a newly enrolled student actually
 * attends. student_classes links a student to a CLASS, and a class can run more
 * than one weekly session, so "which class and what time" is a list, not a line.
 */
function enrolment_sessions_for_class(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare("
        SELECT cs.id, cs.day_of_week, cs.start_time, cs.end_time, c.class_name, c.is_online,
               b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c  ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.class_id = :cid AND cs.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
                 cs.start_time
    ");
    $stmt->execute(['cid' => $classId]);
    return $stmt->fetchAll();
}

/* =========================================================================
   Emails
   ========================================================================= */

/**
 * Who to write to about a submission.
 *
 * The contact email is always included. A guardian email is added only when it
 * is a different address — for a child enrolment the parent typically fills the
 * form with their own address in both fields, and sending two identical copies
 * reads as a broken system.
 */
function enrolment_notify_addresses(array $sub): array
{
    $to = [];
    if (!empty($sub['email'])) {
        $to[strtolower(trim($sub['email']))] = trim($sub['email']);
    }
    if (!empty($sub['guardian_email'])) {
        $key = strtolower(trim($sub['guardian_email']));
        if (!isset($to[$key])) {
            $to[$key] = trim($sub['guardian_email']);
        }
    }
    return array_values($to);
}

/** Name to address the email to — the guardian when there is one. */
function enrolment_contact_name(array $sub): string
{
    if ($sub['enrol_for'] === 'CHILD' && !empty($sub['guardian_name'])) {
        return (string)$sub['guardian_name'];
    }
    return (string)$sub['full_name'];
}

/**
 * Sends one enrolment email to every contact on the submission.
 *
 * Per recipient rather than one multi-recipient message: the mailer handles a
 * single envelope recipient, and a per-address email_log row is exactly what
 * you want when a parent says "I never got it". Returns true if ANY copy was
 * accepted — one bouncing address must not report the whole notification as
 * failed.
 */
function enrolment_send_to_contacts(array $sub, string $subject, string $html, string $text): bool
{
    $ok   = false;
    $name = enrolment_contact_name($sub);
    foreach (enrolment_notify_addresses($sub) as $addr) {
        $sent = send_email($addr, $name, $subject, $html, [
            'text'         => $text,
            'related_type' => 'ENROLMENT',
            'related_id'   => (int)$sub['id'],
        ]);
        $ok = $ok || $sent;
    }
    return $ok;
}

/**
 * Step 2 of the flow: "we have your registration, here is how to pay".
 *
 * Best-effort by design. send_email() already swallows every failure and is a
 * no-op until the Email Notifications flag is on, so this returns false far
 * more often than it fails — which is exactly why enroll.php redirects the
 * visitor straight onto the payment page instead of telling them to check their
 * inbox. The email is a convenience copy of a link they already have.
 */
function send_enrolment_payment_email(array $sub): bool
{
    $url  = enrolment_status_url((string)$sub['access_token']);
    $ref  = e((string)$sub['reference_code']);
    $name = enrolment_contact_name($sub);
    $fee  = number_format((float)$sub['amount_due'], 2);

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Thank you for registering with ' . e(APP_NAME) . '. We have your details safely '
        . 'and your registration reference is <strong>' . $ref . '</strong>.</p>'
        . '<p><strong>Student:</strong> ' . e((string)$sub['full_name']) . '<br>'
        . '<strong>Status:</strong> Awaiting payment</p>'
        . '<p>To secure the place, please pay the registration fee of '
        . '<strong>RM ' . e($fee) . '</strong> and upload your payment receipt here:</p>'
        . '<p style="margin:22px 0;"><a href="' . e($url) . '" '
        . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
        . 'padding:13px 24px;border-radius:9px;display:inline-block;">Pay &amp; upload receipt</a></p>'
        . '<p style="font-size:13px;color:#6d584a;">That page shows a DuitNow QR you can scan, '
        . 'and lets you upload a screenshot or PDF of the transfer. '
        . '<strong>Keep this link</strong> — you can come back to it any time to check the status '
        . 'of your registration.</p>'
        . '<p style="font-size:13px;color:#6d584a;word-break:break-all;">'
        . 'If the button does not work, copy this address into your browser:<br>' . e($url) . '</p>'
        . '<p>See you in class!</p>';

    $text = "Hi {$name},\n\nThank you for registering with " . APP_NAME . ".\n"
        . "Your registration reference is {$sub['reference_code']}.\n"
        . "Student: {$sub['full_name']}\nStatus: Awaiting payment\n\n"
        . "Please pay the registration fee of RM {$fee} and upload your receipt here:\n{$url}\n\n"
        . "Keep this link — you can return to it any time to check your registration status.\n";

    return enrolment_send_to_contacts(
        $sub,
        'Complete your registration ' . $sub['reference_code'],
        email_layout('Registration received', $body),
        $text
    );
}

/**
 * Step 6 of the flow: "we have your payment, here is where to follow it".
 * Same best-effort contract as send_enrolment_payment_email().
 */
function send_enrolment_paid_email(array $sub): bool
{
    $url  = enrolment_status_url((string)$sub['access_token']);
    $ref  = e((string)$sub['reference_code']);
    $name = enrolment_contact_name($sub);
    $paid = number_format((float)($sub['amount_paid'] ?? $sub['amount_due']), 2);

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>We have received your payment receipt for registration <strong>' . $ref . '</strong>. '
        . 'Thank you!</p>'
        . '<p><strong>Student:</strong> ' . e((string)$sub['full_name']) . '<br>'
        . '<strong>Amount submitted:</strong> RM ' . e($paid) . '<br>'
        . '<strong>Status:</strong> Payment submitted — our team is verifying it</p>'
        . '<p>We will confirm your place and your class timing shortly. Nothing else is needed '
        . 'from you right now.</p>'
        . '<p style="margin:22px 0;"><a href="' . e($url) . '" '
        . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
        . 'padding:13px 24px;border-radius:9px;display:inline-block;">Check my registration status</a></p>'
        . '<p style="font-size:13px;color:#6d584a;word-break:break-all;">'
        . 'If the button does not work, copy this address into your browser:<br>' . e($url) . '</p>';

    $text = "Hi {$name},\n\nWe have received your payment receipt for registration "
        . "{$sub['reference_code']}. Thank you!\n\n"
        . "Student: {$sub['full_name']}\nAmount submitted: RM {$paid}\n"
        . "Status: Payment submitted — our team is verifying it\n\n"
        . "Check your registration status any time here:\n{$url}\n";

    return enrolment_send_to_contacts(
        $sub,
        'Payment received for ' . $sub['reference_code'],
        email_layout('Payment received', $body),
        $text
    );
}
