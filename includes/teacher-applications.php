<?php
/**
 * Public teacher applications — schema, vocabulary, approve/reject and emails.
 *
 * Mirrors the public enrolment flow (includes/enrolment.php) on purpose: a
 * visitor fills in a form on the open internet, it lands in a holding table,
 * and NOTHING touches users / teachers until an admin approves it. A teacher
 * login can read student records and mark attendance, so an application must
 * never become an account on its own.
 *
 * THE REVIEW LOOP
 *   NEW  --admin approves-->  APPROVED  (users + teachers + teacher_branches created)
 *   NEW  --admin rejects-->   REJECTED  (optionally emailed; terminal)
 *
 * Only ADMIN and SUPER_ADMIN review — see teacher_application_can_review().
 * BRANCH_ADMIN is deliberately excluded: hiring sets pay (hourly_rate) and is a
 * head-office decision, not a branch one.
 *
 * The public page only calls the schema, vocabulary, rate-limit and
 * "received" email functions. Everything that writes to users/teachers is
 * guarded by the admin pages' role check.
 */

require_once __DIR__ . '/functions.php';

/* =========================================================================
   Release gate
   ========================================================================= */

/**
 * Same default-OFF rule as public_enrollment_enabled(): this guards an
 * unauthenticated INSERT endpoint, so a missing flag row must never read as
 * "on". A signed-in super admin always sees the page so it can be previewed.
 */
function teacher_applications_enabled(): bool
{
    if (function_exists('current_user_role') && current_user_role() === ROLE_SUPER_ADMIN) {
        return true;
    }

    $flags = get_feature_flags();
    return !empty($flags['feature_teacher_applications']);
}

/** ADMIN and SUPER_ADMIN only. BRANCH_ADMIN cannot see or action applications. */
function teacher_application_can_review(): bool
{
    return in_array(current_user_role(), [ROLE_SUPER_ADMIN, ROLE_ADMIN], true);
}

/* =========================================================================
   Schema
   ========================================================================= */

/**
 * Creates the applications table and seeds the release flag (OFF). Idempotent.
 * Mirrors database/migrations/2026-10-31_teacher_applications.sql.
 *
 * preferred_branch_ids is a CSV of branch ids rather than a link table: it is a
 * preference the visitor stated, read once by a human, and replaced by real
 * teacher_branches rows at approval. No foreign keys, matching
 * enrolment_submissions — a deleted branch must not break an old application.
 */
function ensure_teacher_applications_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS teacher_applications (
            id                   INT AUTO_INCREMENT PRIMARY KEY,
            reference_code       VARCHAR(20)  NULL,
            status               ENUM('NEW','APPROVED','REJECTED') NOT NULL DEFAULT 'NEW',
            full_name            VARCHAR(100) NOT NULL,
            chinese_name         VARCHAR(60)  NULL,
            email                VARCHAR(100) NOT NULL,
            mobile_number        VARCHAR(30)  NOT NULL,
            gender               ENUM('MALE','FEMALE','OTHER') NULL,
            city                 VARCHAR(100) NULL,
            state                VARCHAR(100) NULL,
            preferred_branch_ids VARCHAR(255) NOT NULL DEFAULT '',
            teaching_format      ENUM('PHYSICAL','ONLINE','EITHER') NOT NULL DEFAULT 'EITHER',
            employment_type      ENUM('PART_TIME','FULL_TIME','EITHER') NOT NULL DEFAULT 'EITHER',
            specialization       VARCHAR(150) NULL,
            years_of_experience  INT          NOT NULL DEFAULT 0,
            qualifications       TEXT         NULL,
            languages            VARCHAR(150) NULL,
            biography            TEXT         NULL,
            availability         VARCHAR(500) NULL,
            intro_video_url      VARCHAR(255) NULL,
            consent_pdpa         TINYINT(1)   NOT NULL DEFAULT 0,
            consent_public       TINYINT(1)   NOT NULL DEFAULT 0,
            created_user_id      INT          NULL,
            created_teacher_id   INT          NULL,
            admin_notes          TEXT         NULL,
            reviewed_by          INT          NULL,
            reviewed_at          DATETIME     NULL,
            submitted_ip         VARCHAR(45)  NOT NULL DEFAULT '',
            user_agent           VARCHAR(255) NOT NULL DEFAULT '',
            created_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_ta_reference (reference_code),
            INDEX idx_ta_status_created (status, created_at),
            INDEX idx_ta_email (email),
            INDEX idx_ta_ip_created (submitted_ip, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
        VALUES ('feature_teacher_applications', 'Public Teacher Applications',
                'Show the public \"Teach with us\" application form. Applications wait for an Admin to approve them before any teacher account is created.',
                'Public Site', 0)
    ");
}

/* =========================================================================
   Vocabulary — rendered, validated and labelled from these maps
   ========================================================================= */

function teacher_application_format_options(): array
{
    return [
        'PHYSICAL' => 'In person at a branch',
        'ONLINE'   => 'Online',
        'EITHER'   => 'Either is fine',
    ];
}

function teacher_application_employment_options(): array
{
    return [
        'PART_TIME' => 'Part-time',
        'FULL_TIME' => 'Full-time',
        'EITHER'    => 'Either',
    ];
}

function teacher_application_status_label(string $status): string
{
    return [
        'NEW'      => 'Awaiting review',
        'APPROVED' => 'Approved',
        'REJECTED' => 'Not taken forward',
    ][$status] ?? $status;
}

function teacher_application_status_pill(string $status): string
{
    $class = [
        'NEW'      => 'pill-warning',
        'APPROVED' => 'pill-success',
        'REJECTED' => 'pill-danger',
    ][$status] ?? 'pill-info';
    return '<span class="pill ' . $class . '">' . e(teacher_application_status_label($status)) . '</span>';
}

/** Branches a visitor may name as a preference: every active branch. */
function teacher_application_branch_options(PDO $pdo): array
{
    return $pdo->query("
        SELECT id, branch_name, city FROM branches
        WHERE status = 'ACTIVE' ORDER BY branch_name
    ")->fetchAll();
}

/** Branch names for a stored CSV of ids, in the order the branches table sorts them. */
function teacher_application_branch_names(PDO $pdo, string $csv): array
{
    $ids = teacher_application_branch_ids($csv);
    if (!$ids) {
        return [];
    }
    $in   = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT branch_name FROM branches WHERE id IN ($in) ORDER BY branch_name");
    $stmt->execute($ids);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/** "3,5" -> [3, 5]. Junk entries are dropped. */
function teacher_application_branch_ids(string $csv): array
{
    return array_values(array_filter(array_map('intval', explode(',', $csv)), fn($id) => $id > 0));
}

/* =========================================================================
   Public write path helpers
   ========================================================================= */

/** "TAP00042" from the row's own AUTO_INCREMENT id — see enrolment_assign_reference_code(). */
function teacher_application_assign_reference_code(PDO $pdo, int $applicationId): string
{
    $code = 'TAP' . str_pad((string)$applicationId, 5, '0', STR_PAD_LEFT);
    $pdo->prepare("UPDATE teacher_applications SET reference_code = :c WHERE id = :id")
        ->execute(['c' => $code, 'id' => $applicationId]);
    return $code;
}

/** Applications from this IP in the last hour — with the honeypot, the whole bot defence. */
function teacher_application_recent_count(PDO $pdo, string $ip): int
{
    if ($ip === '') {
        return 0;
    }
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM teacher_applications
        WHERE submitted_ip = :ip AND created_at >= (NOW() - INTERVAL 1 HOUR)
    ");
    $stmt->execute(['ip' => $ip]);
    return (int)$stmt->fetchColumn();
}

/** Applications allowed from one IP per hour. Lower than enrolment: nobody applies for five jobs an hour. */
function teacher_application_rate_limit(): int
{
    return 3;
}

/** How many applications are waiting for a decision (sidebar + Teachers page badge). */
function teacher_application_queue_count(PDO $pdo): int
{
    return (int)$pdo->query("SELECT COUNT(*) FROM teacher_applications WHERE status = 'NEW'")->fetchColumn();
}

/* =========================================================================
   Approve / reject — admin pages only
   ========================================================================= */

/** Suggested login username: the email's local part, cleaned. Admin can edit it. */
function teacher_application_suggest_username(string $email): string
{
    $local = strtolower((string)strstr($email, '@', true));
    return substr(preg_replace('/[^a-z0-9._]/', '', $local), 0, 50);
}

/**
 * APPROVE: create the teacher's user account, teacher record and branch links
 * in one transaction, and mark the application APPROVED.
 *
 * $opts comes from the review FORM, not the application — the admin sets pay,
 * branches and start date, and may correct the username or email:
 *   username, email, branch_ids[], hourly_rate, join_date, is_public,
 *   admin_notes, reviewed_by
 *
 * Returns the created account including the plaintext temporary password,
 * which exists only in this return value and the welcome email. Throws
 * RuntimeException with a message safe to show the admin.
 */
function teacher_application_approve(PDO $pdo, array $app, array $opts): array
{
    // Re-checked here, not only in the page: two admins in two tabs must not
    // create two accounts for the same applicant.
    if (($app['status'] ?? '') !== 'NEW') {
        throw new RuntimeException('This application has already been decided — it may have been actioned in another tab.');
    }

    $username = trim((string)($opts['username'] ?? ''));
    $email    = trim((string)($opts['email'] ?? '')) ?: trim((string)$app['email']);

    if ($username === '' || !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
        throw new RuntimeException('Username must be 3–50 characters: letters, numbers, dot, dash or underscore.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('That email address is not valid, and it is where the login details are sent.');
    }

    // Only real, active branches — the ids arrive from a POST.
    $validBranchIds = array_map('intval', array_column(teacher_application_branch_options($pdo), 'id'));
    $branchIds = array_values(array_intersect(
        array_unique(array_map('intval', (array)($opts['branch_ids'] ?? []))),
        $validBranchIds
    ));
    if (!$branchIds) {
        throw new RuntimeException('Please assign the teacher to at least one branch.');
    }

    $hourlyRate = trim((string)($opts['hourly_rate'] ?? ''));
    if ($hourlyRate !== '' && (!is_numeric($hourlyRate) || (float)$hourlyRate < 0)) {
        throw new RuntimeException('Hourly rate must be a number (or left blank).');
    }
    $hourlyRate = $hourlyRate === '' ? null : round((float)$hourlyRate, 2);

    $joinDate = trim((string)($opts['join_date'] ?? ''));
    $d = $joinDate !== '' ? DateTime::createFromFormat('Y-m-d', $joinDate) : null;
    if ($joinDate !== '' && (!$d || $d->format('Y-m-d') !== $joinDate)) {
        throw new RuntimeException('Join date is not a valid date.');
    }
    $joinDate = $joinDate === '' ? null : $joinDate;

    // Named, not caught as a duplicate-key error: the admin needs to know WHICH
    // one collided — a returning teacher reusing their email is a normal case.
    $dupe = $pdo->prepare("SELECT username, email, full_name FROM users WHERE username = :u OR email = :e LIMIT 1");
    $dupe->execute(['u' => $username, 'e' => $email]);
    if ($clash = $dupe->fetch()) {
        $which = strcasecmp((string)$clash['username'], $username) === 0
            ? 'username “' . $username . '”'
            : 'email “' . $email . '”';
        throw new RuntimeException(
            'An account using that ' . $which . ' already exists (' . $clash['full_name'] . '). '
            . 'Change it above, or update that existing account by hand instead.'
        );
    }

    // Same readable alphabet as student accounts — see enrolment_temp_password().
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $tempPassword = '';
    for ($i = 0; $i < 10; $i++) {
        $tempPassword .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }

    // DDL before the transaction: an ALTER inside it would implicitly commit.
    ensure_teacher_video_columns($pdo);
    ensure_user_address_columns($pdo);

    $videoUrl = trim((string)($app['intro_video_url'] ?? ''));
    $videoUrl = ($videoUrl !== '' && teacher_video_url_is_valid($videoUrl)) ? $videoUrl : null;

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO users (
                username, email, password_hash, full_name, " . (users_role_column_exists($pdo) ? "role, " : "") . "status,
                gender, mobile_number, city, state, country
            ) VALUES (
                :username, :email, :password_hash, :full_name, " . (users_role_column_exists($pdo) ? "'TEACHER', " : "") . "'ACTIVE',
                :gender, :mobile_number, :city, :state, 'Malaysia'
            )
        ")->execute([
            'username'      => $username,
            'email'         => $email,
            'password_hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
            'full_name'     => $app['full_name'],
            'gender'        => $app['gender'] ?: null,
            'mobile_number' => $app['mobile_number'] ?: null,
            'city'          => $app['city'] ?: null,
            'state'         => $app['state'] ?: null,
        ]);
        $userId = (int)$pdo->lastInsertId();
        access_set_home_role($pdo, $userId, ROLE_TEACHER);

        $employeeCode = generate_sequential_code($pdo, 'teachers', 'employee_code', 'T');
        $pdo->prepare("
            INSERT INTO teachers
                (user_id, employee_code, biography, qualifications, years_of_experience, specialization,
                 hourly_rate, join_date, status, is_public, intro_video_url)
            VALUES
                (:user_id, :employee_code, :biography, :qualifications, :years, :specialization,
                 :hourly_rate, :join_date, 'ACTIVE', :is_public, :video)
        ")->execute([
            'user_id'        => $userId,
            'employee_code'  => $employeeCode,
            'biography'      => $app['biography'] ?: null,
            'qualifications' => $app['qualifications'] ?: null,
            'years'          => (int)$app['years_of_experience'],
            'specialization' => $app['specialization'] ?: null,
            'hourly_rate'    => $hourlyRate,
            'join_date'      => $joinDate,
            // Public listing needs BOTH the applicant's consent and the admin's
            // say-so; the page only offers the box when consent was given.
            'is_public'      => (!empty($opts['is_public']) && !empty($app['consent_public'])) ? 1 : 0,
            'video'          => $videoUrl,
        ]);
        $teacherId = (int)$pdo->lastInsertId();

        $tb = $pdo->prepare("INSERT INTO teacher_branches (teacher_id, branch_id) VALUES (:t, :b)");
        foreach ($branchIds as $bid) {
            $tb->execute(['t' => $teacherId, 'b' => $bid]);
        }

        $pdo->prepare("
            UPDATE teacher_applications
            SET status = 'APPROVED', created_user_id = :uid, created_teacher_id = :tid,
                reviewed_by = :by, reviewed_at = NOW(), admin_notes = :notes
            WHERE id = :id AND status = 'NEW'
        ")->execute([
            'uid'   => $userId,
            'tid'   => $teacherId,
            'by'    => $opts['reviewed_by'] ?? null,
            'notes' => trim((string)($opts['admin_notes'] ?? '')) ?: null,
            'id'    => (int)$app['id'],
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Teacher application approval failed for ' . $app['reference_code'] . ': ' . $e->getMessage());
        throw new RuntimeException(
            'Could not create the teacher account — nothing was saved, so it is safe to try again. '
            . 'If it keeps failing, check whether that username or email is already in use.'
        );
    }

    return [
        'user_id'       => $userId,
        'teacher_id'    => $teacherId,
        'employee_code' => $employeeCode,
        'username'      => $username,
        'email'         => $email,
        'temp_password' => $tempPassword,
    ];
}

/** REJECT: terminal. The note is internal; the optional email is a fixed, polite message. */
function teacher_application_reject(PDO $pdo, array $app, array $opts = []): void
{
    if (($app['status'] ?? '') !== 'NEW') {
        throw new RuntimeException('This application has already been decided — it may have been actioned in another tab.');
    }

    $pdo->prepare("
        UPDATE teacher_applications
        SET status = 'REJECTED', admin_notes = :notes, reviewed_by = :by, reviewed_at = NOW()
        WHERE id = :id AND status = 'NEW'
    ")->execute([
        'notes' => trim((string)($opts['admin_notes'] ?? '')) ?: null,
        'by'    => $opts['reviewed_by'] ?? null,
        'id'    => (int)$app['id'],
    ]);
}

/* =========================================================================
   Emails — best-effort; send_email() is a no-op until notifications are on
   ========================================================================= */

function send_teacher_application_received_email(array $app): bool
{
    $name = (string)$app['full_name'];
    $ref  = (string)$app['reference_code'];

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Thank you for applying to teach with ' . e(APP_NAME) . '. We have received your application '
        . 'and your reference is <strong>' . e($ref) . '</strong>.</p>'
        . '<p>Our team reviews every application personally. If your experience is a good fit for an '
        . 'opening, we will contact you by email or phone to arrange a chat.</p>'
        . '<p>Thank you for your interest!</p>';

    $text = "Hi {$name},\n\nThank you for applying to teach with " . APP_NAME . ".\n"
        . "Your application reference is {$ref}.\n\n"
        . "Our team reviews every application personally and will contact you if there is a good fit.\n";

    return send_email((string)$app['email'], $name, 'Application received ' . $ref,
        email_layout('Application received', $body), [
            'text'         => $text,
            'related_type' => 'TEACHER_APPLICATION',
            'related_id'   => (int)$app['id'],
        ]);
}

/**
 * Welcome email with the login and temporary password. Same deliberate
 * trade-off as send_enrolment_approved_email(): there is no set-password-link
 * flow yet, so the password travels by email and the teacher is asked to
 * change it on first login.
 */
function send_teacher_application_approved_email(array $app, array $account): bool
{
    $name  = (string)$app['full_name'];
    $login = rtrim(BASE_URL, '/') . '/login.php';

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Welcome to ' . e(APP_NAME) . '! Your application <strong>' . e((string)$app['reference_code'])
        . '</strong> has been approved and your teacher portal account is ready.</p>'
        . '<table cellpadding="6" style="border-collapse:collapse;margin:0 0 16px;font-size:15px;">'
        . '<tr><td style="color:#6d584a;">Username</td><td><strong>' . e((string)$account['username']) . '</strong></td></tr>'
        . '<tr><td style="color:#6d584a;">Temporary password</td><td><strong>' . e((string)$account['temp_password']) . '</strong></td></tr>'
        . '<tr><td style="color:#6d584a;">Employee code</td><td>' . e((string)$account['employee_code']) . '</td></tr>'
        . '</table>'
        . '<p style="margin:22px 0;"><a href="' . e($login) . '" '
        . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
        . 'padding:13px 24px;border-radius:9px;display:inline-block;">Log in to the teacher portal</a></p>'
        . '<p style="font-size:13px;color:#6d584a;"><strong>Please change the password</strong> after your first login '
        . '(My Profile → Change password).</p>'
        . '<p>We look forward to working with you!</p>';

    $text = "Hi {$name},\n\nWelcome to " . APP_NAME . "! Your application {$app['reference_code']} has been approved.\n\n"
        . "Teacher portal login\n"
        . "  Username: {$account['username']}\n"
        . "  Temporary password: {$account['temp_password']}\n"
        . "  Employee code: {$account['employee_code']}\n\n"
        . "Log in at: {$login}\nPlease change the password after your first login.\n";

    return send_email((string)$account['email'], $name, 'Welcome to ' . APP_NAME . ' — your teacher account',
        email_layout('Your teacher account is ready', $body), [
            'text'         => $text,
            'related_type' => 'TEACHER_APPLICATION',
            'related_id'   => (int)$app['id'],
        ]);
}

function send_teacher_application_rejected_email(array $app): bool
{
    $name = (string)$app['full_name'];

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Thank you for applying to teach with ' . e(APP_NAME) . ' (reference <strong>'
        . e((string)$app['reference_code']) . '</strong>) and for the time you put into your application.</p>'
        . '<p>After careful consideration, we are not able to take your application forward at this time. '
        . 'We will keep your details on file and may contact you if a suitable opening comes up.</p>'
        . '<p>We wish you all the best.</p>';

    $text = "Hi {$name},\n\nThank you for applying to teach with " . APP_NAME . " (reference {$app['reference_code']}).\n\n"
        . "After careful consideration, we are not able to take your application forward at this time. "
        . "We will keep your details on file and may contact you if a suitable opening comes up.\n";

    return send_email((string)$app['email'], $name, 'Your application ' . $app['reference_code'],
        email_layout('Thank you for applying', $body), [
            'text'         => $text,
            'related_type' => 'TEACHER_APPLICATION',
            'related_id'   => (int)$app['id'],
        ]);
}
