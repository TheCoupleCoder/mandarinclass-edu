<?php

function redirect(string $path): void
{
    header('Location: ' . BASE_URL . '/' . ltrim($path, '/'));
    exit;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

function dashboard_path_by_role(string $role): string
{
    switch ($role) {
        case ROLE_SUPER_ADMIN:
        case ROLE_ADMIN:
            return 'modules/admin/dashboard.php';

        case ROLE_TEACHER:
            return 'modules/teacher/dashboard.php';

        case ROLE_STUDENT:
            return 'modules/student/dashboard.php';

        default:
            return 'login.php';
    }
}

function audit_log($action, $module, $description = '')
{
    try {
        require_once __DIR__ . '/../config/database.php';

        $db = new Database();
        $pdo = $db->connect();

        $userId = $_SESSION['user_id'] ?? null;
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (
                user_id,
                action,
                module,
                description,
                ip_address,
                user_agent
            ) VALUES (
                :user_id,
                :action,
                :module,
                :description,
                :ip_address,
                :user_agent
            )
        ");

        $stmt->execute([
            'user_id' => $userId,
            'action' => $action,
            'module' => $module,
            'description' => $description,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent
        ]);
    } catch (Exception $e) {
        // Do not stop the system if audit log fails.
    }
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf_token(): bool
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return true;
    }

    $submittedToken = $_POST['csrf_token'] ?? '';

    if (empty($submittedToken)) {
        return false;
    }

    if (empty($_SESSION['csrf_token'])) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $submittedToken);
}

function enforce_csrf_protection(): void
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verify_csrf_token()) {
            http_response_code(403);
            die('Invalid security token. Please go back, refresh the page, and try again.');
        }
    }
}

function get_feature_flags(): array
{
    static $flags = null;

    if ($flags !== null) {
        return $flags;
    }

    try {
        $db = new Database();
        $pdo = $db->connect();
        $rows = $pdo->query("SELECT flag_key, is_enabled FROM feature_flags")->fetchAll();
        $flags = [];
        foreach ($rows as $row) {
            $flags[$row['flag_key']] = (bool)$row['is_enabled'];
        }
    } catch (Exception $e) {
        $flags = [];
    }

    return $flags;
}

function is_feature_enabled(string $key): bool
{
    $flags = get_feature_flags();
    return $flags[$key] ?? true;
}

function require_feature(string $key): void
{
    if (current_user_role() === ROLE_SUPER_ADMIN) {
        return;
    }

    if (!is_feature_enabled($key)) {
        redirect('index.php');
    }
}

/* =========================
   Tuition fee types
========================= */

/** Available class fee types as value => display label. */
function fee_type_options(): array
{
    return [
        'DAILY'    => 'Daily',
        'WEEKLY'   => 'Weekly',
        'MONTHLY'  => 'Monthly',
        'ONE_TIME' => 'One-time',
    ];
}

/** Human-friendly label for a stored fee_type value. */
function fee_type_label(?string $value): string
{
    return fee_type_options()[$value] ?? (string)$value;
}

/** True if the submitted fee type is one we accept. */
function is_valid_fee_type(?string $value): bool
{
    return $value !== null && array_key_exists($value, fee_type_options());
}

/**
 * Widens the fee_type ENUM on `classes` and `student_class_payments` to
 * include 'ONE_TIME' if it isn't there yet. Idempotent and portable.
 */
function ensure_fee_type_options(PDO $pdo): void
{
    $needsWiden = function (string $table) use ($pdo): bool {
        $type = $pdo->query("
            SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = 'fee_type'
        ")->fetchColumn();
        return $type !== false && stripos($type, "'ONE_TIME'") === false;
    };

    // Preserve each column's existing nullability/default.
    if ($needsWiden('classes')) {
        $pdo->exec("ALTER TABLE classes
            MODIFY fee_type ENUM('DAILY','WEEKLY','MONTHLY','ONE_TIME') NULL DEFAULT 'MONTHLY'");
    }
    if ($needsWiden('student_class_payments')) {
        $pdo->exec("ALTER TABLE student_class_payments
            MODIFY fee_type ENUM('DAILY','WEEKLY','MONTHLY','ONE_TIME') NOT NULL");
    }
}

/* =========================
   Profile picture (avatar) helpers
========================= */

function ensure_avatar_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_avatars (
            user_id    INT PRIMARY KEY,
            filename   VARCHAR(255) NOT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function get_user_avatar(PDO $pdo, int $userId): ?string
{
    try {
        $stmt = $pdo->prepare("SELECT filename FROM user_avatars WHERE user_id = :id LIMIT 1");
        $stmt->execute(['id' => $userId]);
        $filename = $stmt->fetchColumn();
        return $filename !== false ? $filename : null;
    } catch (Exception $e) {
        return null;
    }
}

function avatar_fs_dir(): string
{
    return dirname(__DIR__) . '/uploads/avatars';
}

function avatar_url(?string $filename): ?string
{
    if (empty($filename)) {
        return null;
    }
    return BASE_URL . '/uploads/avatars/' . rawurlencode($filename);
}

function user_initials(?string $fullName): string
{
    $name = trim((string)$fullName);
    if ($name === '') {
        return '?';
    }

    $parts = preg_split('/\s+/', $name);
    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';

    return mb_strtoupper($first . $last);
}

/**
 * Renders an avatar: the uploaded image, or an initials placeholder.
 * $extraClass e.g. 'avatar-lg'.
 */
function render_avatar(?string $filename, ?string $fullName, string $extraClass = ''): string
{
    $url = avatar_url($filename);
    $cls = trim('avatar ' . $extraClass);

    if ($url) {
        return '<img src="' . e($url) . '" alt="' . e($fullName) . '" class="' . e($cls) . '">';
    }

    return '<div class="' . e($cls) . ' avatar-placeholder">' . e(user_initials($fullName)) . '</div>';
}

/* =========================
   Student enrollment history
   Tracks every period a student is enrolled in a class so attendance
   stays accurate across leave / rejoin. end_date IS NULL = still enrolled.
   `student_classes` remains the "currently enrolled" roster.
========================= */

function ensure_enrollment_history_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_enrollment_history (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT  NOT NULL,
            class_id   INT  NOT NULL,
            start_date DATE NOT NULL,
            end_date   DATE NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_seh_student (student_id),
            INDEX idx_seh_class (class_id),
            INDEX idx_seh_open (student_id, class_id, end_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Backfill: open a period for any current enrollment missing an open history row.
    // Idempotent — re-running inserts nothing once history exists.
    $pdo->exec("
        INSERT INTO student_enrollment_history (student_id, class_id, start_date, end_date)
        SELECT sc.student_id, sc.class_id, COALESCE(s.enrollment_date, CURDATE()), NULL
        FROM student_classes sc
        INNER JOIN students s ON sc.student_id = s.id
        WHERE NOT EXISTS (
            SELECT 1 FROM student_enrollment_history h
            WHERE h.student_id = sc.student_id
              AND h.class_id   = sc.class_id
              AND h.end_date IS NULL
        )
    ");
}

/** Opens an enrollment period (if one isn't already open). */
function open_enrollment_period(PDO $pdo, int $studentId, int $classId, ?string $startDate = null): void
{
    $check = $pdo->prepare("
        SELECT id FROM student_enrollment_history
        WHERE student_id = :s AND class_id = :c AND end_date IS NULL
        LIMIT 1
    ");
    $check->execute(['s' => $studentId, 'c' => $classId]);

    if ($check->fetch()) {
        return; // already enrolled, leave the existing period untouched
    }

    $pdo->prepare("
        INSERT INTO student_enrollment_history (student_id, class_id, start_date, end_date)
        VALUES (:s, :c, :start, NULL)
    ")->execute([
        's'     => $studentId,
        'c'     => $classId,
        'start' => $startDate ?: date('Y-m-d'),
    ]);
}

/** Closes the open enrollment period (sets end_date) when a student leaves. */
function close_enrollment_period(PDO $pdo, int $studentId, int $classId, ?string $endDate = null): void
{
    $pdo->prepare("
        UPDATE student_enrollment_history
        SET end_date = :end
        WHERE student_id = :s AND class_id = :c AND end_date IS NULL
    ")->execute([
        'end' => $endDate ?: date('Y-m-d'),
        's'   => $studentId,
        'c'   => $classId,
    ]);
}

/** Full enrollment timeline for a student, newest period first. */
function get_enrollment_history(PDO $pdo, int $studentId): array
{
    try {
        $stmt = $pdo->prepare("
            SELECT h.start_date, h.end_date,
                   c.class_code, c.class_name, b.branch_name
            FROM student_enrollment_history h
            INNER JOIN classes  c ON h.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            WHERE h.student_id = :s
            ORDER BY h.start_date DESC, c.class_name ASC
        ");
        $stmt->execute(['s' => $studentId]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        return [];
    }
}

/* =========================
   Online Classes
   An online class is a normal `classes` row flagged is_online = 1, with a
   per-class seat `capacity` and (later) a Zoom meeting link. Its weekly
   sessions live in `class_sessions` and students self-enrol via
   `student_classes` — so attendance, enrollment history, and billing all
   reuse the in-person class pipeline. Seats used = COUNT(student_classes).
========================= */

/**
 * Adds the app-managed extra columns to `classes` if they don't exist yet:
 * the online-class fields (is_online, capacity, subject, meeting_*) and the
 * class run dates (start_date, optional end_date). Idempotent and portable
 * across MySQL/MariaDB (information_schema check rather than ADD COLUMN IF
 * NOT EXISTS, which MySQL 8 lacks).
 */
function ensure_online_class_columns(PDO $pdo): void
{
    $existing = $pdo->query("
        SELECT LOWER(COLUMN_NAME)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $wanted = [
        'is_online'        => "ADD COLUMN is_online TINYINT(1) NOT NULL DEFAULT 0",
        'capacity'         => "ADD COLUMN capacity INT UNSIGNED NULL",
        'subject'          => "ADD COLUMN subject VARCHAR(255) NULL",
        'meeting_provider' => "ADD COLUMN meeting_provider VARCHAR(20) NULL",
        'meeting_id'       => "ADD COLUMN meeting_id VARCHAR(255) NULL",
        'meeting_link'     => "ADD COLUMN meeting_link VARCHAR(500) NULL",
        'meeting_password' => "ADD COLUMN meeting_password VARCHAR(100) NULL",
        'start_date'       => "ADD COLUMN start_date DATE NULL",
        'end_date'         => "ADD COLUMN end_date DATE NULL",
    ];

    $clauses = [];
    foreach ($wanted as $col => $clause) {
        if (!in_array($col, $existing, true)) {
            $clauses[] = $clause;
        }
    }

    if (!empty($clauses)) {
        $pdo->exec("ALTER TABLE classes " . implode(', ', $clauses));
    }
}

/**
 * Renders a class run period for display. A missing end date means the class
 * is ongoing (open-ended) until the teacher sets one or closes the class.
 */
function class_period_label(?string $start, ?string $end): string
{
    $hasStart = !empty($start) && $start !== '0000-00-00';
    $hasEnd   = !empty($end)   && $end   !== '0000-00-00';

    if (!$hasStart && !$hasEnd) {
        return '—';
    }

    return ($hasStart ? $start : '—') . ' → ' . ($hasEnd ? $end : 'Ongoing');
}

/**
 * Validates the submitted class start/end dates. Start is required; end is
 * optional (blank = ongoing) but, when given, must not precede the start.
 * Returns an error message, or '' when valid.
 */
function class_dates_error(string $start, string $end): string
{
    if ($start === '') {
        return 'Please set a class start date.';
    }
    if ($end !== '' && $end < $start) {
        return 'Class end date cannot be before the start date.';
    }
    return '';
}

/* =========================
   Auto-generated member codes (e.g. S001, T001)
========================= */

/**
 * Returns the next sequential code such as S001 / T001. Finds the highest
 * existing numeric suffix for codes matching PREFIX + digits, increments it,
 * and double-checks the result is free before returning. $table, $column and
 * $prefix are caller-supplied literals (never user input).
 */
function generate_sequential_code(PDO $pdo, string $table, string $column, string $prefix, int $pad = 3): string
{
    $start = strlen($prefix) + 1;

    $maxStmt = $pdo->prepare("
        SELECT COALESCE(MAX(CAST(SUBSTRING($column, $start) AS UNSIGNED)), 0)
        FROM $table
        WHERE $column REGEXP :pattern
    ");
    $maxStmt->execute(['pattern' => '^' . $prefix . '[0-9]+$']);
    $next = (int)$maxStmt->fetchColumn() + 1;

    $checkStmt = $pdo->prepare("SELECT 1 FROM $table WHERE $column = :code LIMIT 1");
    do {
        $code = $prefix . str_pad((string)$next, $pad, '0', STR_PAD_LEFT);
        $checkStmt->execute(['code' => $code]);
        $taken = (bool)$checkStmt->fetchColumn();
        $next++;
    } while ($taken);

    return $code;
}

/**
 * Returns a clash description if enrolling the student into $classId would
 * overlap one of their other active class sessions (in-person OR online —
 * both live in class_sessions), else ''. Mirrors the admin enrollment check.
 */
function class_schedule_conflict(PDO $pdo, int $studentId, int $classId): string
{
    $targetStmt = $pdo->prepare("
        SELECT day_of_week, start_time, end_time
        FROM class_sessions
        WHERE class_id = :class_id AND status = 'ACTIVE'
    ");
    $targetStmt->execute(['class_id' => $classId]);
    $targetSessions = $targetStmt->fetchAll();

    if (empty($targetSessions)) {
        return '';
    }

    $otherStmt = $pdo->prepare("
        SELECT c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM student_classes sc
        INNER JOIN classes c         ON sc.class_id = c.id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE sc.student_id = :student_id
          AND sc.class_id  <> :class_id
          AND c.status  = 'ACTIVE'
          AND cs.status = 'ACTIVE'
    ");
    $otherStmt->execute(['student_id' => $studentId, 'class_id' => $classId]);
    $otherSessions = $otherStmt->fetchAll();

    foreach ($targetSessions as $t) {
        foreach ($otherSessions as $o) {
            if ($t['day_of_week'] === $o['day_of_week']
                && $t['start_time'] < $o['end_time']
                && $t['end_time']  > $o['start_time']) {
                return 'Clashes with ' . $o['class_name'] . ' on ' . ucfirst(strtolower($o['day_of_week'])) .
                       ' (' . substr($o['start_time'], 0, 5) . '-' . substr($o['end_time'], 0, 5) . ')';
            }
        }
    }

    return '';
}

/* =========================
   Payment Proofs
   Students upload bank receipts / transfer screenshots. Admin reviews and
   approves (which auto-records the transaction) or rejects with a reason.
========================= */

function ensure_payment_proofs_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payment_proofs (
            id                       INT AUTO_INCREMENT PRIMARY KEY,
            student_class_payment_id INT          NOT NULL,
            student_id               INT          NOT NULL,
            filename                 VARCHAR(255) NOT NULL,
            original_name            VARCHAR(255) NOT NULL,
            amount                   DECIMAL(10,2) NOT NULL,
            notes                    TEXT         NULL,
            status  ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
            admin_notes              TEXT         NULL,
            reviewed_by              INT          NULL,
            reviewed_at              DATETIME     NULL,
            uploaded_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pp_payment (student_class_payment_id),
            INDEX idx_pp_student (student_id),
            INDEX idx_pp_status  (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Absolute filesystem path to the payment proofs upload directory. */
function payment_proof_upload_dir(): string
{
    return dirname(__DIR__) . '/uploads/payment_proofs';
}

/** Public URL for a saved proof file. */
function payment_proof_url(string $filename): string
{
    return BASE_URL . '/uploads/payment_proofs/' . rawurlencode($filename);
}

/** Allowed MIME types and their canonical extensions. */
function payment_proof_allowed_types(): array
{
    return [
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png',
        'image/webp'      => 'webp',
        'application/pdf' => 'pdf',
    ];
}

/**
 * Validates and moves an uploaded proof file.
 * Returns ['filename' => string, 'original_name' => string] on success,
 * or throws RuntimeException on failure.
 */
function save_payment_proof_upload(array $file, int $studentId, int $paymentId): array
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $msgs = [
            UPLOAD_ERR_INI_SIZE  => 'File exceeds server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'File exceeds form size limit.',
            UPLOAD_ERR_NO_FILE   => 'No file was uploaded.',
            UPLOAD_ERR_PARTIAL   => 'File was only partially uploaded.',
        ];
        throw new RuntimeException($msgs[$file['error']] ?? 'Upload failed.');
    }

    $maxBytes = 5 * 1024 * 1024; // 5 MB
    if ($file['size'] > $maxBytes) {
        throw new RuntimeException('File is too large. Maximum size is 5 MB.');
    }

    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);
    $allowed  = payment_proof_allowed_types();

    if (!isset($allowed[$mimeType])) {
        throw new RuntimeException('Only JPG, PNG, WebP, and PDF files are accepted.');
    }

    $ext      = $allowed[$mimeType];
    $filename = 'proof_' . $studentId . '_' . $paymentId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destDir  = payment_proof_upload_dir();

    if (!is_dir($destDir) && !mkdir($destDir, 0755, true)) {
        throw new RuntimeException('Could not create upload directory.');
    }

    if (!move_uploaded_file($file['tmp_name'], $destDir . '/' . $filename)) {
        throw new RuntimeException('Could not save uploaded file.');
    }

    return [
        'filename'      => $filename,
        'original_name' => basename($file['name']),
    ];
}

/** Status pill HTML for a payment proof. */
function proof_status_pill(string $status): string
{
    $map = [
        'PENDING'  => ['pill-warning', 'Pending review'],
        'APPROVED' => ['pill-success', 'Approved'],
        'REJECTED' => ['pill-danger',  'Rejected'],
    ];
    [$cls, $label] = $map[$status] ?? ['pill-neutral', e($status)];
    return '<span class="pill ' . $cls . '">' . $label . '</span>';
}