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
        
        // DISABLE THIS FOR NOW, audit_log eats up db space
        // $stmt->execute([
        //     'user_id' => $userId,
        //     'action' => $action,
        //     'module' => $module,
        //     'description' => $description,
        //     'ip_address' => $ipAddress,
        //     'user_agent' => $userAgent
        // ]);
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
   Role-based permissions (per module × per role × CRUD)
   Layered on top of feature flags: a non-super role may perform an action only
   if the module's feature flag is enabled AND the role holds that bit.
   SUPER_ADMIN always bypasses both. Edited in Admin → Feature Flags.
========================= */

/** Modules that take part in the permission matrix: key => display label. */
function permission_modules(): array
{
    return [
        'module_users'          => 'User Management',
        'module_teachers'       => 'Teacher Management',
        'module_students'       => 'Student Management',
        'module_branches'       => 'Branch Management',
        'module_classes'        => 'Class Management',
        'module_online_classes' => 'Online Classes',
        'module_attendance'     => 'Attendance',
        'module_billing'        => 'Billing',
        'module_reports'        => 'Reports',
        'module_audit'          => 'Audit Logs',
        'module_backup'         => 'Database Backup',
    ];
}

/** Roles the matrix can be edited for. SUPER_ADMIN is intentionally excluded. */
function permission_roles(): array
{
    return [ROLE_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
}

/**
 * Roles selectable when creating/editing a user account, gated by the current
 * release: a role only appears when the feature that makes it usable is enabled.
 * SUPER_ADMIN bypasses (sees all). Pass $currentRole when editing so an existing
 * user's role is never dropped from the list even if its module is now disabled.
 */
function available_user_roles(?string $currentRole = null): array
{
    $isSuper = current_user_role() === ROLE_SUPER_ADMIN;

    $roles = [];
    if ($isSuper) {
        $roles[] = ROLE_SUPER_ADMIN;
    }
    $roles[] = ROLE_ADMIN; // the admin portal is the core — always available
    if ($isSuper || is_feature_enabled('module_teachers')) {
        $roles[] = ROLE_TEACHER;
    }
    if ($isSuper || is_feature_enabled('module_students')) {
        $roles[] = ROLE_STUDENT;
    }
    if ($isSuper) {
        $roles[] = ROLE_PARENT; // no parent module/portal yet — owner only
    }

    // Editing must never silently drop the user's existing role.
    if ($currentRole !== null && $currentRole !== '' && !in_array($currentRole, $roles, true)) {
        $roles[] = $currentRole;
    }

    return $roles;
}

/** Display label for a role constant. */
function role_label(string $role): string
{
    $map = [
        ROLE_SUPER_ADMIN => 'Super Admin',
        ROLE_ADMIN       => 'Admin',
        ROLE_TEACHER     => 'Teacher',
        ROLE_STUDENT     => 'Student',
        ROLE_PARENT      => 'Parent',
    ];
    return $map[$role] ?? $role;
}

/** CRUD actions tracked per module: key => display label. */
function permission_actions(): array
{
    return [
        'view'   => 'View',
        'create' => 'Create',
        'edit'   => 'Edit',
        'delete' => 'Delete',
    ];
}

/**
 * The actions that actually make sense for a given module. Defaults to the full
 * CRUD set; read-only modules (Reports, Audit) and the Backup download expose
 * only View. Actions outside this set are never granted and render disabled in
 * the permissions UI.
 */
function module_applicable_actions(string $moduleKey): array
{
    $map = [
        'module_reports'        => ['view'],
        'module_audit'          => ['view'],
        'module_backup'         => ['view'],
        // Online classes are deactivated (edit), never hard-deleted from here —
        // deletion happens through the Classes module.
        'module_online_classes' => ['view', 'create', 'edit'],
    ];

    return $map[$moduleKey] ?? ['view', 'create', 'edit', 'delete'];
}

/** True if $action is meaningful for $moduleKey (see module_applicable_actions). */
function action_applies(string $moduleKey, string $action): bool
{
    return in_array($action, module_applicable_actions($moduleKey), true);
}

/**
 * Built-in default permission bits for a role/module, used before an admin has
 * customised them. Preserves the system's current behaviour: ADMIN gets full
 * access (view/create/edit/delete) to every module except super-admin-only
 * Backup — non-applicable actions (e.g. delete on read-only or
 * deactivate-only modules) are masked off below; TEACHER manages their own
 * Classes (My Classes), works with Attendance, and views & toggles their
 * Online Classes (availability); STUDENT/PARENT get nothing on these admin
 * modules (they use their own portals).
 */
function default_role_permission(string $role, string $moduleKey): array
{
    $none = ['view' => false, 'create' => false, 'edit' => false, 'delete' => false];
    $bits = $none;

    if ($role === ROLE_ADMIN) {
        $bits = $moduleKey === 'module_backup'
            ? $none
            : ['view' => true, 'create' => true, 'edit' => true, 'delete' => true];
    } elseif ($role === ROLE_TEACHER) {
        if ($moduleKey === 'module_classes') {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => true];
        } elseif ($moduleKey === 'module_attendance') {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => false];
        } elseif ($moduleKey === 'module_online_classes') {
            $bits = ['view' => true, 'create' => false, 'edit' => true, 'delete' => false];
        }
    } elseif ($role === ROLE_STUDENT) {
        // Student portal actions: view their classes; view/book(create)/cancel(edit)
        // their online classes; view payments and upload proof(create).
        if ($moduleKey === 'module_classes') {
            $bits = ['view' => true, 'create' => false, 'edit' => false, 'delete' => false];
        } elseif ($moduleKey === 'module_online_classes') {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => false];
        } elseif ($moduleKey === 'module_billing') {
            $bits = ['view' => true, 'create' => true, 'edit' => false, 'delete' => false];
        }
    }

    // Never grant an action the module doesn't actually support.
    foreach (array_keys($bits) as $action) {
        if (!action_applies($moduleKey, $action)) {
            $bits[$action] = false;
        }
    }

    return $bits;
}

/**
 * Creates the role_permissions table if needed and seeds each role/module with
 * the built-in defaults the first time only (INSERT IGNORE leaves any admin
 * customisations untouched). Idempotent.
 */
function ensure_role_permissions_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS role_permissions (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            role       VARCHAR(20)  NOT NULL,
            module_key VARCHAR(100) NOT NULL,
            can_view   TINYINT(1)   NOT NULL DEFAULT 0,
            can_create TINYINT(1)   NOT NULL DEFAULT 0,
            can_edit   TINYINT(1)   NOT NULL DEFAULT 0,
            can_delete TINYINT(1)   NOT NULL DEFAULT 0,
            updated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_role_module (role, module_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $insert = $pdo->prepare("
        INSERT IGNORE INTO role_permissions
            (role, module_key, can_view, can_create, can_edit, can_delete)
        VALUES (:role, :module_key, :can_view, :can_create, :can_edit, :can_delete)
    ");

    foreach (permission_roles() as $role) {
        foreach (array_keys(permission_modules()) as $moduleKey) {
            $d = default_role_permission($role, $moduleKey);
            $insert->execute([
                'role'       => $role,
                'module_key' => $moduleKey,
                'can_view'   => $d['view']   ? 1 : 0,
                'can_create' => $d['create'] ? 1 : 0,
                'can_edit'   => $d['edit']   ? 1 : 0,
                'can_delete' => $d['delete'] ? 1 : 0,
            ]);
        }
    }

    reconcile_role_permission_defaults($pdo);
}

/**
 * One-time, versioned upgrades that adjust *already-seeded* rows when a module
 * is newly brought under permission control. Without this, a deployment seeded
 * before a module was enforced keeps that module's row at all-zero and would
 * lock the role out the moment enforcement is added. Guarded by a sentinel row
 * (__meta__/seed_version) so each step runs exactly once and never clobbers an
 * admin's later edits. Add a new block and bump $target to ship another step.
 */
function reconcile_role_permission_defaults(PDO $pdo): void
{
    $target = 4;

    $current = $pdo->query("
        SELECT can_view FROM role_permissions
        WHERE role = '__meta__' AND module_key = 'seed_version' LIMIT 1
    ")->fetchColumn();
    $current = $current === false ? 0 : (int)$current;

    if ($current >= $target) {
        return;
    }

    // v1 — Teacher "My Classes" wired to module_classes. Grant the built-in
    // teacher view/create/edit for that one row (it was seeded all-zero before
    // Classes was enforced); leaves every other row, including admin
    // customisations, untouched.
    if ($current < 1) {
        $pdo->prepare("
            UPDATE role_permissions
            SET can_view = 1, can_create = 1, can_edit = 1
            WHERE role = :role AND module_key = 'module_classes'
        ")->execute(['role' => ROLE_TEACHER]);
    }

    // v2 — Teachers may now delete their own classes (a delete.php endpoint was
    // added). Grant the delete bit on module_classes for the teacher role.
    if ($current < 2) {
        $pdo->prepare("
            UPDATE role_permissions
            SET can_delete = 1
            WHERE role = :role AND module_key = 'module_classes'
        ")->execute(['role' => ROLE_TEACHER]);
    }

    // v3 — Admins may now delete in every module that supports deletion. Grant
    // the delete bit for each admin row whose built-in default allows it.
    if ($current < 3) {
        $grant = $pdo->prepare("
            UPDATE role_permissions
            SET can_delete = 1
            WHERE role = :role AND module_key = :mk
        ");
        foreach (array_keys(permission_modules()) as $moduleKey) {
            if (default_role_permission(ROLE_ADMIN, $moduleKey)['delete']) {
                $grant->execute(['role' => ROLE_ADMIN, 'mk' => $moduleKey]);
            }
        }
    }

    // v4 — Student portal wired to the matrix. Apply the built-in student
    // defaults for the modules students use (they were seeded all-zero before
    // the portal was enforced); leaves all other rows untouched.
    if ($current < 4) {
        $apply = $pdo->prepare("
            UPDATE role_permissions
            SET can_view = :v, can_create = :c, can_edit = :e, can_delete = :d
            WHERE role = :role AND module_key = :mk
        ");
        foreach (['module_classes', 'module_online_classes', 'module_billing'] as $mk) {
            $d = default_role_permission(ROLE_STUDENT, $mk);
            $apply->execute([
                'v' => $d['view'] ? 1 : 0, 'c' => $d['create'] ? 1 : 0,
                'e' => $d['edit'] ? 1 : 0, 'd' => $d['delete'] ? 1 : 0,
                'role' => ROLE_STUDENT, 'mk' => $mk,
            ]);
        }
    }

    $pdo->prepare("
        INSERT INTO role_permissions (role, module_key, can_view, can_create, can_edit, can_delete)
        VALUES ('__meta__', 'seed_version', :v_ins, 0, 0, 0)
        ON DUPLICATE KEY UPDATE can_view = :v_upd
    ")->execute(['v_ins' => $target, 'v_upd' => $target]);
}

/**
 * Loads the stored permission matrix as map[role][module_key] => bits.
 * Statically cached for the request; returns [] if the table is absent.
 */
function get_role_permissions(): array
{
    static $map = null;

    if ($map !== null) {
        return $map;
    }

    $map = [];
    try {
        $db   = new Database();
        $pdo  = $db->connect();
        $rows = $pdo->query("
            SELECT role, module_key, can_view, can_create, can_edit, can_delete
            FROM role_permissions
        ")->fetchAll();

        foreach ($rows as $r) {
            $map[$r['role']][$r['module_key']] = [
                'view'   => (bool)$r['can_view'],
                'create' => (bool)$r['can_create'],
                'edit'   => (bool)$r['can_edit'],
                'delete' => (bool)$r['can_delete'],
            ];
        }
    } catch (Exception $e) {
        $map = [];
    }

    return $map;
}

/**
 * True if $role may perform $action ('view'|'create'|'edit'|'delete') on
 * $moduleKey. SUPER_ADMIN always may. Falls back to the built-in defaults when
 * no row has been saved for the role/module yet. Defaults to the current role.
 */
function role_can(string $action, string $moduleKey, ?string $role = null): bool
{
    $role = $role ?? current_user_role() ?? '';

    if ($role === ROLE_SUPER_ADMIN) {
        return true;
    }

    $map  = get_role_permissions();
    $bits = $map[$role][$moduleKey] ?? default_role_permission($role, $moduleKey);

    return !empty($bits[$action]);
}

/**
 * View helper: true when the current role may perform $action on $moduleKey AND
 * the module's feature flag is enabled. Use to show/hide buttons and links.
 */
function can(string $action, string $moduleKey): bool
{
    if (current_user_role() === ROLE_SUPER_ADMIN) {
        return true;
    }

    return is_feature_enabled($moduleKey) && role_can($action, $moduleKey);
}

/**
 * Page guard: blocks the request unless the current role may perform $action on
 * $moduleKey. SUPER_ADMIN bypasses. A disabled feature flag or a missing
 * permission sends the user back to their own dashboard. Call after
 * require_login() / the coarse role gate, alongside require_feature().
 */
function require_permission(string $action, string $moduleKey): void
{
    if (current_user_role() === ROLE_SUPER_ADMIN) {
        return;
    }

    if (!is_feature_enabled($moduleKey) || !role_can($action, $moduleKey)) {
        redirect(dashboard_path_by_role(current_user_role() ?? ''));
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

/* =========================
   Session "not held" flag (class-wide cancellation / public holiday)
========================= */

function ensure_class_session_cancellations_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_session_cancellations (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT          NOT NULL,
            class_id         INT          NOT NULL,
            session_date     DATE         NOT NULL,
            reason           VARCHAR(20)  NOT NULL DEFAULT 'CANCELLED',
            note             VARCHAR(255) NOT NULL DEFAULT '',
            created_by       INT          NULL,
            created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_session_date (class_session_id, session_date),
            INDEX idx_csc_class (class_id),
            INDEX idx_csc_date (session_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** The cancellation row for a session on a date, or null if it ran as normal. */
function get_session_cancellation(PDO $pdo, int $classSessionId, string $date): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, reason, note, created_at
        FROM class_session_cancellations
        WHERE class_session_id = :sid AND session_date = :d
        LIMIT 1
    ");
    $stmt->execute(['sid' => $classSessionId, 'd' => $date]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Human-friendly label for a session cancellation reason. */
function session_cancellation_label(string $reason): string
{
    $map = [
        'CANCELLED' => 'Class Cancelled',
        'HOLIDAY'   => 'Public Holiday',
        'OTHER'     => 'Not Held',
    ];
    return $map[$reason] ?? 'Not Held';
}

/* =========================
   Replacement / makeup classes
========================= */

function ensure_class_session_replacements_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_session_replacements (
            id                        INT AUTO_INCREMENT PRIMARY KEY,
            class_id                  INT          NOT NULL,
            original_class_session_id INT          NOT NULL,
            original_date             DATE         NOT NULL,
            replacement_date          DATE         NOT NULL,
            start_time                TIME         NOT NULL,
            end_time                  TIME         NOT NULL,
            note                      VARCHAR(255) NOT NULL DEFAULT '',
            created_by                INT          NULL,
            created_at                TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_original (original_class_session_id, original_date),
            INDEX idx_csr_class (class_id),
            INDEX idx_csr_date (replacement_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** The replacement scheduled for a cancelled session occurrence, or null. */
function get_session_replacement(PDO $pdo, int $originalSessionId, string $originalDate): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, replacement_date, start_time, end_time, note
        FROM class_session_replacements
        WHERE original_class_session_id = :sid AND original_date = :d
        LIMIT 1
    ");
    $stmt->execute(['sid' => $originalSessionId, 'd' => $originalDate]);
    $row = $stmt->fetch();
    return $row ?: null;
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