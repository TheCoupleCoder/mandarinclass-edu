<?php

require_once __DIR__ . '/mailer.php'; // SMTP mailer + send_email() helper

function redirect(string $path): void
{
    if (function_exists('access_shadow_note_redirect')) {
        access_shadow_note_redirect($path); // permission shadow mode (includes/access.php)
    }
    header('Location: ' . BASE_URL . '/' . ltrim($path, '/'));
    exit;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/* =========================
   Date simulation (testing)
   Lets a SUPER_ADMIN pretend "today" is a different date so the date-driven
   lifecycle (enrollment periods, attendance window, billing month, class close)
   can be tested without touching the OS clock. Gated to localhost via
   SIM_DATE_ENABLED. Use app_today()/app_now() instead of date()/time() in any
   logic that should follow the simulated date. NOTE: SQL NOW()/CURRENT_TIMESTAMP
   (created/updated stamps) are not affected — they always use real time.
========================= */

/** True when date simulation is permitted in this environment (localhost only). */
function sim_date_enabled(): bool
{
    return defined('SIM_DATE_ENABLED') && SIM_DATE_ENABLED === true;
}

/** The simulated date (YYYY-MM-DD) if one is set and active, else ''. */
function sim_date(): string
{
    if (!sim_date_enabled() || empty($_SESSION['sim_date'])) {
        return '';
    }
    // Only the real super admin may time-travel — but keep it active while they
    // impersonate (same session) so the student/teacher portals can be tested too.
    if (!function_exists('current_user_role')) {
        return '';
    }
    $isSuper = current_user_role() === ROLE_SUPER_ADMIN || !empty($_SESSION['impersonator_id']);
    return $isSuper ? (string)$_SESSION['sim_date'] : '';
}

/** Effective "now" as a timestamp: real time-of-day shifted onto the simulated date. */
function app_now(): int
{
    $sim = sim_date();
    if ($sim === '') {
        return time();
    }
    // Shift by whole days so the time-of-day (and "● Now" highlighting) stays real.
    $simMidnight   = strtotime($sim . ' 00:00:00');
    $todayMidnight = strtotime(date('Y-m-d') . ' 00:00:00');
    if ($simMidnight === false) {
        return time();
    }
    return time() + ($simMidnight - $todayMidnight);
}

/** Effective "today" formatted — drop-in replacement for date('Y-m-d') in logic. */
function app_today(string $fmt = 'Y-m-d'): string
{
    return date($fmt, app_now());
}

function dashboard_path_by_role(string $role): string
{
    switch ($role) {
        case ROLE_SUPER_ADMIN:
        case ROLE_ADMIN:
        case ROLE_BRANCH_ADMIN:
            return 'modules/admin/dashboard.php';

        case ROLE_TEACHER:
            return 'modules/teacher/dashboard.php';

        case ROLE_STUDENT:
            return 'modules/student/dashboard.php';

        default:
            return 'login.php';
    }
}

/* =========================
   Flash messages (one-shot, session-based)
   Queue feedback before a redirect with flash_set(); the target page prints it
   once via flash_render(). Unlike ?deleted=1-style URL params, a message never
   re-appears on refresh and stale alerts can't be bookmarked.
========================= */

/** Queue a one-shot message for the next rendered page. $type: success|error|warning. */
function flash_set(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/** All queued flash messages, clearing the queue. */
function flash_get(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($flashes) ? $flashes : [];
}

/** Echo queued flash messages as alert divs. Call at the top of .page-content. */
function flash_render(): void
{
    $classMap = [
        'success' => 'alert-success',
        'error'   => 'alert-error',
        'warning' => 'alert-warning',
    ];
    foreach (flash_get() as $flash) {
        $cls = $classMap[$flash['type'] ?? ''] ?? 'alert-warning';
        echo '<div class="' . $cls . '">' . e($flash['message'] ?? '') . '</div>' . "\n";
    }
}

/**
 * Branded, user-facing fatal error page — replaces bare die() so the user
 * always keeps navigation. Handles both moments a fatal can occur:
 *   • before any output (POST handlers) → standalone styled page + status code;
 *   • mid-page after header.php opened the layout → styled card, document closed.
 * Never returns.
 */
function render_error_page(string $message, int $statusCode = 400): void
{
    $loggedIn = !empty($_SESSION['user_id']) && function_exists('current_user_role');
    $backPath = $loggedIn ? dashboard_path_by_role((string)current_user_role()) : 'login.php';
    $backUrl  = BASE_URL . '/' . ltrim($backPath, '/');
    $backText = $loggedIn ? '← Back to my dashboard' : '← Back to login';
    $msg      = e($message);
    $app      = e(defined('APP_NAME') ? APP_NAME : 'Portal');

    if (!headers_sent()) {
        http_response_code($statusCode);
        echo <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Something went wrong | {$app}</title>
<style>
    body{margin:0;font-family:'Inter',Arial,sans-serif;background:#f9f3ec;color:#2c160d;
         min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;}
    .err-card{background:#fff;border:1px solid #e8dccc;border-radius:14px;
              box-shadow:0 10px 30px rgba(44,22,13,.08);max-width:460px;width:100%;
              padding:36px 32px;text-align:center;}
    .err-card h1{font-size:22px;margin:0 0 10px;}
    .err-card p{color:#6d584a;font-size:15px;line-height:1.5;margin:0 0 24px;}
    .err-btn{display:inline-block;background:#8b451e;color:#fff;text-decoration:none;
             font-weight:700;font-size:15px;padding:12px 22px;border-radius:10px;}
    .err-btn:hover{background:#6e3415;}
</style>
</head>
<body>
<div class="err-card">
    <h1>Something went wrong</h1>
    <p>{$msg}</p>
    <a class="err-btn" href="{$backUrl}">{$backText}</a>
</div>
</body>
</html>
HTML;
    } else {
        // header.php already opened <body> and .app-wrapper (sidebar not yet
        // included) — render a self-contained card and close the document.
        echo <<<HTML
<main class="main-content">
    <div class="page-content">
        <div class="content-card" style="max-width:560px;">
            <h2 style="margin-top:0;">Something went wrong</h2>
            <div class="alert-error">{$msg}</div>
            <p style="margin-bottom:0;"><a href="{$backUrl}">{$backText}</a></p>
        </div>
    </div>
</main>
</div>
</body>
</html>
HTML;
    }
    exit;
}

/**
 * Paginate a SELECT: runs a COUNT(*) over $baseSql (no ORDER BY/LIMIT — GROUP BY
 * is fine, COUNT(*) wraps it as a derived table so it counts post-group rows),
 * clamps $page to the resulting range, then re-runs $baseSql with $orderBy and
 * LIMIT/OFFSET appended for that page. $perPage/$offset are cast ints, embedded
 * directly (not bound) since PDO's EMULATE_PREPARES=false makes LIMIT/OFFSET
 * placeholders awkward — safe here as both are server-computed integers.
 * Returns ['rows' => [...], 'total' => int, 'page' => int, 'perPage' => int, 'totalPages' => int].
 */
function paginate(PDO $pdo, string $baseSql, array $params, int $page, int $perPage, string $orderBy = ''): array
{
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM (' . $baseSql . ') AS pg_count');
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($total / $perPage));
    $page       = max(1, min($totalPages, $page));
    $offset     = ($page - 1) * $perPage;

    $pageSql = $baseSql
        . ($orderBy !== '' ? ' ' . $orderBy : '')
        . ' LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset;
    $pageStmt = $pdo->prepare($pageSql);
    $pageStmt->execute($params);

    return [
        'rows'       => $pageStmt->fetchAll(),
        'total'      => $total,
        'page'       => $page,
        'perPage'    => $perPage,
        'totalPages' => $totalPages,
    ];
}

/**
 * Cloudflare's published edge IP ranges (https://www.cloudflare.com/ips/).
 * If the site ever moves off Cloudflare, this list is simply never matched —
 * client_ip() then safely falls back to REMOTE_ADDR. Keep it reasonably current.
 */
function cloudflare_ip_ranges(): array
{
    return [
        // IPv4
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        // IPv6
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
}

/** True if $ip falls inside the given CIDR (handles both IPv4 and IPv6). */
function ip_in_cidr(string $ip, string $cidr): bool
{
    if (strpos($cidr, '/') === false) {
        return false;
    }
    [$subnet, $bits] = explode('/', $cidr, 2);
    $bits = (int)$bits;

    $ipBin     = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false; // mismatched families (v4 vs v6) or invalid input
    }

    $fullBytes = intdiv($bits, 8);
    $remBits   = $bits % 8;

    if ($fullBytes > 0 && strncmp($ipBin, $subnetBin, $fullBytes) !== 0) {
        return false;
    }
    if ($remBits !== 0) {
        $mask = chr((0xff << (8 - $remBits)) & 0xff);
        if ((ord($ipBin[$fullBytes]) & ord($mask)) !== (ord($subnetBin[$fullBytes]) & ord($mask))) {
            return false;
        }
    }
    return true;
}

/** True if $ip is one of Cloudflare's edge IPs. */
function is_cloudflare_ip(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return false;
    }
    foreach (cloudflare_ip_ranges() as $cidr) {
        if (ip_in_cidr($ip, $cidr)) {
            return true;
        }
    }
    return false;
}

/**
 * The real client IP. Behind Cloudflare every request's REMOTE_ADDR is a
 * Cloudflare edge IP, so the true visitor is in CF-Connecting-IP. We trust that
 * header ONLY when REMOTE_ADDR is actually a Cloudflare IP — otherwise a client
 * could spoof it. Falls back to REMOTE_ADDR in every other case.
 */
function client_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';

    $cf = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)
        && $remote !== '' && is_cloudflare_ip($remote)) {
        return $cf;
    }

    return $remote;
}

/**
 * Writes one activity-log entry. $ctx (optional, see includes/audit.php):
 * 'entity' => [type, id, label?], 'branch' => id, 'changes' => list or
 * audit_changes(...). Never stops the request if logging fails.
 */
function audit_log($action, $module, $description = '', array $ctx = [])
{
    try {
        require_once __DIR__ . '/../config/database.php';

        $db = new Database();
        $pdo = $db->connect();

        $userId = $_SESSION['user_id'] ?? null;
        $ipAddress = client_ip() ?: null;
        $userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr((string)$_SERVER['HTTP_USER_AGENT'], 0, 500) : null;

        // Who: the signed-in account, and the Owner behind it while using
        // "Log in as". The name is kept so the entry reads after a delete.
        $realUserId = !empty($_SESSION['impersonator_id']) ? (int)$_SESSION['impersonator_id'] : null;
        $actorName  = isset($_SESSION['full_name']) ? mb_substr((string)$_SESSION['full_name'], 0, 150) : null;

        // Which record, at which branch, and what changed.
        $entityType = $entityId = $entityLabel = $branchId = $changes = null;
        if (!empty($ctx['entity']) && is_array($ctx['entity'])) {
            $entityType  = (string)$ctx['entity'][0];
            $entityId    = (int)($ctx['entity'][1] ?? 0) ?: null;
            $entityLabel = $ctx['entity'][2] ?? null;
            if ($entityLabel === null && $entityId && function_exists('audit_entity_label')) {
                $entityLabel = audit_entity_label($pdo, $entityType, $entityId);
            }
            $entityLabel = $entityLabel !== null ? mb_substr((string)$entityLabel, 0, 190) : null;
        }
        if (array_key_exists('branch', $ctx)) {
            $branchId = $ctx['branch'] !== null ? (int)$ctx['branch'] : null;
        } elseif ($entityType && $entityId && function_exists('audit_entity_branch')) {
            $branchId = audit_entity_branch($pdo, $entityType, $entityId);
        }
        if (!empty($ctx['changes']) && is_array($ctx['changes'])) {
            $changes = json_encode(array_values($ctx['changes']), JSON_UNESCAPED_UNICODE);
        }

        $row = [
            'user_id' => $userId,
            'real_user_id' => $realUserId,
            'actor_name' => $actorName,
            'action' => $action,
            'module' => $module,
            'description' => $description,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'entity_label' => $entityLabel,
            'branch_id' => $branchId,
            'changes' => $changes,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ];
        $sql = "INSERT INTO audit_logs (" . implode(', ', array_keys($row)) . ") VALUES (:" . implode(', :', array_keys($row)) . ")";
        try {
            $pdo->prepare($sql)->execute($row);
        } catch (PDOException $e) {
            // First entry after the deploy: add the new columns, then retry.
            if (!function_exists('audit_ensure_schema')) {
                throw $e;
            }
            audit_ensure_schema($pdo);
            $pdo->prepare($sql)->execute($row);
        }

        // Entries are kept one year; tidy up now and then.
        if (function_exists('audit_purge') && random_int(1, 200) === 1) {
            audit_purge($pdo);
        }
    } catch (Throwable $e) {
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
            render_error_page('Invalid security token. Please go back, refresh the page, and try again.', 403);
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

/**
 * Teacher intro videos default OFF when the flag row is absent (e.g. a fresh
 * deploy before Release Control has been opened) — the feature ships hidden.
 * Mirrors email_notifications_enabled(); do NOT use is_feature_enabled() here,
 * which would default a missing flag to ON.
 */
function teacher_videos_enabled(): bool
{
    $flags = get_feature_flags();
    return !empty($flags['feature_teacher_videos']);
}

/**
 * Public online enrolment. Same default-OFF rule as teacher_videos_enabled():
 * this one guards a page on the OPEN internet, so a missing flag row must never
 * be read as "on". Until submission is built (phase 2), leaving it off keeps
 * real visitors on the WhatsApp path instead of a form that cannot be sent.
 *
 * A signed-in super admin always sees it, mirroring require_feature()'s bypass,
 * so the page can be previewed and demoed before release.
 */
function public_enrollment_enabled(): bool
{
    if (function_exists('current_user_role') && current_user_role() === ROLE_SUPER_ADMIN) {
        return true;
    }

    $flags = get_feature_flags();
    return !empty($flags['feature_public_enrollment']);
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
        'module_packages'       => 'Packages & Credits',
        'module_attendance'     => 'Attendance',
        'module_billing'        => 'Billing',
        'module_reports'        => 'Reports',
        'module_audit'          => 'Audit Logs',
        // module_backup is intentionally excluded: it is a SUPER_ADMIN-only tool,
        // so neither feature flags nor role permissions apply to it.
    ];
}

/** Roles the matrix can be edited for. SUPER_ADMIN is intentionally excluded. */
function permission_roles(): array
{
    return [ROLE_ADMIN, ROLE_BRANCH_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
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

    // A branch admin may only ever create the two roles that belong to a
    // branch. Letting one mint ADMIN or BRANCH_ADMIN accounts would be a
    // privilege escalation straight out of their own branch. The same goes
    // for anyone signed in through a second role (their session role is only
    // a portal marker, not the built-in role's rights).
    if (current_user_role() === ROLE_BRANCH_ADMIN
        || (function_exists('access_acting_via_extra_role') && access_acting_via_extra_role())) {
        $roles = [];
        if (is_feature_enabled('module_teachers')) {
            $roles[] = ROLE_TEACHER;
        }
        if (is_feature_enabled('module_students')) {
            $roles[] = ROLE_STUDENT;
        }
        // Editing must never silently drop the user's existing role — but a
        // branch admin still cannot promote anyone into the admin tier, so
        // only branch-level roles are carried over.
        if ($currentRole !== null && in_array($currentRole, [ROLE_TEACHER, ROLE_STUDENT], true)
            && !in_array($currentRole, $roles, true)) {
            $roles[] = $currentRole;
        }
        return $roles;
    }

    $roles = [];
    if ($isSuper) {
        $roles[] = ROLE_SUPER_ADMIN;
    }
    $roles[] = ROLE_ADMIN; // the admin portal is the core — always available
    $roles[] = ROLE_BRANCH_ADMIN;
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
        ROLE_BRANCH_ADMIN => 'Branch Admin',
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
        // Read-only modules.
        'module_reports'        => ['view'],
        'module_audit'          => ['view'],
        // Attendance is marked (create) and cleared (delete); there is no separate
        // "edit" action — re-marking simply re-creates the row.
        'module_attendance'     => ['view', 'create', 'delete'],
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
    } elseif ($role === ROLE_BRANCH_ADMIN) {
        // Full admin powers, but only ever over their own branch (enforced
        // separately by current_branch_id() / require_branch_access(), which
        // the matrix knows nothing about). The exceptions:
        //   • module_branches — read-only: they may look at their own branch's
        //     details but never create, rename or deactivate a branch;
        //   • module_packages — read-only: packages, levels, programmes, fees
        //     and credits are GLOBAL, so an edit at one branch changes every
        //     branch. They can read prices and credit balances, not set them;
        //   • module_audit / module_backup — head-office tools, no access.
        if ($moduleKey === 'module_branches' || $moduleKey === 'module_packages') {
            $bits = ['view' => true, 'create' => false, 'edit' => false, 'delete' => false];
        } elseif ($moduleKey === 'module_audit' || $moduleKey === 'module_backup') {
            $bits = $none;
        } else {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => true];
        }
    } elseif ($role === ROLE_TEACHER) {
        if ($moduleKey === 'module_classes') {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => true];
        } elseif ($moduleKey === 'module_attendance') {
            $bits = ['view' => true, 'create' => true, 'edit' => true, 'delete' => false];
        } elseif ($moduleKey === 'module_online_classes') {
            $bits = ['view' => true, 'create' => false, 'edit' => true, 'delete' => false];
        } elseif ($moduleKey === 'module_students') {
            // Read-only: view students at their own branch(es), no create/edit/delete.
            $bits = ['view' => true, 'create' => false, 'edit' => false, 'delete' => false];
        }
    } elseif ($role === ROLE_STUDENT) {
        // Student portal actions: view their classes and book(create) a drop-in
        // seat for a specific date; view/book(create)/cancel(edit) their online
        // classes; view payments and upload proof(create).
        if ($moduleKey === 'module_classes') {
            $bits = ['view' => true, 'create' => true, 'edit' => false, 'delete' => false];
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
    $target = 7;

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

    // v5 — Teacher Attendance wired in. The teacher row for module_attendance was seeded
    // all-zero before attendance was permission-enforced, so teachers couldn't mark (or
    // even view) attendance for their own classes. Grant the built-in teacher defaults
    // (view/create/edit; delete stays off) for that one row. The attendance screens already
    // scope teachers to c.teacher_id, so this enables marking only for classes assigned to
    // them. Leaves admin customisations and every other row untouched.
    if ($current < 5) {
        $d = default_role_permission(ROLE_TEACHER, 'module_attendance');
        $pdo->prepare("
            UPDATE role_permissions
            SET can_view = :v, can_create = :c, can_edit = :e
            WHERE role = :role AND module_key = 'module_attendance'
        ")->execute([
            'v'    => $d['view']   ? 1 : 0,
            'c'    => $d['create'] ? 1 : 0,
            'e'    => $d['edit']   ? 1 : 0,
            'role' => ROLE_TEACHER,
        ]);
    }

    // v6 — Drop-in booking: students may now book a class session seat for a
    // specific date (modules/student/classes/book.php), so the student
    // module_classes row needs the create bit. Grant it without touching
    // view/edit/delete or any admin customisation on that row.
    if ($current < 6) {
        $pdo->prepare("
            UPDATE role_permissions
            SET can_create = 1
            WHERE role = :role AND module_key = 'module_classes'
        ")->execute(['role' => ROLE_STUDENT]);
    }

    // v7 — Teachers can now view the Students list (People > Students), scoped to
    // their own branch(es). The teacher row for module_students was seeded
    // all-zero before this was enforced. Grant the built-in view-only default.
    if ($current < 7) {
        $pdo->prepare("
            UPDATE role_permissions
            SET can_view = 1
            WHERE role = :role AND module_key = 'module_students'
        ")->execute(['role' => ROLE_TEACHER]);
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

    // Permission redesign, phase 3: for the signed-in user, an area switched
    // to the new rules answers from the new model (includes/access.php).
    if ($role === current_user_role() && function_exists('access_legacy_override')) {
        $override = access_legacy_override($action, $moduleKey, $role);
        if ($override !== null) {
            return $override;
        }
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
   Branch scoping (BRANCH_ADMIN)
   A second, orthogonal axis to the permission matrix. The matrix answers
   "may this role do X?"; this answers "to WHICH branch's records?".
   SUPER_ADMIN / ADMIN are unscoped (see everything). BRANCH_ADMIN works at the
   branches they were given (one or several, current_branch_ids()) and must
   never see or touch another.

   Two call sites per page, both required:
     • lists   — branch_scope_sql('c.branch_id', $params) appended to the WHERE;
     • records — require_branch_access($row['branch_id']) before showing or
                 mutating one, so a guessed ?id= can't cross the boundary.
   Fails closed: a BRANCH_ADMIN with no branch assigned matches nothing.
========================= */

/** True for every role that lands in the admin portal (/modules/admin). */
function is_admin_role(?string $role = null): bool
{
    $role = $role ?? current_user_role() ?? '';
    return in_array($role, [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_BRANCH_ADMIN], true);
}

/** True when the current user's view of the data is limited to their branch(es). */
function is_branch_scoped(): bool
{
    return current_user_role() === ROLE_BRANCH_ADMIN;
}

/**
 * The branch the current user is pinned to, or null when unscoped
 * (SUPER_ADMIN / ADMIN / any non-admin role). Read from the database rather
 * than the session so a branch reassignment takes effect immediately instead
 * of waiting for the user to log out; memoised for the request.
 *
 * Returns null for a BRANCH_ADMIN whose branch_id is unset — callers must treat
 * that as "no access", never as "all access". is_branch_scoped() is the check
 * that distinguishes the two.
 */
function current_branch_id(): ?int
{
    // Several branches (2026-12): this is the FIRST of them, for the few
    // places that need one default branch. Anything that limits what is seen
    // or changed must use current_branch_ids() / the branch_scope_* helpers.
    $ids = current_branch_ids();
    return $ids[0] ?? null;
}

/**
 * Every branch the current branch manager works at. [] for everyone who is not
 * branch-scoped, and [] for a branch manager with no branch (sees nothing).
 * Read from the database rather than the session so a change takes effect at
 * once; memoised for the request.
 */
function current_branch_ids(): array
{
    static $cacheUid = null;
    static $cache = [];

    if (!is_branch_scoped()) {
        return [];
    }
    // Acting through an extra office role: that role's branches.
    if (function_exists('access_session_branches') && ($acting = access_session_branches()) !== null) {
        return $acting;
    }
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($cacheUid === $uid) {
        return $cache;
    }
    try {
        $cache = branch_admin_branch_ids((new Database())->connect(), $uid);
    } catch (Throwable $e) {
        $cache = []; // fail closed rather than leaking every branch
    }
    $cacheUid = $uid;
    return $cache;
}

/**
 * Branches a branch manager manages through their MAIN role. Several are
 * allowed (2026-12): they are user_role_branches rows on the person's
 * main-role entry in user_roles. users.branch_id keeps the first of them, so
 * older code and a rollback still work, and is read when there are no rows.
 */
function branch_admin_branch_ids(PDO $pdo, int $userId): array
{
    $ids = [];
    try {
        $q = $pdo->prepare("
            SELECT urb.branch_id
            FROM user_role_branches urb
            JOIN user_roles ur ON ur.id = urb.user_role_id
            WHERE ur.user_id = :u AND ur.is_home = 1
            ORDER BY urb.branch_id
        ");
        $q->execute(['u' => $userId]);
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        $ids = [];
    }
    if (!$ids) {
        try {
            $q = $pdo->prepare("SELECT branch_id FROM users WHERE id = :u AND branch_id IS NOT NULL");
            $q->execute(['u' => $userId]);
            $v = $q->fetchColumn();
            if ($v !== false && $v !== null) {
                $ids = [(int)$v];
            }
        } catch (Throwable $e) {
            $ids = [];
        }
    }
    return $ids;
}

/**
 * Saves the branches a branch manager manages (main role): users.branch_id =
 * the first, and one user_role_branches row per branch on the main-role
 * entry. Runs no DDL, so it is safe inside the caller's transaction. Call it
 * AFTER access_set_home_role(), which rebuilds the main-role entry.
 */
function set_branch_admin_branches(PDO $pdo, int $userId, array $branchIds): void
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $branchIds))));
    sort($ids);
    $pdo->prepare("UPDATE users SET branch_id = :b WHERE id = :u")->execute(['b' => $ids[0] ?? null, 'u' => $userId]);
    $home = $pdo->prepare("SELECT id FROM user_roles WHERE user_id = :u AND is_home = 1 LIMIT 1");
    $home->execute(['u' => $userId]);
    $homeId = $home->fetchColumn();
    if ($homeId === false) {
        return;
    }
    $pdo->prepare("DELETE FROM user_role_branches WHERE user_role_id = :h")->execute(['h' => (int)$homeId]);
    $ins = $pdo->prepare("INSERT INTO user_role_branches (user_role_id, branch_id) VALUES (:h, :b)");
    foreach ($ids as $b) {
        $ins->execute(['h' => (int)$homeId, 'b' => $b]);
    }
}

/**
 * "$column = :p" for one branch (exactly the SQL used before several branches
 * were possible), "$column IN (:p_0, :p_1, ...)" for several. Binds into $params.
 */
function branch_scope_in(string $column, array $ids, array &$params, string $placeholder): string
{
    $ids = array_values($ids);
    if (count($ids) === 1) {
        $params[$placeholder] = (int)$ids[0];
        return $column . ' = :' . $placeholder;
    }
    $names = [];
    foreach ($ids as $i => $id) {
        $params[$placeholder . '_' . $i] = (int)$id;
        $names[] = ':' . $placeholder . '_' . $i;
    }
    return $column . ' IN (' . implode(', ', $names) . ')';
}

/** Name(s) of the branch(es) the current user works at ("Kajang, Puchong"), or null. */
function current_branch_name(): ?string
{
    static $loaded = false;
    static $name = null;

    if ($loaded) {
        return $name;
    }
    $loaded = true;

    $ids = current_branch_ids();
    if (!$ids) {
        return null;
    }

    try {
        $pdo = (new Database())->connect();
        $params = [];
        $stmt = $pdo->prepare("SELECT branch_name FROM branches WHERE "
            . branch_scope_in('id', $ids, $params, 'cbn') . " ORDER BY branch_name");
        $stmt->execute($params);
        $names = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $name = $names ? implode(', ', $names) : null;
    } catch (Exception $e) {
        $name = null;
    }

    return $name;
}

/** The branch ids the current user may see. null = unrestricted; [] = nothing. */
function allowed_branch_ids(): ?array
{
    if (!is_branch_scoped()) {
        return null;
    }
    return current_branch_ids();
}

/**
 * SQL fragment restricting $column to the current user's branch, for appending
 * to an existing WHERE (it always starts with " AND "). Returns '' when the
 * user is unscoped, so unscoped queries are byte-for-byte what they were.
 * Binds through $params by reference under a unique placeholder name.
 *
 *   $sql .= " WHERE c.status = 'ACTIVE'" . branch_scope_sql('c.branch_id', $params);
 */
function branch_scope_sql(string $column, array &$params, string $placeholder = 'scope_branch'): string
{
    if (!is_branch_scoped()) {
        return '';
    }

    $ids = current_branch_ids();
    if (!$ids) {
        return ' AND 1 = 0 '; // assigned to no branch → sees nothing
    }

    return ' AND ' . branch_scope_in($column, $ids, $params, $placeholder) . ' ';
}

/**
 * SQL fragment (always starting with " AND ") restricting a query to students
 * based at the current user's branch. $studentIdCol is the students.id column
 * as the query names it. Returns '' when the current user is unscoped.
 *
 * Use this — not branch_scope_sql() on a class's branch — wherever the record
 * hangs off a student rather than a class. Billing is the main case: packages
 * and credits are global, so a package invoice has no class and therefore no
 * branch of its own; the student it belongs to is what places it at a branch.
 */
function branch_scope_student_sql(string $studentIdCol, array &$params, string $placeholder = 'scope_branch'): string
{
    if (!is_branch_scoped()) {
        return '';
    }

    $ids = current_branch_ids();
    if (!$ids) {
        return ' AND 1 = 0 ';
    }

    return " AND {$studentIdCol} IN (
                SELECT student_id FROM student_branches WHERE " . branch_scope_in('branch_id', $ids, $params, $placeholder) . "
            ) ";
}

/** True if the current user may act on a record belonging to $branchId. */
function can_access_branch($branchId): bool
{
    if (!is_branch_scoped()) {
        return true;
    }
    return in_array((int)$branchId, current_branch_ids(), true);
}

/**
 * Page/endpoint guard: stops the request unless the record's branch is the
 * current user's. Call immediately after loading the record, before rendering
 * or mutating it. Never returns when access is denied.
 */
function require_branch_access($branchId): void
{
    if (can_access_branch($branchId)) {
        return;
    }

    audit_log(
        'BRANCH_SCOPE_DENIED',
        'SECURITY',
        'Branch admin attempted to access a record at branch ' . (string)(int)$branchId
    );
    render_error_page('That record belongs to another branch.', 403);
}

/**
 * True if $studentId is based at a branch the current user may act on.
 * Always true when unscoped. Students may attend several branches, so this is
 * an "any overlap" test — the same shape as the teacher check already used to
 * decide who may open a student's profile.
 */
function student_in_branch_scope(PDO $pdo, int $studentId): bool
{
    if (!is_branch_scoped()) {
        return true;
    }
    $ids = current_branch_ids();
    if (!$ids) {
        return false;
    }

    $params = ['s' => $studentId];
    $stmt = $pdo->prepare("
        SELECT 1 FROM student_branches
        WHERE student_id = :s AND " . branch_scope_in('branch_id', $ids, $params, 'b') . " LIMIT 1
    ");
    $stmt->execute($params);
    return (bool)$stmt->fetchColumn();
}

/** True if $teacherId is assigned to a branch the current user may act on. */
function teacher_in_branch_scope(PDO $pdo, int $teacherId): bool
{
    if (!is_branch_scoped()) {
        return true;
    }
    $ids = current_branch_ids();
    if (!$ids) {
        return false;
    }

    $params = ['t' => $teacherId];
    $stmt = $pdo->prepare("
        SELECT 1 FROM teacher_branches
        WHERE teacher_id = :t AND " . branch_scope_in('branch_id', $ids, $params, 'b') . " LIMIT 1
    ");
    $stmt->execute($params);
    return (bool)$stmt->fetchColumn();
}

/**
 * True if the current user may manage the user account $user (an array with at
 * least `id` and `role`).
 *
 * For a branch admin the answer is yes only for the two branch-level roles —
 * a teacher assigned to their branch, or a student based at it. Every admin-tier
 * account (SUPER_ADMIN, ADMIN, another BRANCH_ADMIN) and every PARENT is out of
 * reach: those accounts have no branch of their own, and being able to edit one
 * would be a way out of the branch entirely.
 */
function user_in_branch_scope(PDO $pdo, array $user): bool
{
    if (!is_branch_scoped()) {
        return true;
    }

    $ids = current_branch_ids();
    if (!$ids) {
        return false;
    }

    $userId = (int)($user['id'] ?? 0);
    $role   = function_exists('access_target_home_role') && $userId > 0
        ? access_target_home_role($pdo, $user)
        : (string)($user['role'] ?? '');

    if ($role === ROLE_TEACHER) {
        $params = ['uid' => $userId];
        $stmt = $pdo->prepare("
            SELECT 1
            FROM teachers t
            INNER JOIN teacher_branches tb ON tb.teacher_id = t.id
            WHERE t.user_id = :uid AND " . branch_scope_in('tb.branch_id', $ids, $params, 'b') . "
            LIMIT 1
        ");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    if ($role === ROLE_STUDENT) {
        $params = ['uid' => $userId];
        $stmt = $pdo->prepare("
            SELECT 1
            FROM students s
            INNER JOIN student_branches sb ON sb.student_id = s.id
            WHERE s.user_id = :uid AND " . branch_scope_in('sb.branch_id', $ids, $params, 'b') . "
            LIMIT 1
        ");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    return false;
}

/** Page/endpoint guard: stops the request unless $user is in the user's branch. */
function require_user_branch_access(PDO $pdo, array $user): void
{
    // Office admin accounts can't be changed through a second role.
    if (function_exists('access_acting_via_extra_role') && access_acting_via_extra_role()
        && in_array(access_target_home_role($pdo, $user), [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_BRANCH_ADMIN], true)) {
        audit_log('ACCESS_DENIED', 'SECURITY', 'Tried to open admin account ID ' . (int)($user['id'] ?? 0) . ' through a second role');
        render_error_page('Office admin accounts can only be changed from your main role.', 403);
    }
    // Only the Owner opens, edits, resets, locks or deletes an Owner account.
    if (current_user_role() !== ROLE_SUPER_ADMIN
        && (function_exists('access_target_home_role') ? access_target_home_role($pdo, $user) : (string)($user['role'] ?? '')) === ROLE_SUPER_ADMIN) {
        audit_log('ACCESS_DENIED', 'SECURITY', 'Tried to open the owner account ID ' . (int)($user['id'] ?? 0));
        render_error_page('Only the owner can change the owner account.', 403);
    }
    // Someone whose second role gives more than you have (e.g. a teacher who
    // is also office admin for every branch) is out of your reach: resetting
    // their password would hand you that role.
    if (function_exists('access_target_extra_role_problem') && ($p = access_target_extra_role_problem($pdo, $user)) !== '') {
        audit_log('ACCESS_DENIED', 'SECURITY', 'Tried to open user ID ' . (int)($user['id'] ?? 0) . ' who holds a stronger second role');
        render_error_page($p, 403);
    }
    if (user_in_branch_scope($pdo, $user)) {
        return;
    }

    audit_log(
        'BRANCH_SCOPE_DENIED',
        'SECURITY',
        'Branch admin attempted to access user ID ' . (int)($user['id'] ?? 0) . ' outside their branch'
    );
    render_error_page('That account does not belong to your branch.', 403);
}

/**
 * SQL fragment (always starting with " AND ") restricting a `users` query to
 * the accounts a branch admin may manage — see user_in_branch_scope() for the
 * rule. $userIdCol is the users.id column as the query names it. Returns ''
 * when the current user is unscoped.
 */
function branch_scope_users_sql(string $userIdCol, array &$params): string
{
    if (!is_branch_scoped()) {
        return '';
    }

    $ids = current_branch_ids();
    if (!$ids) {
        return ' AND 1 = 0 ';
    }

    // Two distinct placeholder sets on purpose: with PDO::ATTR_EMULATE_PREPARES=false
    // a named placeholder cannot appear twice in one statement (throws HY093).
    return "
        AND (
            ({$userIdCol} IN (
                SELECT t.user_id FROM teachers t
                INNER JOIN teacher_branches tb ON tb.teacher_id = t.id
                WHERE " . branch_scope_in('tb.branch_id', $ids, $params, 'scope_branch_t') . "
            ))
            OR ({$userIdCol} IN (
                SELECT s.user_id FROM students s
                INNER JOIN student_branches sb ON sb.student_id = s.id
                WHERE " . branch_scope_in('sb.branch_id', $ids, $params, 'scope_branch_s') . "
            ))
        )
    ";
}

/**
 * ACTIVE students for an admin's student picker, narrowed to the current
 * user's branch. One place for the query so every picker (first invoice, sell
 * package, bill packages) scopes the same way.
 */
function picker_students(PDO $pdo): array
{
    $params = [];
    $stmt = $pdo->prepare("
        SELECT s.id, s.student_code, u.full_name
        FROM students s
        INNER JOIN users u ON s.user_id = u.id
        WHERE s.status = 'ACTIVE'
        " . branch_scope_student_sql('s.id', $params) . "
        ORDER BY u.full_name
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Page/endpoint guard: stops the request unless $studentId is at the user's branch. */
function require_student_branch_access(PDO $pdo, int $studentId): void
{
    if (student_in_branch_scope($pdo, $studentId)) {
        return;
    }

    audit_log(
        'BRANCH_SCOPE_DENIED',
        'SECURITY',
        'Branch admin attempted to access student ID ' . $studentId . ' from another branch'
    );
    render_error_page('That student is not based at your branch.', 403);
}

/**
 * Page/endpoint guard for one invoice line: stops the request unless the
 * student it belongs to is at the current user's branch. Scoped on the student
 * because a package invoice has no class, and so no branch, of its own.
 */
function require_payment_branch_access(PDO $pdo, int $paymentId): void
{
    if (!is_branch_scoped()) {
        return;
    }

    $stmt = $pdo->prepare("SELECT student_id FROM student_class_payments WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $paymentId]);
    $studentId = $stmt->fetchColumn();

    if ($studentId === false) {
        render_error_page('That invoice no longer exists.', 404);
    }

    require_student_branch_access($pdo, (int)$studentId);
}

/** Page/endpoint guard: stops the request unless $teacherId teaches at the user's branch. */
function require_teacher_branch_access(PDO $pdo, int $teacherId): void
{
    if (teacher_in_branch_scope($pdo, $teacherId)) {
        return;
    }

    audit_log(
        'BRANCH_SCOPE_DENIED',
        'SECURITY',
        'Branch admin attempted to access teacher ID ' . $teacherId . ' from another branch'
    );
    render_error_page('That teacher is not assigned to your branch.', 403);
}

/**
 * Branches the current user may pick from, for every branch <select> in the
 * admin portal. A branch admin gets only their own branch(es), so the
 * dropdown can neither read nor write another branch.
 */
function selectable_branches(PDO $pdo, bool $activeOnly = true): array
{
    $sql = "SELECT id, branch_code, branch_name FROM branches";
    $where = [];
    $params = [];

    if ($activeOnly) {
        $where[] = "status = 'ACTIVE'";
    }
    if (is_branch_scoped()) {
        $ids = current_branch_ids();
        if (!$ids) {
            return [];
        }
        $where[] = branch_scope_in('id', $ids, $params, 'scope_branch');
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY branch_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Adds users.branch_id — the single branch a BRANCH_ADMIN is pinned to. NULL
 * for every other role (they are either unscoped or scoped through
 * student_branches / teacher_branches instead). Idempotent.
 */
function ensure_user_branch_column(PDO $pdo): void
{
    // `users.role` is an ENUM — BRANCH_ADMIN has to be part of the type before
    // any account can hold it, or the INSERT is rejected. Guarded on the live
    // definition so this runs once and is a no-op thereafter.
    $roleType = (string)$pdo->query("
        SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'
    ")->fetchColumn();

    if ($roleType !== '' && strpos($roleType, 'BRANCH_ADMIN') === false) {
        $pdo->exec("
            ALTER TABLE users MODIFY COLUMN role
            ENUM('SUPER_ADMIN','ADMIN','BRANCH_ADMIN','TEACHER','STUDENT','PARENT') NOT NULL
        ");
    }

    $exists = (int)$pdo->query("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'branch_id'
    ")->fetchColumn();

    if ($exists === 0) {
        $pdo->exec("ALTER TABLE users ADD COLUMN branch_id INT NULL DEFAULT NULL AFTER role");
    }

    $idx = (int)$pdo->query("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_branch'
    ")->fetchColumn();

    if ($idx === 0) {
        $pdo->exec("ALTER TABLE users ADD INDEX idx_users_branch (branch_id)");
    }
}

/* =========================
   Student learner type (Adult / Kid)
========================= */

/**
 * Learner types as value => display label. A category the admin assigns — it
 * is deliberately NOT derived from date of birth, because the school groups
 * learners by programme/class, not legal age.
 */
function learner_type_options(): array
{
    return [
        'ADULT' => 'Adult',
        'KID'   => 'Kid',
    ];
}

/** Display label for a learner type, or the given fallback when unset/unknown. */
function learner_type_label(?string $type, string $fallback = 'Not set'): string
{
    return learner_type_options()[$type ?? ''] ?? $fallback;
}

/**
 * Normalises a posted learner type: a known value, or null for "not set".
 * Anything unrecognised becomes null rather than reaching the ENUM column.
 */
function learner_type_from_input($value): ?string
{
    $value = strtoupper(trim((string)$value));
    return array_key_exists($value, learner_type_options()) ? $value : null;
}

/**
 * Adds students.learner_type — ADULT / KID, NULL until an admin categorises
 * the student. Idempotent.
 */
function ensure_student_learner_type_column(PDO $pdo): void
{
    $exists = (int)$pdo->query("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'learner_type'
    ")->fetchColumn();

    if ($exists === 0) {
        $pdo->exec("
            ALTER TABLE students
            ADD COLUMN learner_type ENUM('ADULT','KID') NULL DEFAULT NULL AFTER student_code
        ");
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
   Packages, Levels & Credits (Phase 1 — setup)
   A programme has levels; each level is sold as monthly packages priced
   `price_per_class * class_count`. The class_count is also the number of
   credits a purchase grants (credit ledger arrives in Phase 2). Mirrors
   database/migrations/2026-06-19_packages_levels_credits.sql.
========================= */

/** Creates the programmes / levels / packages tables if missing. Idempotent. */
function ensure_packages_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS programmes (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            name          VARCHAR(120)  NOT NULL,
            audience      ENUM('ADULTS','CHILDREN','GENERAL') NOT NULL DEFAULT 'GENERAL',
            materials_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
            created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_programme_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS levels (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            programme_id INT          NOT NULL,
            name         VARCHAR(120) NOT NULL,
            sort_order   INT          NOT NULL DEFAULT 0,
            status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
            created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_level (programme_id, name),
            INDEX idx_levels_programme (programme_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Packages are GLOBAL — one shared price list for the shared
    // programmes/levels, not set per branch.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS packages (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            level_id         INT           NOT NULL,
            label            VARCHAR(120)  NOT NULL,
            class_count      INT           NOT NULL,
            price_per_class  DECIMAL(10,2) NOT NULL,
            monthly_price    DECIMAL(10,2) NOT NULL,
            requires_deposit TINYINT(1)    NOT NULL DEFAULT 1,
            status           ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
            created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_level_classcount (level_id, class_count),
            INDEX idx_packages_level (level_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Upgrade path: an earlier build scoped packages per branch (branch_id NOT
    // NULL, unique key included branch_id) — every branch had its own
    // identically-priced row per (level, class_count). Collapse to the
    // lowest id per group before dropping branch_id, repointing any
    // historical ledger/subscription/payment rows that reference a
    // duplicate first so past purchases still resolve to a package name.
    // Idempotent.
    $hasBranch = (int)$pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'packages' AND COLUMN_NAME = 'branch_id'
    ")->fetchColumn();

    if ($hasBranch > 0) {
        $pdo->exec("
            CREATE TEMPORARY TABLE _pkg_keep AS
            SELECT level_id, class_count, MIN(id) AS keep_id
            FROM packages
            GROUP BY level_id, class_count
        ");

        $existingTables = $pdo->query("
            SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME IN ('credit_ledger', 'student_subscriptions', 'student_class_payments')
        ")->fetchAll(PDO::FETCH_COLUMN);

        if (in_array('credit_ledger', $existingTables, true)) {
            $pdo->exec("
                UPDATE credit_ledger cl
                INNER JOIN packages p ON cl.package_id = p.id
                INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
                SET cl.package_id = k.keep_id
                WHERE p.id <> k.keep_id
            ");
        }
        if (in_array('student_subscriptions', $existingTables, true)) {
            $pdo->exec("
                UPDATE student_subscriptions ss
                INNER JOIN packages p ON ss.package_id = p.id
                INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
                SET ss.package_id = k.keep_id
                WHERE p.id <> k.keep_id
            ");
        }
        if (in_array('student_class_payments', $existingTables, true)) {
            $hasPkgCol = (int)$pdo->query("
                SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id'
            ")->fetchColumn();
            if ($hasPkgCol > 0) {
                $pdo->exec("
                    UPDATE student_class_payments scp
                    INNER JOIN packages p ON scp.package_id = p.id
                    INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
                    SET scp.package_id = k.keep_id
                    WHERE p.id <> k.keep_id
                ");
            }
        }

        $pdo->exec("
            DELETE p FROM packages p
            INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
            WHERE p.id <> k.keep_id
        ");
        $pdo->exec("DROP TEMPORARY TABLE _pkg_keep");

        $pdo->exec("
            ALTER TABLE packages
                DROP INDEX uniq_branch_level_classcount,
                DROP INDEX idx_packages_branch,
                DROP COLUMN branch_id,
                ADD UNIQUE KEY uniq_level_classcount (level_id, class_count)
        ");
    }
}

/** Programme audience values as value => display label. */
function programme_audience_options(): array
{
    return [
        'ADULTS'   => 'Adults',
        'CHILDREN' => 'Children',
        'GENERAL'  => 'General',
    ];
}

/* =========================
   Credits Engine (Phase 2)
   A student's balance for a level is SUM(credit_ledger.delta) — GLOBAL, not
   per branch: credits earned at any branch spend at any branch. Credits
   carry forward (never expire) and may go negative. PURCHASE grants come from
   a package's class_count; ATTENDANCE burns one credit. Mirrors
   database/migrations/2026-06-19_credits_engine.sql (superseded by
   2026-07-16_packages_credits_global.sql for the branch removal).
========================= */

/** Creates the credit_ledger / student_subscriptions tables. Idempotent. */
function ensure_credits_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS credit_ledger (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            student_id  INT          NOT NULL,
            level_id    INT          NOT NULL,
            delta       INT          NOT NULL,
            reason      ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND','CONVERSION') NOT NULL DEFAULT 'ADJUSTMENT',
            package_id  INT          NULL,
            source_type VARCHAR(40)  NOT NULL DEFAULT 'manual',
            source_id   INT          NULL,
            note        VARCHAR(255) NOT NULL DEFAULT '',
            created_by  INT          NULL,
            created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cl_balance (student_id, level_id),
            INDEX idx_cl_student (student_id),
            INDEX idx_cl_source  (source_type, source_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_subscriptions (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            student_id  INT          NOT NULL,
            package_id  INT          NOT NULL,
            level_id    INT          NOT NULL,
            period      CHAR(7)      NOT NULL,
            status      ENUM('ACTIVE','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
            created_by  INT          NULL,
            created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_student_level_period (student_id, level_id, period),
            INDEX idx_subs_student (student_id),
            INDEX idx_subs_package (package_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // One-time cleanup: a class no longer carries one fixed level — credits are
    // deducted from each STUDENT's own assigned level instead (see student_levels
    // / student_current_level()). Drop the now-unused column if an older deploy
    // still has it (it briefly existed there for Phase 4 credit deduction).
    $hasLevel = (int)$pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'level_id'
    ")->fetchColumn();
    if ($hasLevel > 0) {
        $pdo->exec("ALTER TABLE classes DROP INDEX idx_classes_level, DROP COLUMN level_id");
    }

    // Upgrade path: credit_ledger / student_subscriptions used to be scoped
    // per branch. Drop branch_id from both — the SUM(delta) balance query
    // automatically merges what were previously separate per-branch totals
    // for the same (student, level), since every historical ledger row is
    // preserved, just no longer partitioned by branch. Idempotent.
    $hasClBranch = (int)$pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'branch_id'
    ")->fetchColumn();
    if ($hasClBranch > 0) {
        $pdo->exec("
            ALTER TABLE credit_ledger
                DROP INDEX idx_cl_balance,
                DROP COLUMN branch_id,
                ADD INDEX idx_cl_balance (student_id, level_id)
        ");
    }

    $hasSubBranch = (int)$pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions' AND COLUMN_NAME = 'branch_id'
    ")->fetchColumn();
    if ($hasSubBranch > 0) {
        $pdo->exec("ALTER TABLE student_subscriptions DROP INDEX idx_subs_branch, DROP COLUMN branch_id");
    }

    // Widen the reason ENUM to include CONVERSION (level-promotion credit conversion —
    // see promote-level.php) if an older deploy doesn't have it yet. Without this, MySQL
    // silently coerces an out-of-range ENUM value to '' instead of erroring.
    $reasonType = $pdo->query("
        SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'reason'
    ")->fetchColumn();
    if ($reasonType !== false && stripos($reasonType, "'CONVERSION'") === false) {
        $pdo->exec("ALTER TABLE credit_ledger
            MODIFY reason ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND','CONVERSION') NOT NULL DEFAULT 'ADJUSTMENT'");
    }
}

/** Credit reason values as value => display label. */
function credit_reason_options(): array
{
    return [
        'PURCHASE'   => 'Purchase',
        'ATTENDANCE' => 'Attendance',
        'ADJUSTMENT' => 'Adjustment',
        'REFUND'     => 'Refund',
        'CONVERSION' => 'Conversion',
    ];
}

/**
 * Appends one movement to the credit ledger. $delta is signed (+grant, -spend).
 * $opts: package_id, source_type, source_id, note, created_by.
 */
function credit_record(PDO $pdo, int $studentId, int $levelId, int $delta, string $reason = 'ADJUSTMENT', array $opts = []): void
{
    $stmt = $pdo->prepare("
        INSERT INTO credit_ledger
            (student_id, level_id, delta, reason, package_id, source_type, source_id, note, created_by)
        VALUES
            (:student_id, :level_id, :delta, :reason, :package_id, :source_type, :source_id, :note, :created_by)
    ");
    $stmt->execute([
        'student_id'  => $studentId,
        'level_id'    => $levelId,
        'delta'       => $delta,
        'reason'      => array_key_exists($reason, credit_reason_options()) ? $reason : 'ADJUSTMENT',
        'package_id'  => $opts['package_id']  ?? null,
        'source_type' => $opts['source_type'] ?? 'manual',
        'source_id'   => $opts['source_id']   ?? null,
        'note'        => $opts['note']        ?? '',
        'created_by'  => $opts['created_by']  ?? ($_SESSION['user_id'] ?? null),
    ]);
}

/**
 * Grants a package's worth of credits (class_count) to a student as a PURCHASE.
 * Reads level/class_count from the package. Returns false if not found.
 */
function credit_grant_from_package(PDO $pdo, int $studentId, int $packageId, array $opts = []): bool
{
    $stmt = $pdo->prepare("SELECT level_id, class_count FROM packages WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $packageId]);
    $pkg = $stmt->fetch();
    if (!$pkg) {
        return false;
    }
    credit_record(
        $pdo,
        $studentId,
        (int)$pkg['level_id'],
        (int)$pkg['class_count'],
        'PURCHASE',
        array_merge(['package_id' => $packageId], $opts)
    );
    return true;
}

/** Current credit balance for a (student, level). Can be negative. Global — not per branch. */
function credit_balance(PDO $pdo, int $studentId, int $levelId): int
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(delta), 0)
        FROM credit_ledger
        WHERE student_id = :s AND level_id = :l
    ");
    $stmt->execute(['s' => $studentId, 'l' => $levelId]);
    return (int)$stmt->fetchColumn();
}

/**
 * The price-per-credit used to value a level's balance in RM — the lowest
 * active package price for that level, same convention as
 * credit_owed_from_balances(). Null if the level has no active package.
 */
function level_price_per_class(PDO $pdo, int $levelId, string $basis = 'MIN'): ?float
{
    $basis = strtoupper($basis) === 'MAX' ? 'MAX' : 'MIN';
    $stmt = $pdo->prepare("
        SELECT $basis(price_per_class) FROM packages
        WHERE level_id = :l AND status = 'ACTIVE'
    ");
    $stmt->execute(['l' => $levelId]);
    $price = $stmt->fetchColumn();
    return $price !== false && $price !== null ? (float)$price : null;
}

/**
 * Batched form of level_price_per_class() for every level at once: level_id => price.
 * $basis picks which of a level's own active package price tiers to use when it has
 * more than one — 'MIN' (default, the existing "lowest active package price" convention
 * used everywhere else) or 'MAX'.
 */
function level_prices_map(PDO $pdo, string $basis = 'MIN'): array
{
    $basis = strtoupper($basis) === 'MAX' ? 'MAX' : 'MIN';
    $map = [];
    foreach ($pdo->query("
        SELECT level_id, $basis(price_per_class) AS price
        FROM packages WHERE status = 'ACTIVE'
        GROUP BY level_id
    ") as $r) {
        $map[(int)$r['level_id']] = (float)$r['price'];
    }
    return $map;
}

/**
 * True when the current user may carry a student's credit balance over to the
 * new level while promoting them (see promote-level.php).
 *
 * Admins get this through the Packages & Credits module. A teacher gets it too:
 * they already decide the promotion itself, and the conversion can't create
 * value out of thin air — the credit COUNT moves 1:1 and any price gap is
 * invoiced by the server from prices it looks up itself. It still needs the
 * Packages & Credits feature to be on, plus the same module_attendance 'create'
 * permission that lets that teacher promote a level in the first place.
 *
 * This deliberately does NOT grant a teacher the Packages & Credits module —
 * they still can't top up, adjust or spend a balance anywhere else.
 */
function can_convert_credits_on_promotion(): bool
{
    if (can('edit', 'module_packages')) {
        return true;
    }

    return current_user_role() === ROLE_TEACHER
        && is_feature_enabled('module_packages')
        && can('create', 'module_attendance');
}

/** All non-zero-history credit balances for a student, with level/programme names. */
function credit_balances_for_student(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT cl.level_id,
               l.name AS level_name,
               p.name AS programme_name,
               SUM(cl.delta) AS balance
        FROM credit_ledger cl
        INNER JOIN levels     l ON cl.level_id  = l.id
        INNER JOIN programmes p ON l.programme_id = p.id
        WHERE cl.student_id = :s
        GROUP BY cl.level_id, l.name, p.name
        ORDER BY p.name, l.name
    ");
    $stmt->execute(['s' => $studentId]);
    return $stmt->fetchAll();
}

/* =========================
   Student Levels (pedagogical, assignable/promotable)
   A student's level is assigned directly (by admin or teacher) instead of
   inferred from billing, and is GLOBAL — the same level applies at every
   branch a student attends; it is not re-assigned per branch. One ACTIVE row
   per student; promoting ends the old row and inserts a new one, so the
   table doubles as a promotion history. This is the single source of truth
   for which level attendance credits deduct from — the branch that's
   credited still comes from the class session being attended (credits
   themselves stay branch-scoped, per the packages/credits billing model —
   see save_attendance_cell()/cell-save.php).
========================= */

/** Creates the student_levels table if missing, and drops the now-unused
 *  branch_id column from an older deploy (levels used to be per-branch). */
function ensure_student_levels_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_levels (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            student_id  INT          NOT NULL,
            level_id    INT          NOT NULL,
            status      ENUM('ACTIVE','ENDED') NOT NULL DEFAULT 'ACTIVE',
            started_at  DATE         NOT NULL,
            ended_at    DATE         NULL,
            note        VARCHAR(255) NOT NULL DEFAULT '',
            created_by  INT          NULL,
            created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sl_student (student_id),
            INDEX idx_sl_active  (student_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $hasBranch = (int)$pdo->query("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_levels' AND COLUMN_NAME = 'branch_id'
    ")->fetchColumn();
    if ($hasBranch > 0) {
        // A student may have picked up an ACTIVE row per branch under the old
        // model — collapse to one ACTIVE row per student (keep the most
        // recently started one; end the rest) before the column disappears,
        // so no student is left with two "current" levels.
        $dupes = $pdo->query("
            SELECT student_id FROM student_levels
            WHERE status = 'ACTIVE'
            GROUP BY student_id HAVING COUNT(*) > 1
        ")->fetchAll();
        $keepStmt = $pdo->prepare("
            SELECT id FROM student_levels
            WHERE student_id = :s AND status = 'ACTIVE'
            ORDER BY started_at DESC, id DESC LIMIT 1
        ");
        $endStmt = $pdo->prepare("
            UPDATE student_levels SET status = 'ENDED', ended_at = CURDATE()
            WHERE student_id = :s AND status = 'ACTIVE' AND id != :keep
        ");
        foreach ($dupes as $d) {
            $keepStmt->execute(['s' => $d['student_id']]);
            $keepId = $keepStmt->fetchColumn();
            if ($keepId) {
                $endStmt->execute(['s' => $d['student_id'], 'keep' => $keepId]);
            }
        }

        $pdo->exec("
            ALTER TABLE student_levels
                DROP INDEX idx_sl_branch,
                DROP INDEX idx_sl_active,
                DROP COLUMN branch_id,
                ADD INDEX idx_sl_active (student_id, status)
        ");
    }
}

/** A student's current assigned level, or null if unassigned. Global — not per branch. */
function student_current_level(PDO $pdo, int $studentId): ?array
{
    $stmt = $pdo->prepare("
        SELECT sl.level_id, l.name AS level_name, p.name AS programme_name, sl.started_at
        FROM student_levels sl
        INNER JOIN levels l ON sl.level_id = l.id
        INNER JOIN programmes p ON l.programme_id = p.id
        WHERE sl.student_id = :s AND sl.status = 'ACTIVE'
        LIMIT 1
    ");
    $stmt->execute(['s' => $studentId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Assigns (or promotes) a student's level. Ends the current ACTIVE row (if
 * any and different) and inserts a new ACTIVE row — this single operation
 * covers both first-time assignment and later promotions, so the table's
 * history reads as a promotion log. Applies everywhere the student attends —
 * there is no per-branch variant.
 */
function assign_student_level(PDO $pdo, int $studentId, int $levelId, ?int $userId = null, string $note = ''): void
{
    $current = student_current_level($pdo, $studentId);
    if ($current !== null && (int)$current['level_id'] === $levelId) {
        return; // already at this level — nothing to do
    }

    $pdo->prepare("
        UPDATE student_levels SET status = 'ENDED', ended_at = CURDATE()
        WHERE student_id = :s AND status = 'ACTIVE'
    ")->execute(['s' => $studentId]);

    $pdo->prepare("
        INSERT INTO student_levels (student_id, level_id, status, started_at, note, created_by)
        VALUES (:s, :l, 'ACTIVE', CURDATE(), :note, :by)
    ")->execute([
        's'    => $studentId,
        'l'    => $levelId,
        'note' => $note,
        'by'   => $userId,
    ]);
}

/** Full level assignment/promotion history for a student. */
function student_level_history(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT sl.level_id, sl.status, sl.started_at, sl.ended_at, sl.note,
               l.name AS level_name, p.name AS programme_name,
               u.full_name AS assigned_by
        FROM student_levels sl
        INNER JOIN levels     l ON sl.level_id  = l.id
        INNER JOIN programmes p ON l.programme_id = p.id
        LEFT  JOIN users      u ON sl.created_by = u.id
        WHERE sl.student_id = :s
        ORDER BY sl.id DESC
    ");
    $stmt->execute(['s' => $studentId]);
    return $stmt->fetchAll();
}

/**
 * Values a student's negative credit balances as money owed, using the lowest
 * active package price-per-class per level. Single source of truth for
 * both the admin Student Credits page and the student dashboard, so the two can
 * never disagree. Negative balances in buckets with no active package price can't
 * be valued and are returned separately (count of unvalued credits).
 *
 * @param array $balances rows from credit_balances_for_student()
 * @return array{owed: float, unpriced: int, price_by_bucket: array<string,float>, owed_by_bucket: array<string,float>}
 */
function credit_owed_from_balances(PDO $pdo, array $balances): array
{
    $priceByBucket = level_prices_map($pdo);

    $owed = 0.0;
    $unpriced = 0;
    $owedByBucket = []; // level_id => owed RM (priced negative buckets only)
    foreach ($balances as $bal) {
        $b = (int)$bal['balance'];
        if ($b < 0) {
            $bkey = (int)$bal['level_id'];
            if (isset($priceByBucket[$bkey])) {
                $rowOwed = (-$b) * $priceByBucket[$bkey];
                $owed += $rowOwed;
                $owedByBucket[$bkey] = $rowOwed;
            } else {
                $unpriced += (-$b);
            }
        }
    }

    return [
        'owed'           => $owed,
        'unpriced'       => $unpriced,
        'price_by_bucket' => $priceByBucket,
        'owed_by_bucket' => $owedByBucket,
    ];
}

/**
 * Per-student money owed for negative credit balances, valued per level at
 * that level's lowest active package price. Only students who owe on at
 * least one level appear. Shared by the Student Credits page and the billing page
 * so the figures can never disagree. Estimate at today's prices; a level with
 * no active package is counted as `unpriced` (excluded from RM).
 *
 * @return array<int, array{credits:int, owed:float, unpriced:int}> keyed by student_id
 */
function credit_owed_by_student(PDO $pdo): array
{
    $out = [];
    $sql = "
        SELECT t.student_id,
               SUM(-t.bucket_balance)                            AS owed_credits,
               SUM(-t.bucket_balance * COALESCE(t.price, 0))     AS owed_rm,
               SUM(CASE WHEN t.price IS NULL THEN 1 ELSE 0 END)  AS unpriced_buckets
        FROM (
            SELECT cl.student_id, cl.level_id,
                   SUM(cl.delta) AS bucket_balance,
                   pkp.price_per_class AS price
            FROM credit_ledger cl
            LEFT JOIN (
                SELECT level_id, MIN(price_per_class) AS price_per_class
                FROM packages
                WHERE status = 'ACTIVE'
                GROUP BY level_id
            ) pkp ON pkp.level_id = cl.level_id
            GROUP BY cl.student_id, cl.level_id
            HAVING bucket_balance < 0
        ) t
        GROUP BY t.student_id
    ";
    foreach ($pdo->query($sql) as $r) {
        $out[(int)$r['student_id']] = [
            'credits'  => (int)$r['owed_credits'],
            'owed'     => (float)$r['owed_rm'],
            'unpriced' => (int)$r['unpriced_buckets'],
        ];
    }
    return $out;
}

/* =========================
   Package billing (Phase 3)
   Package invoices reuse `student_class_payments` with class_id NULL and a
   package_id/level_id set. Paying a package invoice in full grants the
   package's credits (see modules/admin/billing/record-payment.php). Packages
   and credits are global, not branch-scoped — see billing_item_joins().
========================= */

/**
 * Widens `student_class_payments` to carry package invoices: adds
 * package_id / subscription_id / level_id and makes class_id NULLable.
 * Idempotent and portable.
 */
function ensure_package_billing_columns(PDO $pdo): void
{
    // billing_item_joins() always LEFT JOINs fee_catalog (for fee_category) —
    // make sure the table exists wherever billing columns are ensured, even on
    // pages that never otherwise touch the fee catalogue.
    ensure_fee_catalog_schema($pdo);

    $cols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $add = [];
    if (!in_array('package_id', $cols, true))      $add[] = "ADD COLUMN package_id INT NULL AFTER class_id";
    if (!in_array('subscription_id', $cols, true)) $add[] = "ADD COLUMN subscription_id INT NULL AFTER package_id";
    if (!in_array('level_id', $cols, true))        $add[] = "ADD COLUMN level_id INT NULL AFTER subscription_id";
    if ($add) {
        $pdo->exec("ALTER TABLE student_class_payments " . implode(', ', $add)
            . ", ADD INDEX idx_scp_package (package_id), ADD INDEX idx_scp_level (level_id)");
    }

    // Free-text label for one-time fees (registration / materials / deposit / exam)
    // that have neither a class nor a package. Added separately so it back-fills onto
    // installs that ran the Phase 3 version before the fee catalogue existed.
    if (!in_array('item_label', $cols, true)) {
        $pdo->exec("ALTER TABLE student_class_payments ADD COLUMN item_label VARCHAR(160) NULL AFTER level_id");
    }

    // Points a one-time fee line back at the fee_catalog row that created it, so
    // its category (e.g. DEPOSIT) can be told apart from other one-time fees
    // without string-matching item_label. Used by the deposit tracker.
    if (!in_array('fee_catalog_id', $cols, true)) {
        $pdo->exec("ALTER TABLE student_class_payments
            ADD COLUMN fee_catalog_id INT NULL AFTER item_label,
            ADD INDEX idx_scp_fee_catalog (fee_catalog_id)");
    }

    // Allow class_id to be NULL — package invoices are not tied to a class.
    $classIdNullable = $pdo->query("
        SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'class_id'
    ")->fetchColumn();
    if ($classIdNullable === 'NO') {
        $pdo->exec("ALTER TABLE student_class_payments MODIFY class_id INT NULL");
    }

    // Upgrade path: package invoices used to stamp a branch_id (denormalized
    // from the package, which was branch-scoped at the time). Packages are
    // global now, so drop it — the class's own branch_id (for legacy
    // class-billed rows) is still available via billing_item_joins(). Idempotent.
    if (in_array('branch_id', $cols, true)) {
        $pdo->exec("ALTER TABLE student_class_payments DROP COLUMN branch_id");
    }
}

/**
 * Human label for what a billing row charges for: the class name (legacy class
 * billing) or the package/level (package billing). Expects the package columns
 * to be aliased as package_label / bill_programme_name / bill_level_name /
 * bill_branch_name when present.
 */
function billing_item_label(array $row): string
{
    if (!empty($row['class_name'])) {
        return $row['class_name'];
    }

    // A level-billed line with no package (e.g. a custom "Other" credits sale)
    // describes itself in item_label, so show that in the package's place.
    $parts = array_filter([
        $row['bill_programme_name'] ?? '',
        $row['bill_level_name'] ?? '',
        ($row['package_label'] ?? '') !== '' && $row['package_label'] !== null
            ? $row['package_label']
            : ($row['item_label'] ?? ''),
    ], static fn($v) => $v !== '' && $v !== null);

    $label = implode(' · ', $parts);
    if ($label !== '' && !empty($row['bill_branch_name'])) {
        $label .= ' (' . $row['bill_branch_name'] . ')';
    }

    // One-time fees (registration / materials / deposit / exam) carry a free-text label.
    if ($label === '' && !empty($row['item_label'])) {
        return $row['item_label'];
    }

    return $label !== '' ? $label : '—';
}

/**
 * SQL fragment: the LEFT JOINs that attach class / package / level / programme /
 * branch context to a `student_class_payments scp` query. Packages/levels are
 * global (no branch), so the branch only ever comes from the class — a
 * package-only invoice has no branch to show, which is correct. Pair with
 * billing_item_columns(). Aliases: c, pk, lv, pr, b.
 */
function billing_item_joins(): string
{
    return "
        LEFT JOIN classes    c    ON scp.class_id   = c.id
        LEFT JOIN packages   pk   ON scp.package_id = pk.id
        LEFT JOIN levels     lv   ON scp.level_id   = lv.id
        LEFT JOIN programmes pr   ON lv.programme_id = pr.id
        LEFT JOIN branches   b    ON b.id = c.branch_id
        LEFT JOIN fee_catalog fcat ON scp.fee_catalog_id = fcat.id
    ";
}

/**
 * SQL fragment: the SELECT columns billing_item_label() needs (plus class/branch
 * display fields). Use with billing_item_joins(). No surrounding commas — the
 * caller puts a comma before it (after its own last column) and FROM after it.
 */
function billing_item_columns(): string
{
    return "
        c.class_code,
        c.class_name,
        b.branch_name,
        pk.label AS package_label,
        pr.name  AS bill_programme_name,
        lv.name  AS bill_level_name,
        b.branch_name AS bill_branch_name,
        fcat.category AS fee_category
    ";
}

/**
 * Loads one billing row with full student + item context (class / package / level /
 * branch), ready for billing_item_label(). Pass $studentId to scope to a single
 * student (student portal). Returns the row array, or false if not found.
 */
function fetch_billing_payment(PDO $pdo, int $id, ?int $studentId = null)
{
    $sql = "
        SELECT
            scp.*,
            s.student_code,
            u.full_name AS student_name,
            u.email,
            u.mobile_number,
            " . billing_item_columns() . "
        FROM student_class_payments scp
        INNER JOIN students s ON scp.student_id = s.id
        INNER JOIN users    u ON s.user_id      = u.id
        " . billing_item_joins() . "
        WHERE scp.id = :id
    ";
    $params = ['id' => $id];
    if ($studentId !== null) {
        $sql .= " AND scp.student_id = :sid";
        $params['sid'] = $studentId;
    }
    $sql .= " LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch();
}

/* =========================
   One-time fee catalogue (Phase 4)
   Reusable one-time charges (registration, per-level materials, deposit, HSK exam
   fees). Charged to a student as a ONE_TIME student_class_payments row with an
   item_label. Mirrors database/migrations/2026-06-19_fee_catalog.sql.
========================= */

/** Fee categories as value => display label. */
function fee_category_options(): array
{
    return [
        'REGISTRATION' => 'Registration',
        'MATERIALS'    => 'Materials',
        'DEPOSIT'      => 'Deposit (refundable)',
        'EXAM'         => 'Exam (HSK / HSKK)',
        'OTHER'        => 'Other',
    ];
}

/** Creates the fee_catalog table if missing. Idempotent. */
function ensure_fee_catalog_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS fee_catalog (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            name       VARCHAR(120)  NOT NULL,
            category   ENUM('REGISTRATION','MATERIALS','DEPOSIT','EXAM','OTHER') NOT NULL DEFAULT 'OTHER',
            amount     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            refundable TINYINT(1)    NOT NULL DEFAULT 0,
            status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
            created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_fee_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/* =========================
   Refundable deposits
   Tracks the held/returned lifecycle of a deposit charge. A deposit is charged
   as an ordinary ONE_TIME student_class_payments line (fee_catalog_id pointing
   at a DEPOSIT-category fee) — once that line is fully PAID, deposit_charge()
   records it here as HELD. Two entry points feed this: Record Package Sale
   (pays instantly) and New Student Invoice's existing deposit fee (paid later
   via Record Payment or a proof approval). See sell-package.php,
   record-payment.php, proof-review.php.
========================= */

/** Creates the student_deposits table if missing. Idempotent. */
function ensure_deposits_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS student_deposits (
            id                        INT AUTO_INCREMENT PRIMARY KEY,
            student_id                INT           NOT NULL,
            student_class_payment_id  INT           NULL,
            amount                    DECIMAL(10,2) NOT NULL,
            status                    ENUM('HELD','RETURNED') NOT NULL DEFAULT 'HELD',
            collected_at              DATETIME      NOT NULL,
            returned_at               DATETIME      NULL,
            returned_amount           DECIMAL(10,2) NULL,
            returned_method           VARCHAR(30)   NULL,
            note                      VARCHAR(255)  NOT NULL DEFAULT '',
            created_by                INT           NULL,
            returned_by               INT           NULL,
            created_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            updated_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_sd_payment (student_class_payment_id),
            INDEX idx_sd_student (student_id),
            INDEX idx_sd_status  (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Active fee_catalog rows in the DEPOSIT category, for charge-time pickers. */
function deposit_fee_catalog_options(PDO $pdo): array
{
    return $pdo->query("
        SELECT id, name, amount
        FROM fee_catalog
        WHERE category = 'DEPOSIT' AND status = 'ACTIVE'
        ORDER BY name
    ")->fetchAll();
}

/**
 * Records a deposit as HELD, linked to the invoice line that charged it.
 * Guarded by student_deposits.uniq_sd_payment — calling this twice for the
 * same $paymentId throws a PDOException (duplicate key) instead of double-
 * charging; callers that might re-run (e.g. a re-submitted payment) should
 * catch it. Returns the new student_deposits id.
 */
function deposit_charge(PDO $pdo, int $studentId, int $paymentId, float $amount, string $collectedAt, ?int $createdBy = null): int
{
    $stmt = $pdo->prepare("
        INSERT INTO student_deposits
            (student_id, student_class_payment_id, amount, status, collected_at, created_by)
        VALUES
            (:student_id, :payment_id, :amount, 'HELD', :collected_at, :created_by)
    ");
    $stmt->execute([
        'student_id'   => $studentId,
        'payment_id'   => $paymentId,
        'amount'       => $amount,
        'collected_at' => $collectedAt,
        'created_by'   => $createdBy ?? ($_SESSION['user_id'] ?? null),
    ]);
    return (int)$pdo->lastInsertId();
}

/**
 * Marks a HELD deposit as RETURNED, and records the refund as a negative
 * payment_transactions row against the invoice line that originally charged
 * it — so it shows up in that invoice's "Payment Transactions" history
 * (billing/view.php) and the global Transactions list (billing/transactions.php)
 * alongside the original charge, net zero. The invoice's own amount_paid /
 * payment_status are left untouched (it accurately records that the deposit
 * WAS collected; the refund is a separate, later ledger entry).
 * Returns false (no-op) if the deposit doesn't exist or was already
 * returned, guarding against double-return.
 */
function deposit_return(PDO $pdo, int $depositId, float $returnedAmount, string $method, string $note, int $returnedBy): bool
{
    $depStmt = $pdo->prepare("
        SELECT student_class_payment_id FROM student_deposits
        WHERE id = :id AND status = 'HELD' LIMIT 1
    ");
    $depStmt->execute(['id' => $depositId]);
    $deposit = $depStmt->fetch();
    if (!$deposit) {
        return false;
    }

    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare("
            UPDATE student_deposits
            SET status = 'RETURNED',
                returned_at = :returned_at,
                returned_amount = :returned_amount,
                returned_method = :method,
                note = :note,
                returned_by = :returned_by
            WHERE id = :id AND status = 'HELD'
        ");
        $stmt->execute([
            'returned_at'     => app_today('Y-m-d H:i:s'),
            'returned_amount' => $returnedAmount,
            'method'          => $method,
            'note'            => $note,
            'returned_by'     => $returnedBy,
            'id'              => $depositId,
        ]);

        if ($stmt->rowCount() === 0) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            return false;
        }

        if (!empty($deposit['student_class_payment_id'])) {
            $pdo->prepare("
                INSERT INTO payment_transactions
                    (student_class_payment_id, payment_date, amount, payment_method, reference_no, remarks)
                VALUES
                    (:payment_id, :payment_date, :amount, :method, '', :remarks)
            ")->execute([
                'payment_id'   => $deposit['student_class_payment_id'],
                'payment_date' => app_today('Y-m-d H:i:s'),
                'amount'       => -$returnedAmount,
                'method'       => $method,
                'remarks'      => 'Deposit returned to student' . ($note !== '' ? ' — ' . $note : ''),
            ]);
        }

        if ($ownTransaction) {
            $pdo->commit();
        }
        return true;
    } catch (PDOException $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** All deposits (held + returned) for a student, newest first — for the profile page. */
function student_deposits_for_student(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT sd.*, scp.item_label
        FROM student_deposits sd
        LEFT JOIN student_class_payments scp ON sd.student_class_payment_id = scp.id
        WHERE sd.student_id = :student_id
        ORDER BY sd.collected_at DESC, sd.id DESC
    ");
    $stmt->execute(['student_id' => $studentId]);
    return $stmt->fetchAll();
}

/** Count + total of a student's currently-HELD deposits. */
function student_deposit_held_summary(PDO $pdo, int $studentId): array
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
        FROM student_deposits
        WHERE student_id = :student_id AND status = 'HELD'
    ");
    $stmt->execute(['student_id' => $studentId]);
    $row = $stmt->fetch();
    return ['count' => (int)$row['n'], 'total' => (float)$row['total']];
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

    // Only use the image if the file actually exists on disk — otherwise a stale
    // DB record would render a broken (404) image. Fall back to initials instead.
    if ($url && $filename !== null && is_file(avatar_fs_dir() . '/' . $filename)) {
        return '<img src="' . e($url) . '" alt="' . e($fullName) . '" class="' . e($cls) . '">';
    }

    return '<div class="' . e($cls) . ' avatar-placeholder">' . e(user_initials($fullName)) . '</div>';
}

/* =========================
   Teacher intro video
   A self-introduction video on the teacher's profile. Hybrid storage: either an
   external embed link (YouTube / Vimeo) OR a file uploaded to disk. Only one is
   set at a time. Gated by the `feature_teacher_videos` flag (Release Control)
   and the teacher's own `is_public` consent.
========================= */

function ensure_teacher_video_columns(PDO $pdo): void
{
    $cols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $add = [];
    if (!in_array('intro_video_url', $cols, true))  $add[] = "ADD COLUMN intro_video_url VARCHAR(500) NULL";
    if (!in_array('intro_video_file', $cols, true)) $add[] = "ADD COLUMN intro_video_file VARCHAR(255) NULL";
    if ($add) {
        $pdo->exec("ALTER TABLE teachers " . implode(', ', $add));
    }
}

/** Adds the optional city/state address columns to `users` if missing. Idempotent. */
function ensure_user_address_columns(PDO $pdo): void
{
    $cols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $add = [];
    if (!in_array('city', $cols, true))  $add[] = "ADD COLUMN city VARCHAR(100) NULL AFTER address4";
    if (!in_array('state', $cols, true)) $add[] = "ADD COLUMN state VARCHAR(100) NULL AFTER city";
    if ($add) {
        $pdo->exec("ALTER TABLE users " . implode(', ', $add));
    }
}

/** Adds the optional city/state address columns to `branches` if missing. Idempotent. */
function ensure_branch_address_columns(PDO $pdo): void
{
    $cols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $add = [];
    if (!in_array('city', $cols, true))  $add[] = "ADD COLUMN city VARCHAR(100) NULL AFTER address4";
    if (!in_array('state', $cols, true)) $add[] = "ADD COLUMN state VARCHAR(100) NULL AFTER city";
    if ($add) {
        $pdo->exec("ALTER TABLE branches " . implode(', ', $add));
    }
}

/** Absolute filesystem path to the teacher intro-video upload directory. */
function teacher_video_fs_dir(): string
{
    return dirname(__DIR__) . '/uploads/teacher_videos';
}

/** Public URL for an uploaded intro video, or null. */
function teacher_video_url(?string $filename): ?string
{
    if (empty($filename)) {
        return null;
    }
    return BASE_URL . '/uploads/teacher_videos/' . rawurlencode($filename);
}

/** Accepted upload MIME types => file extension. */
function teacher_video_allowed_types(): array
{
    return [
        'video/mp4'  => 'mp4',
        'video/webm' => 'webm',
    ];
}

/**
 * Parses a YouTube or Vimeo watch/share URL into a canonical, privacy-friendly
 * embed URL. Returns null for anything not recognised — this whitelist is what
 * keeps arbitrary <iframe> sources (and the XSS they bring) out of the page.
 */
function teacher_video_embed_src(?string $url): ?string
{
    $url = trim((string)$url);
    if ($url === '') {
        return null;
    }

    // YouTube: youtu.be/ID, youtube.com/watch?v=ID, /embed/ID, /shorts/ID
    if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
        return 'https://www.youtube-nocookie.com/embed/' . $m[1];
    }

    // Vimeo: vimeo.com/ID or player.vimeo.com/video/ID
    if (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $url, $m)) {
        return 'https://player.vimeo.com/video/' . $m[1];
    }

    return null;
}

/** True if the URL is a YouTube/Vimeo link we can embed. */
function teacher_video_url_is_valid(?string $url): bool
{
    return teacher_video_embed_src($url) !== null;
}

/**
 * Validates and moves an uploaded intro-video file. Returns the stored filename,
 * or throws RuntimeException. Mirrors save_payment_proof_upload().
 */
function save_teacher_video_upload(array $file, int $teacherId): string
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        $msgs = [
            UPLOAD_ERR_INI_SIZE  => 'Video exceeds the server upload limit. Use the link option for large videos.',
            UPLOAD_ERR_FORM_SIZE => 'Video exceeds the form size limit.',
            UPLOAD_ERR_NO_FILE   => 'No file was uploaded.',
            UPLOAD_ERR_PARTIAL   => 'File was only partially uploaded.',
        ];
        throw new RuntimeException($msgs[$file['error']] ?? 'Upload failed.');
    }

    $maxBytes = 50 * 1024 * 1024; // 50 MB (still bounded by PHP upload_max_filesize)
    if ($file['size'] > $maxBytes) {
        throw new RuntimeException('Video is too large. Maximum size is 50 MB — use the link option for longer videos.');
    }

    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);
    $allowed  = teacher_video_allowed_types();

    if (!isset($allowed[$mimeType])) {
        throw new RuntimeException('Only MP4 and WebM video files are accepted.');
    }

    $ext      = $allowed[$mimeType];
    $filename = 'teacher_' . $teacherId . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    $destDir  = teacher_video_fs_dir();

    if (!is_dir($destDir) && !mkdir($destDir, 0755, true)) {
        throw new RuntimeException('Could not create upload directory.');
    }

    if (!move_uploaded_file($file['tmp_name'], $destDir . '/' . $filename)) {
        throw new RuntimeException('Could not save uploaded file.');
    }

    return $filename;
}

/** Deletes an uploaded intro-video file from disk (no-op if absent). */
function delete_teacher_video_file(?string $filename): void
{
    if (empty($filename)) {
        return;
    }
    $path = teacher_video_fs_dir() . '/' . basename($filename);
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * Renders the intro video: an embedded iframe for a link, a <video> tag for an
 * uploaded file, or '' when neither is set.
 */
function render_teacher_video(?string $url, ?string $file): string
{
    $embed = teacher_video_embed_src($url);
    if ($embed) {
        return '<div class="video-embed" style="position:relative;padding-bottom:56.25%;height:0;overflow:hidden;border-radius:8px;">'
            . '<iframe src="' . e($embed) . '" style="position:absolute;top:0;left:0;width:100%;height:100%;border:0;" '
            . 'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" '
            . 'allowfullscreen loading="lazy"></iframe></div>';
    }

    $src = teacher_video_url($file);
    if ($src) {
        return '<video controls preload="metadata" style="width:100%;max-height:420px;border-radius:8px;background:#000;">'
            . '<source src="' . e($src) . '">Your browser does not support the video tag.</video>';
    }

    return '';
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
            student_id INT      NOT NULL,
            class_id   INT      NOT NULL,
            start_date DATETIME NOT NULL,
            end_date   DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_seh_student (student_id),
            INDEX idx_seh_class (class_id),
            INDEX idx_seh_open (student_id, class_id, end_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Self-heal older installs where join/leave were DATE (day only). We now store the
    // precise moment a student joins/leaves, so widen the columns once — guarded by an
    // information_schema check so the ALTER runs only when still DATE (never every load).
    $sehType = $pdo->query("
        SELECT DATA_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME   = 'student_enrollment_history'
          AND COLUMN_NAME  = 'start_date'
    ")->fetchColumn();
    if ($sehType !== false && strtolower((string)$sehType) === 'date') {
        $pdo->exec("
            ALTER TABLE student_enrollment_history
                MODIFY start_date DATETIME NOT NULL,
                MODIFY end_date   DATETIME NULL
        ");
    }

    // Backfill: open a period for any current enrollment missing an open history row.
    // Idempotent — re-running inserts nothing once history exists.
    //
    // MUST stay scoped to ACTIVE students. A deactivated student keeps their roster rows
    // (student_classes) but their open span is deliberately CLOSED on deactivation. Without
    // this guard the backfill would re-open a span from their original enrollment_date on the
    // next page load — retroactively covering the inactive/unenrolled period, so attendance
    // for that gap wrongly becomes markable again once they return. Only reactivation
    // (open_enrollment_period) should reopen a period, and it starts from the return date.
    $pdo->exec("
        INSERT INTO student_enrollment_history (student_id, class_id, start_date, end_date)
        SELECT sc.student_id, sc.class_id, COALESCE(s.enrollment_date, NOW()), NULL
        FROM student_classes sc
        INNER JOIN students s ON sc.student_id = s.id
        WHERE s.status = 'ACTIVE'
          AND NOT EXISTS (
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
        'start' => $startDate ?: date('Y-m-d H:i:s'),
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
        'end' => $endDate ?: date('Y-m-d H:i:s'),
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

/**
 * Booked students who were never marked for a session occurrence that has
 * already occurred.
 *
 * The attendance table stores ONLY what was marked (unmarked = no row), so a
 * record-keeping gap is invisible on its own. This rebuilds the "expected"
 * attendance grid from each active class's weekly schedule and run period,
 * expands every session into its real calendar dates, then for each date keeps
 * the students who had a BOOKED seat for that exact (class_session_id, date)
 * occurrence — a booking is already date-specific (drop-in, not a standing
 * roster span), so no separate "still enrolled" check is needed. "Not held"
 * (cancelled / holiday) dates are skipped, and only sessions on or before today
 * are considered (a future session can't be "missing").
 *
 * Scheduled replacement / makeup classes ARE covered too: each runs on its own
 * one-off date and may use a DIFFERENT time than the weekly session, so the
 * returned row carries the replacement's own date and start/end time (never the
 * original session's time). A makeup's attendance is stored against the original
 * session id on the replacement date, which is the key checked here. (The original
 * cancelled date is skipped by the "not held" rule, so there's no double count.)
 *
 * The Branch filter is honoured; there is no status filter (a gap has no status).
 *
 * @return array<int,array{session_date:string,student_id:int,student_code:string,
 *   full_name:string,class_id:int,class_code:string,class_name:string,
 *   branch_id:int,branch_name:string,class_session_id:int,day_of_week:string,
 *   start_time:string,end_time:string,is_replacement:bool}> newest gaps first.
 */
function get_missing_attendance(PDO $pdo, string $startDate, string $endDate, ?int $branchId = null): array
{
    ensure_class_session_bookings_table($pdo);
    ensure_class_session_cancellations_table($pdo);
    ensure_class_session_replacements_table($pdo);

    // A session can only be "missing" once it has actually taken place.
    $cutoff = min($endDate, app_today());
    if ($startDate > $cutoff) {
        return [];
    }

    $dayMap = [
        'MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4,
        'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7,
    ];
    $dayName = array_flip($dayMap); // 1 => 'MONDAY', … (for labelling replacement dates)

    // 1. Weekly sessions of active classes whose run period overlaps the window.
    $sessSql = "
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_code, c.class_name, c.start_date, c.end_date,
               b.id AS branch_id, b.branch_name
        FROM class_sessions cs
        INNER JOIN classes  c ON cs.class_id  = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
          AND (c.start_date IS NULL OR c.start_date <= :cutoff)
          AND (c.end_date   IS NULL OR c.end_date   >= :start_date)
    ";
    $sessParams = ['cutoff' => $cutoff, 'start_date' => $startDate];
    if ($branchId !== null) {
        $sessSql .= " AND b.id = :branch_id ";
        $sessParams['branch_id'] = $branchId;
    }
    $sessStmt = $pdo->prepare($sessSql);
    $sessStmt->execute($sessParams);
    $sessions = $sessStmt->fetchAll();

    // 2. Scheduled replacement / makeup classes landing inside the window. These run
    //    on a one-off date with their OWN time; attendance is stored against the
    //    original session id on the replacement date.
    $replSql = "
        SELECT r.original_class_session_id AS class_session_id,
               r.replacement_date, r.start_time, r.end_time,
               c.id AS class_id, c.class_code, c.class_name,
               b.id AS branch_id, b.branch_name
        FROM class_session_replacements r
        INNER JOIN classes  c ON r.class_id   = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE c.status = 'ACTIVE'
          AND r.replacement_date BETWEEN :start_date AND :cutoff
    ";
    $replParams = ['start_date' => $startDate, 'cutoff' => $cutoff];
    if ($branchId !== null) {
        $replSql .= " AND b.id = :branch_id ";
        $replParams['branch_id'] = $branchId;
    }
    $replStmt = $pdo->prepare($replSql);
    $replStmt->execute($replParams);
    $replacements = $replStmt->fetchAll();

    if (!$sessions && !$replacements) {
        return [];
    }

    // BOOKED seats for every session referenced by either pass, in the window —
    // a booking is already date-specific (drop-in, not a standing roster span),
    // so no separate "was enrolled on this date" check is needed anymore.
    $sessionIdSet = [];
    foreach ($sessions as $s)     { $sessionIdSet[(int)$s['class_session_id']] = true; }
    foreach ($replacements as $r) { $sessionIdSet[(int)$r['class_session_id']] = true; }
    $sessionIds = array_keys($sessionIdSet);
    $sidParamNames = [];
    $sidParams = [];
    foreach ($sessionIds as $i => $sid) {
        $name = "sid$i";
        $sidParamNames[] = ":$name";
        $sidParams[$name] = $sid;
    }
    $sidInClause = implode(',', $sidParamNames);

    // 3. Bookings for those sessions within the window.
    $bookStmt = $pdo->prepare("
        SELECT b.class_session_id, b.session_date, b.student_id, s.student_code, u.full_name
        FROM class_session_bookings b
        INNER JOIN students s ON b.student_id = s.id
        INNER JOIN users    u ON s.user_id    = u.id
        WHERE b.class_session_id IN ($sidInClause)
          AND b.session_date BETWEEN :start_date AND :cutoff
          AND b.status = 'BOOKED'
    ");
    $bookStmt->execute(array_merge($sidParams, ['start_date' => $startDate, 'cutoff' => $cutoff]));
    $bookedByKey = [];
    foreach ($bookStmt->fetchAll() as $b) {
        $bookedByKey[$b['class_session_id'] . '|' . $b['session_date']][] = $b;
    }

    // 4. "Not held" dates, keyed sessionId|date.
    $cancelStmt = $pdo->prepare("
        SELECT class_session_id, session_date
        FROM class_session_cancellations
        WHERE session_date BETWEEN :start_date AND :cutoff
    ");
    $cancelStmt->execute(['start_date' => $startDate, 'cutoff' => $cutoff]);
    $cancelled = [];
    foreach ($cancelStmt->fetchAll() as $c) {
        $cancelled[$c['class_session_id'] . '|' . $c['session_date']] = true;
    }

    // 5. Attendance rows that DO exist, keyed studentId|sessionId|date. A makeup's
    //    attendance lives on the original session id, so this covers both passes.
    $attStmt = $pdo->prepare("
        SELECT student_id, class_session_id, attendance_date
        FROM attendance
        WHERE attendance_date BETWEEN :start_date AND :cutoff
    ");
    $attStmt->execute(['start_date' => $startDate, 'cutoff' => $cutoff]);
    $marked = [];
    foreach ($attStmt->fetchAll() as $a) {
        $marked[$a['student_id'] . '|' . $a['class_session_id'] . '|' . $a['attendance_date']] = true;
    }

    // 6. Collect the gaps. $addGap records a (student, session, date) once, skipping
    //    any that already have an attendance row.
    $missing = [];
    $seen    = [];
    $addGap = static function (array $row) use (&$missing, &$seen, $marked): void {
        $key = $row['student_id'] . '|' . $row['class_session_id'] . '|' . $row['session_date'];
        if (isset($seen[$key]) || !empty($marked[$key])) {
            return;
        }
        $seen[$key] = true;
        $missing[]  = $row;
    };

    // 6a. Weekly grid — walk each session's real calendar dates.
    $oneDay = new DateInterval('P1D');
    foreach ($sessions as $sess) {
        $targetDow = $dayMap[$sess['day_of_week']] ?? null;
        if ($targetDow === null) {
            continue;
        }

        // Scan window = report range ∩ class run period ∩ today.
        $from = $startDate;
        if (!empty($sess['start_date']) && $sess['start_date'] > $from) {
            $from = $sess['start_date'];
        }
        $to = $cutoff;
        if (!empty($sess['end_date']) && $sess['end_date'] < $to) {
            $to = $sess['end_date'];
        }
        if ($from > $to) {
            continue;
        }

        $sid    = $sess['class_session_id'];
        $cursor = new DateTime($from);
        $stop   = new DateTime($to);
        while ($cursor <= $stop) {
            if ((int)$cursor->format('N') === $targetDow) {
                $date = $cursor->format('Y-m-d');
                if (empty($cancelled[$sid . '|' . $date])) {
                    // A booking is already date-specific (drop-in, not a standing
                    // roster span), so every booked student on this exact date is a gap.
                    foreach ($bookedByKey[$sid . '|' . $date] ?? [] as $b) {
                        $addGap([
                            'session_date'     => $date,
                            'student_id'       => (int)$b['student_id'],
                            'student_code'     => $b['student_code'],
                            'full_name'        => $b['full_name'],
                            'class_id'         => (int)$sess['class_id'],
                            'class_code'       => $sess['class_code'],
                            'class_name'       => $sess['class_name'],
                            'branch_id'        => (int)$sess['branch_id'],
                            'branch_name'      => $sess['branch_name'],
                            'class_session_id' => (int)$sid,
                            'day_of_week'      => $sess['day_of_week'],
                            'start_time'       => $sess['start_time'],
                            'end_time'         => $sess['end_time'],
                            'is_replacement'   => false,
                        ]);
                    }
                }
            }
            $cursor->add($oneDay);
        }
    }

    // 6b. Replacement / makeup classes — one-off date, the replacement's OWN time
    //     (never the original session's), attendance keyed to the original session id.
    foreach ($replacements as $repl) {
        $date = $repl['replacement_date'];
        $sid  = (int)$repl['class_session_id'];
        foreach ($bookedByKey[$sid . '|' . $date] ?? [] as $b) {
            $addGap([
                'session_date'     => $date,
                'student_id'       => (int)$b['student_id'],
                'student_code'     => $b['student_code'],
                'full_name'        => $b['full_name'],
                'class_id'         => (int)$repl['class_id'],
                'class_code'       => $repl['class_code'],
                'class_name'       => $repl['class_name'],
                'branch_id'        => (int)$repl['branch_id'],
                'branch_name'      => $repl['branch_name'],
                'class_session_id' => $sid,
                'day_of_week'      => $dayName[(int)(new DateTime($date))->format('N')] ?? '',
                'start_time'       => $repl['start_time'], // replacement's own time
                'end_time'         => $repl['end_time'],
                'is_replacement'   => true,
            ]);
        }
    }

    // Newest gaps first, then branch / class / student for stable grouping.
    usort($missing, static function ($a, $b) {
        return ($b['session_date'] <=> $a['session_date'])
            ?: ($a['branch_name'] <=> $b['branch_name'])
            ?: ($a['class_name']  <=> $b['class_name'])
            ?: ($a['full_name']   <=> $b['full_name']);
    });

    return $missing;
}

/* =========================
   Per-occurrence teacher assignment
   Classes no longer have one fixed teacher — any teacher eligible for the
   class's branch (teacher_branches) may teach a given occurrence. This table
   freezes who actually taught a (class_session_id, session_date) occurrence;
   attendance.teacher_id is a denormalized cache of it, stamped at write time.
========================= */

function ensure_class_session_teacher_assignments_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    // Co-teaching: one row per (occurrence, teacher). Several teachers may teach
    // the same class date, up to max_teachers_per_class().
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_session_teacher_assignments (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT      NOT NULL,
            session_date     DATE     NOT NULL,
            teacher_id       INT      NOT NULL,
            created_by       INT      NULL,
            created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_session_date_teacher (class_session_id, session_date, teacher_id),
            INDEX idx_csta_teacher (teacher_id),
            INDEX idx_csta_date (session_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Older installs: the unique key allowed only ONE teacher per occurrence.
    // Add the new key first so (class_session_id, ...) stays indexed, then drop
    // the old one. Mirrors database/migrations/2026-12-07_co_teaching.sql.
    $keys = $pdo->query("
        SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_session_teacher_assignments'
    ")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('uniq_session_date_teacher', $keys, true)) {
        $pdo->exec("ALTER TABLE class_session_teacher_assignments ADD UNIQUE KEY uniq_session_date_teacher (class_session_id, session_date, teacher_id)");
    }
    if (in_array('uniq_session_teacher_date', $keys, true)) {
        $pdo->exec("ALTER TABLE class_session_teacher_assignments DROP INDEX uniq_session_teacher_date");
    }
}

/* =========================
   App settings (key → value)
   Small values set by the office on Settings → Teaching rules. Not on/off
   switches — those live in feature_flags.
========================= */

function ensure_app_settings_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,
            setting_value VARCHAR(500) NOT NULL DEFAULT '',
            updated_by    INT          NULL,
            updated_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** A setting's value, or $default when it was never saved. Cached per request. */
function get_app_setting(PDO $pdo, string $key, ?string $default = null): ?string
{
    static $cache = null;
    if ($key === '__reset__') {
        $cache = null;
        return null;
    }
    if ($cache === null) {
        ensure_app_settings_table($pdo);
        $cache = [];
        foreach ($pdo->query("SELECT setting_key, setting_value FROM app_settings")->fetchAll() as $r) {
            $cache[$r['setting_key']] = (string)$r['setting_value'];
        }
    }
    return $cache[$key] ?? $default;
}

function set_app_setting(PDO $pdo, string $key, string $value): void
{
    ensure_app_settings_table($pdo);
    $pdo->prepare("
        INSERT INTO app_settings (setting_key, setting_value, updated_by) VALUES (:k, :v, :u)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)
    ")->execute(['k' => $key, 'v' => $value, 'u' => $_SESSION['user_id'] ?? null]);
    get_app_setting($pdo, '__reset__');
}

/** Most teachers who may teach one in-person class date together (1–10, default 5). */
function max_teachers_per_class(PDO $pdo): int
{
    $n = (int)get_app_setting($pdo, 'max_teachers_per_class', '5');
    return max(1, min(10, $n));
}

/**
 * How many teachers one occurrence of this class session may have. Online
 * classes are run by the one teacher who owns them, so their limit is 1.
 */
function session_teacher_limit(PDO $pdo, int $classSessionId): int
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(c.is_online, 0) FROM class_sessions cs
        INNER JOIN classes c ON c.id = cs.class_id WHERE cs.id = :s LIMIT 1
    ");
    $stmt->execute(['s' => $classSessionId]);
    return (int)$stmt->fetchColumn() === 1 ? 1 : max_teachers_per_class($pdo);
}

/**
 * Creates the append-only teaching-history log. class_session_teacher_assignments
 * only ever holds the CURRENT assignment (upserted on takeover, deleted on
 * release), so it can't answer "who actually taught this session over time" —
 * this table is the durable record for that, used for reporting (e.g. hours
 * taught per teacher). Never updated or deleted, only inserted into.
 */
function ensure_class_session_teacher_log_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_session_teacher_log (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT      NOT NULL,
            session_date     DATE     NOT NULL,
            teacher_id       INT      NOT NULL,
            action           ENUM('ASSIGNED','RELEASED') NOT NULL,
            created_by       INT      NULL,
            created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cstl_teacher (teacher_id),
            INDEX idx_cstl_session (class_session_id, session_date),
            INDEX idx_cstl_date (session_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Appends one row to the teaching-history log. */
function log_session_teacher_change(PDO $pdo, int $classSessionId, string $date, int $teacherId, string $action, ?int $createdBy = null): void
{
    $pdo->prepare("
        INSERT INTO class_session_teacher_log (class_session_id, session_date, teacher_id, action, created_by)
        VALUES (:sid, :d, :tid, :action, :cb)
    ")->execute([
        'sid'    => $classSessionId,
        'd'      => $date,
        'tid'    => $teacherId,
        'action' => $action,
        'cb'     => $createdBy ?? ($_SESSION['user_id'] ?? null),
    ]);
}

/**
 * A teacher's teaching history within a date range, for reporting — joined
 * to class/session details. Reads class_session_teacher_log, so it reflects
 * every takeover, not just the current assignment.
 */
function teaching_log_for_teacher(PDO $pdo, int $teacherId, string $startDate, string $endDate): array
{
    $stmt = $pdo->prepare("
        SELECT cstl.session_date, cstl.action, cstl.created_at,
               c.id AS class_id, c.class_name, c.class_code,
               b.branch_name, cs.start_time, cs.end_time
        FROM class_session_teacher_log cstl
        INNER JOIN class_sessions cs ON cstl.class_session_id = cs.id
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cstl.teacher_id = :tid AND cstl.session_date BETWEEN :start AND :end
        ORDER BY cstl.session_date DESC, cstl.created_at DESC
    ");
    $stmt->execute(['tid' => $teacherId, 'start' => $startDate, 'end' => $endDate]);
    return $stmt->fetchAll();
}

/**
 * Every teacher down to teach a session occurrence, in the order they joined
 * (co-teaching: a class date may have several). [] when nobody is set yet.
 * Each row: teacher_id (int), full_name.
 */
function get_session_teachers(PDO $pdo, int $classSessionId, string $date): array
{
    $stmt = $pdo->prepare("
        SELECT csta.teacher_id, u.full_name
        FROM class_session_teacher_assignments csta
        INNER JOIN teachers t ON csta.teacher_id = t.id
        INNER JOIN users    u ON t.user_id = u.id
        WHERE csta.class_session_id = :sid AND csta.session_date = :d
        ORDER BY csta.created_at, csta.id
    ");
    $stmt->execute(['sid' => $classSessionId, 'd' => $date]);
    return array_map(static fn($r) => ['teacher_id' => (int)$r['teacher_id'], 'full_name' => $r['full_name']], $stmt->fetchAll());
}

/** True when $teacherId is one of the teachers of this occurrence. */
function session_has_teacher(array $teachers, int $teacherId): bool
{
    foreach ($teachers as $t) {
        if ((int)$t['teacher_id'] === $teacherId) {
            return true;
        }
    }
    return false;
}

/** "Amy, Ben and Chen" from a get_session_teachers() list. */
function session_teacher_names(array $teachers): string
{
    $names = array_map(static fn($t) => (string)$t['full_name'], $teachers);
    if (count($names) <= 1) {
        return $names[0] ?? '';
    }
    $last = array_pop($names);
    return implode(', ', $names) . ' and ' . $last;
}

/**
 * Adds a teacher to a session occurrence (co-teaching) and logs it for
 * reporting. Already on it → nothing changes. Does NOT check the per-class
 * limit: callers check session_teacher_limit() first, so the office can still
 * decide. Returns true when a teacher was added.
 */
function add_session_teacher(PDO $pdo, int $classSessionId, string $date, int $teacherId, ?int $createdBy = null): bool
{
    $stmt = $pdo->prepare("
        INSERT IGNORE INTO class_session_teacher_assignments (class_session_id, session_date, teacher_id, created_by)
        VALUES (:sid, :d, :tid, :cb)
    ");
    $stmt->execute([
        'sid' => $classSessionId,
        'd'   => $date,
        'tid' => $teacherId,
        'cb'  => $createdBy ?? ($_SESSION['user_id'] ?? null),
    ]);
    if ($stmt->rowCount() > 0) {
        log_session_teacher_change($pdo, $classSessionId, $date, $teacherId, 'ASSIGNED', $createdBy);
        return true;
    }
    return false;
}

/**
 * Swaps one teacher of an occurrence for another ("another teacher covered"):
 * only $fromTeacherId leaves; any co-teachers stay. If $toTeacherId is already
 * teaching it, $fromTeacherId just leaves.
 */
function replace_session_teacher(PDO $pdo, int $classSessionId, string $date, int $fromTeacherId, int $toTeacherId): void
{
    clear_session_teacher($pdo, $classSessionId, $date, $fromTeacherId);
    add_session_teacher($pdo, $classSessionId, $date, $toTeacherId);
}

/**
 * Releases a teacher's own claim on a session occurrence — only removes the
 * assignment row if it currently belongs to $teacherId (a teacher can give up
 * their own claim, not someone else's; an admin releasing on a teacher's
 * behalf should pass that teacher's id). Historical attendance already marked
 * for that date is untouched — this only clears who's currently down to teach
 * it, so someone else can freely take it over. Returns true if a row was
 * actually cleared. The release is still logged either way it was reached —
 * see class_session_teacher_log — so a teacher's earlier stint on this
 * session isn't lost from reporting.
 */
function clear_session_teacher(PDO $pdo, int $classSessionId, string $date, int $teacherId, ?int $releasedBy = null): bool
{
    $stmt = $pdo->prepare("
        DELETE FROM class_session_teacher_assignments
        WHERE class_session_id = :sid AND session_date = :d AND teacher_id = :tid
    ");
    $stmt->execute(['sid' => $classSessionId, 'd' => $date, 'tid' => $teacherId]);
    $cleared = $stmt->rowCount() > 0;
    if ($cleared) {
        log_session_teacher_change($pdo, $classSessionId, $date, $teacherId, 'RELEASED', $releasedBy);
    }
    return $cleared;
}

/** True if $teacherId may teach/mark classes at $branchId. Replaces the old classes.teacher_id === self check. */
function teacher_can_teach_branch(PDO $pdo, int $teacherId, int $branchId): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM teacher_branches WHERE teacher_id = :t AND branch_id = :b LIMIT 1");
    $stmt->execute(['t' => $teacherId, 'b' => $branchId]);
    return (bool)$stmt->fetchColumn();
}

/**
 * Teacher assignments for a set of session ids within a date range, batched into
 * one query — keyed "class_session_id|session_date" so a caller rendering many
 * rows (e.g. a dashboard) doesn't run one query per row. Each key holds a LIST
 * of teachers (co-teaching), in the order they joined.
 */
function get_session_teachers_for_range(PDO $pdo, array $sessionIds, string $startDate, string $endDate): array
{
    if (empty($sessionIds)) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $stmt = $pdo->prepare("
        SELECT csta.class_session_id, csta.session_date, csta.teacher_id, u.full_name,
               t.is_public, ua.filename AS avatar_file
        FROM class_session_teacher_assignments csta
        INNER JOIN teachers t ON csta.teacher_id = t.id
        INNER JOIN users    u ON t.user_id = u.id
        LEFT JOIN user_avatars ua ON ua.user_id = u.id
        WHERE csta.class_session_id IN ($ph)
          AND csta.session_date BETWEEN ? AND ?
        ORDER BY csta.created_at, csta.id
    ");
    $stmt->execute(array_merge($sessionIds, [$startDate, $endDate]));
    $map = [];
    foreach ($stmt->fetchAll() as $r) {
        $map[$r['class_session_id'] . '|' . $r['session_date']][] = [
            'teacher_id'  => (int)$r['teacher_id'],
            'full_name'   => $r['full_name'],
            'is_public'   => (bool)$r['is_public'],
            'avatar_file' => $r['avatar_file'],
        ];
    }
    return $map;
}

/**
 * Every ACTIVE teacher with their assigned branch names concatenated, for the
 * class "default teacher" picker on the create/edit forms — not branch-scoped
 * since the branch is picked in the same form. branch_ids is a comma-separated
 * list alongside branches (same order not guaranteed to align 1:1 since both
 * are independently DISTINCT-concatenated) for callers that need to filter
 * teachers by branch client-side (e.g. an occurrence-assign picker).
 */
function active_teachers_with_branches(PDO $pdo): array
{
    // Branch admin: only teachers assigned to their own branch are offerable —
    // the branch picked in the same form can only ever be theirs anyway.
    $params = [];
    $scope = is_branch_scoped()
        ? " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE 1 = 1"
            . branch_scope_sql('branch_id', $params) . ") "
        : '';

    $stmt = $pdo->prepare("
        SELECT t.id, u.full_name,
               GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
               GROUP_CONCAT(DISTINCT tb.branch_id SEPARATOR ',') AS branch_ids
        FROM teachers t
        INNER JOIN users u ON t.user_id = u.id
        LEFT  JOIN teacher_branches tb ON t.id = tb.teacher_id
        LEFT  JOIN branches b ON tb.branch_id = b.id
        WHERE t.status = 'ACTIVE'
        {$scope}
        GROUP BY t.id, u.full_name
        ORDER BY u.full_name
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Active teachers eligible to teach at $branchId, for the "who taught this?" picker. */
function teachers_for_branch(PDO $pdo, int $branchId): array
{
    $stmt = $pdo->prepare("
        SELECT t.id, u.full_name
        FROM teacher_branches tb
        INNER JOIN teachers t ON tb.teacher_id = t.id
        INNER JOIN users    u ON t.user_id = u.id
        WHERE tb.branch_id = :b AND t.status = 'ACTIVE'
        ORDER BY u.full_name
    ");
    $stmt->execute(['b' => $branchId]);
    return $stmt->fetchAll();
}

/**
 * Adds the app-managed `attendance` columns if they don't exist yet: teacher_id
 * (denormalized cache of the occurrence's assigned teacher) and level_id (the
 * level actually charged for that student's row). `attendance` has no baseline
 * CREATE TABLE in this repo (legacy table), so this follows the same
 * information_schema-check idiom as ensure_online_class_columns(). Idempotent.
 */
function ensure_attendance_flex_columns(PDO $pdo): void
{
    $existing = $pdo->query("
        SELECT LOWER(COLUMN_NAME)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
    ")->fetchAll(PDO::FETCH_COLUMN);

    $wanted = [
        'teacher_id' => "ADD COLUMN teacher_id INT NULL, ADD INDEX idx_att_teacher (teacher_id)",
        'level_id'   => "ADD COLUMN level_id INT NULL, ADD INDEX idx_att_level (level_id)",
    ];

    $clauses = [];
    foreach ($wanted as $col => $clause) {
        if (!in_array($col, $existing, true)) {
            $clauses[] = $clause;
        }
    }

    if (!empty($clauses)) {
        $pdo->exec("ALTER TABLE attendance " . implode(', ', $clauses));
    }
}

/* =========================
   Drop-in per-date booking
   Students are no longer locked into a standing weekly roster — they book a
   seat for a specific (class_session_id, session_date) occurrence, subject to
   capacity and a per-date (not per-week) schedule conflict check. A booking
   does not require any pre-existing student_classes roster row: credits
   already belong to the student (not a class), so any active student may book
   any active, non-cancelled occurrence. Attendance for a date is only takeable
   for students booked on that exact date (see get_class_session_register()).
========================= */

function ensure_class_session_bookings_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS class_session_bookings (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT      NOT NULL,
            session_date     DATE     NOT NULL,
            student_id       INT      NOT NULL,
            status           ENUM('BOOKED','CANCELLED') NOT NULL DEFAULT 'BOOKED',
            booked_by        INT      NULL,
            created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_session_date_student (class_session_id, session_date, student_id),
            INDEX idx_csb_student (student_id),
            INDEX idx_csb_date (session_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Number of BOOKED seats for one occurrence. */
function session_date_booking_count(PDO $pdo, int $classSessionId, string $date): int
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM class_session_bookings
        WHERE class_session_id = :sid AND session_date = :d AND status = 'BOOKED'
    ");
    $stmt->execute(['sid' => $classSessionId, 'd' => $date]);
    return (int)$stmt->fetchColumn();
}

/**
 * Does $studentId already have a BOOKED seat on $date whose time range overlaps
 * $classSessionId's? A per-DATE conflict check — replaces class_schedule_conflict()'s
 * per-WEEK check, which doesn't apply once attendance isn't a standing weekly
 * commitment. Returns a human-readable clash message, or '' if none.
 */
function session_date_conflict(PDO $pdo, int $studentId, string $date, int $classSessionId): string
{
    $targetStmt = $pdo->prepare("SELECT start_time, end_time FROM class_sessions WHERE id = :id LIMIT 1");
    $targetStmt->execute(['id' => $classSessionId]);
    $target = $targetStmt->fetch();
    if (!$target) {
        return '';
    }

    $stmt = $pdo->prepare("
        SELECT cs.start_time, cs.end_time, c.class_name
        FROM class_session_bookings b
        INNER JOIN class_sessions cs ON b.class_session_id = cs.id
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE b.student_id = :s AND b.session_date = :d AND b.status = 'BOOKED'
          AND b.class_session_id != :sid
    ");
    $stmt->execute(['s' => $studentId, 'd' => $date, 'sid' => $classSessionId]);

    foreach ($stmt->fetchAll() as $o) {
        if ($target['start_time'] < $o['end_time'] && $target['end_time'] > $o['start_time']) {
            return 'Clashes with ' . $o['class_name'] . ' on the same date ('
                . substr($o['start_time'], 0, 5) . '-' . substr($o['end_time'], 0, 5) . ').';
        }
    }
    return '';
}

/**
 * Books $studentId a seat at one session occurrence (class_session_id + date).
 * Validates the session is ACTIVE and not cancelled for that date, capacity
 * (classes.capacity, the same nullable column already used for online classes —
 * now applied uniformly), and the per-date conflict check above. Returns ''
 * on success, or a human-readable error.
 */
function book_class_session_date(PDO $pdo, int $studentId, int $classSessionId, string $date, ?int $bookedBy = null): string
{
    ensure_class_session_bookings_table($pdo);
    ensure_class_session_cancellations_table($pdo);

    $stmt = $pdo->prepare("
        SELECT cs.id, cs.day_of_week, c.status, c.capacity, c.start_date, c.end_date
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid AND cs.status = 'ACTIVE'
        LIMIT 1
    ");
    $stmt->execute(['sid' => $classSessionId]);
    $session = $stmt->fetch();
    if (!$session || $session['status'] !== 'ACTIVE') {
        return 'That class session is not available.';
    }

    // Only a date the class really runs on: its weekday, inside its dates.
    $ts = strtotime($date);
    if ($ts === false || date('Y-m-d', $ts) !== $date
        || strtoupper(date('l', $ts)) !== strtoupper((string)$session['day_of_week'])
        || (!empty($session['start_date']) && $date < $session['start_date'])
        || (!empty($session['end_date']) && $date > $session['end_date'])) {
        return 'This class does not run on that date.';
    }

    $cancelStmt = $pdo->prepare("
        SELECT 1 FROM class_session_cancellations
        WHERE class_session_id = :sid AND session_date = :d LIMIT 1
    ");
    $cancelStmt->execute(['sid' => $classSessionId, 'd' => $date]);
    if ($cancelStmt->fetchColumn()) {
        return 'This session is not held on that date.';
    }

    $dupStmt = $pdo->prepare("
        SELECT 1 FROM class_session_bookings
        WHERE class_session_id = :sid AND session_date = :d AND student_id = :s AND status = 'BOOKED'
        LIMIT 1
    ");
    $dupStmt->execute(['sid' => $classSessionId, 'd' => $date, 's' => $studentId]);
    if ($dupStmt->fetchColumn()) {
        return 'Already booked for that date.';
    }

    if ($session['capacity'] !== null && session_date_booking_count($pdo, $classSessionId, $date) >= (int)$session['capacity']) {
        return 'That session is already full for that date.';
    }

    $conflict = session_date_conflict($pdo, $studentId, $date, $classSessionId);
    if ($conflict !== '') {
        return $conflict;
    }

    $pdo->prepare("
        INSERT INTO class_session_bookings (class_session_id, session_date, student_id, status, booked_by)
        VALUES (:sid, :d, :s, 'BOOKED', :bb)
        ON DUPLICATE KEY UPDATE status = 'BOOKED', booked_by = VALUES(booked_by)
    ")->execute([
        'sid' => $classSessionId,
        'd'   => $date,
        's'   => $studentId,
        'bb'  => $bookedBy,
    ]);

    return '';
}

/**
 * Removes a student from one session occurrence, for this exact
 * (class_session_id, date) only, not any other date. Any attendance already
 * recorded for that date is left untouched (the report's "no booking" flag
 * will surface the mismatch if that matters later).
 *
 * A walk-in (non-enrolled) student has an explicit BOOKED row, so removal
 * flips it to CANCELLED. An enrolled student (student_classes) is present by
 * default with no row at all, so removal INSERTs a CANCELLED override row for
 * just that date — their class enrollment itself is untouched, and they're
 * still shown (and takeable) on every other date.
 *
 * Returns true if a booking was actually cancelled, false if there was
 * nothing to cancel (not enrolled, not booked, or already removed for this date).
 */
function cancel_class_session_booking(PDO $pdo, int $classSessionId, string $date, int $studentId): bool
{
    ensure_class_session_bookings_table($pdo);

    $classStmt = $pdo->prepare("SELECT class_id FROM class_sessions WHERE id = :sid LIMIT 1");
    $classStmt->execute(['sid' => $classSessionId]);
    $classId = (int)($classStmt->fetchColumn() ?: 0);

    $enrolledStmt = $pdo->prepare("SELECT 1 FROM student_classes WHERE student_id = :s AND class_id = :c LIMIT 1");
    $enrolledStmt->execute(['s' => $studentId, 'c' => $classId]);
    $isEnrolled = (bool)$enrolledStmt->fetchColumn();

    $existingStmt = $pdo->prepare("
        SELECT status FROM class_session_bookings
        WHERE class_session_id = :sid AND session_date = :d AND student_id = :s
        LIMIT 1
    ");
    $existingStmt->execute(['sid' => $classSessionId, 'd' => $date, 's' => $studentId]);
    $existingStatus = $existingStmt->fetchColumn();

    if ($existingStatus === 'CANCELLED' || (!$isEnrolled && $existingStatus !== 'BOOKED')) {
        return false;
    }

    $pdo->prepare("
        INSERT INTO class_session_bookings (class_session_id, session_date, student_id, status)
        VALUES (:sid, :d, :s, 'CANCELLED')
        ON DUPLICATE KEY UPDATE status = 'CANCELLED'
    ")->execute(['sid' => $classSessionId, 'd' => $date, 's' => $studentId]);

    return true;
}

/**
 * Builds a "class register" matrix for ONE weekly session over a date range:
 * students (rows) × session dates (columns), each cell carrying the recorded
 * attendance status (or null = unmarked). Columns are the session's real calendar
 * dates in range, plus any date that actually has an attendance row or a scheduled
 * makeup (so nothing recorded is ever hidden), capped at today. Each column is
 * flagged "not held" (cancelled) and/or replacement — a replacement carries its
 * OWN time — and every cell knows whether the student had a BOOKED seat for that
 * exact date (drop-in booking, not a standing weekly roster), so a genuine
 * unmarked gap is distinguishable from "didn't book that date".
 *
 * @return array{
 *   students: array<int,array{id:int,full_name:string,student_code:string,status:string}>,
 *   dates: array<int,array{date:string,is_cancelled:bool,cancel_reason:?string,is_replacement:bool,start_time:?string,end_time:?string}>,
 *   cells: array<int,array<string,array{status:string,remarks:string}>>,
 *   enrolled: array<int,array<string,bool>>
 * }
 */
function get_class_session_register(PDO $pdo, int $classSessionId, string $startDate, string $endDate, bool $capToday = true, bool $boundToPeriod = true): array
{
    ensure_class_session_bookings_table($pdo);
    ensure_class_session_cancellations_table($pdo);
    ensure_class_session_replacements_table($pdo);

    $empty = ['students' => [], 'dates' => [], 'cells' => [], 'enrolled' => []];

    $sessStmt = $pdo->prepare("
        SELECT cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.start_date, c.end_date
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid
        LIMIT 1
    ");
    $sessStmt->execute(['sid' => $classSessionId]);
    $sess = $sessStmt->fetch();
    if (!$sess) {
        return $empty;
    }

    // By default a session can't be "missing/markable" in the future, so columns cap
    // at today; taking screens pass $capToday=false to show upcoming sessions too.
    $cap     = $capToday ? min($endDate, app_today()) : $endDate;
    $classId = (int)$sess['class_id'];

    $dayMap = [
        'MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4,
        'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7,
    ];
    $targetDow = $dayMap[$sess['day_of_week']] ?? null;

    // Columns: regular weekday occurrences within range (optionally clamped to the
    // class period and to today).
    $colSet = [];
    if ($targetDow !== null) {
        $from = $startDate;
        if ($boundToPeriod && !empty($sess['start_date']) && $sess['start_date'] > $from) $from = $sess['start_date'];
        $to = $cap;
        if ($boundToPeriod && !empty($sess['end_date']) && $sess['end_date'] < $to) $to = $sess['end_date'];
        if ($from <= $to) {
            $cursor = new DateTime($from);
            $stop   = new DateTime($to);
            $oneDay = new DateInterval('P1D');
            while ($cursor <= $stop) {
                if ((int)$cursor->format('N') === $targetDow) {
                    $colSet[$cursor->format('Y-m-d')] = true;
                }
                $cursor->add($oneDay);
            }
        }
    }

    // "Not held" dates for this session.
    $cancelStmt = $pdo->prepare("
        SELECT session_date, reason
        FROM class_session_cancellations
        WHERE class_session_id = :sid AND session_date BETWEEN :s AND :e
    ");
    $cancelStmt->execute(['sid' => $classSessionId, 's' => $startDate, 'e' => $cap]);
    $cancelMap = [];
    foreach ($cancelStmt->fetchAll() as $r) {
        $cancelMap[$r['session_date']] = $r['reason'];
    }

    // Replacement / makeup dates (attendance for these is stored on this session id).
    $replStmt = $pdo->prepare("
        SELECT replacement_date, start_time, end_time
        FROM class_session_replacements
        WHERE original_class_session_id = :sid AND replacement_date BETWEEN :s AND :e
    ");
    $replStmt->execute(['sid' => $classSessionId, 's' => $startDate, 'e' => $cap]);
    $replMap = [];
    foreach ($replStmt->fetchAll() as $r) {
        $replMap[$r['replacement_date']] = $r;
        $colSet[$r['replacement_date']] = true;
    }

    // Recorded attendance for this session.
    $attStmt = $pdo->prepare("
        SELECT student_id, attendance_date, status, remarks
        FROM attendance
        WHERE class_session_id = :sid AND attendance_date BETWEEN :s AND :e
    ");
    $attStmt->execute(['sid' => $classSessionId, 's' => $startDate, 'e' => $cap]);
    $cells = [];
    $withAtt = [];
    foreach ($attStmt->fetchAll() as $r) {
        $cells[(int)$r['student_id']][$r['attendance_date']] = [
            'status'  => $r['status'],
            'remarks' => (string)$r['remarks'],
        ];
        $colSet[$r['attendance_date']] = true;
        $withAtt[(int)$r['student_id']] = true;
    }

    // Sorted, annotated columns.
    $colDates = array_keys($colSet);
    sort($colDates);
    $dates = [];
    foreach ($colDates as $d) {
        $dates[] = [
            'date'           => $d,
            'is_cancelled'   => isset($cancelMap[$d]),
            'cancel_reason'  => $cancelMap[$d] ?? null,
            'is_replacement' => isset($replMap[$d]),
            'start_time'     => $replMap[$d]['start_time'] ?? $sess['start_time'],
            'end_time'       => $replMap[$d]['end_time'] ?? $sess['end_time'],
        ];
    }

    // Per-date overrides for this occurrence: an explicit BOOKED row is a walk-in
    // add (a non-enrolled student sat in for one date), an explicit CANCELLED row
    // is an enrolled student pulled out of one date only. Enrolled students with
    // no row at all are implicitly present (see $enrolledSet below).
    $bookStmt = $pdo->prepare("
        SELECT b.student_id, b.session_date, b.status, s.student_code, s.status AS student_status, u.full_name
        FROM class_session_bookings b
        INNER JOIN students s ON b.student_id = s.id
        INNER JOIN users    u ON s.user_id    = u.id
        WHERE b.class_session_id = :sid AND b.session_date BETWEEN :s AND :e
    ");
    $bookStmt->execute(['sid' => $classSessionId, 's' => $startDate, 'e' => $cap]);
    $bookedMap    = [];
    $cancelledMap = [];
    $meta         = [];
    foreach ($bookStmt->fetchAll() as $r) {
        $sid = (int)$r['student_id'];
        if ($r['status'] === 'BOOKED') {
            $bookedMap[$sid][$r['session_date']] = true;
        } else {
            $cancelledMap[$sid][$r['session_date']] = true;
        }
        $meta[$sid] = ['full_name' => $r['full_name'], 'student_code' => $r['student_code'], 'status' => $r['student_status']];
    }

    // Students enrolled in the class (student_classes) are shown by default on
    // every date, unless overridden off for that date via $cancelledMap above.
    $enrollStmt = $pdo->prepare("
        SELECT s.id, s.student_code, s.status, u.full_name
        FROM student_classes sc
        INNER JOIN students s ON sc.student_id = s.id
        INNER JOIN users    u ON s.user_id    = u.id
        WHERE sc.class_id = :class_id
    ");
    $enrollStmt->execute(['class_id' => $classId]);
    $enrolledSet = [];
    foreach ($enrollStmt->fetchAll() as $r) {
        $sid = (int)$r['id'];
        $enrolledSet[$sid] = true;
        if (!isset($meta[$sid])) {
            $meta[$sid] = ['full_name' => $r['full_name'], 'student_code' => $r['student_code'], 'status' => $r['status']];
        }
    }

    // Pull in anyone with attendance but no booking row and no enrollment (data
    // safety — e.g. a walk-in booking removed after attendance was already taken).
    $orphans = array_diff(array_keys($withAtt), array_keys($meta));
    if ($orphans) {
        $ph = implode(',', array_fill(0, count($orphans), '?'));
        $oStmt = $pdo->prepare("
            SELECT s.id, s.student_code, s.status, u.full_name
            FROM students s INNER JOIN users u ON s.user_id = u.id
            WHERE s.id IN ($ph)
        ");
        $oStmt->execute(array_values($orphans));
        foreach ($oStmt->fetchAll() as $r) {
            $meta[(int)$r['id']] = ['full_name' => $r['full_name'], 'student_code' => $r['student_code'], 'status' => $r['status']];
        }
    }

    $colDateList = array_column($dates, 'date');

    // Enrolled students always get a row (they're on the class roster). A
    // non-enrolled (walk-in) student only gets a row if booked for some shown
    // date, or has attendance in range.
    $students = [];
    $enrolled = [];
    foreach ($meta as $sid => $m) {
        $isEnrolledMember = isset($enrolledSet[$sid]);
        $rowBooked = [];
        $overlaps  = false;
        foreach ($colDateList as $d) {
            $on = $isEnrolledMember
                ? !isset($cancelledMap[$sid][$d])
                : isset($bookedMap[$sid][$d]);
            $rowBooked[$d] = $on;
            $overlaps = $overlaps || $on;
        }
        if (!$isEnrolledMember && !$overlaps && empty($withAtt[$sid]) && !empty($colDateList)) {
            continue;
        }
        $students[] = [
            'id'                 => $sid,
            'full_name'          => $m['full_name'],
            'student_code'       => $m['student_code'],
            'status'             => $m['status'],
            'is_enrolled_member' => $isEnrolledMember,
            // May be marked now only if their account is active (matches cell-save.php).
            // Booking presence is per-date via $enrolled, not a row-wide gate anymore.
            'is_active_member'   => $m['status'] === 'ACTIVE',
        ];
        $enrolled[$sid] = $rowBooked;
    }

    usort($students, static fn($a, $b) => strcasecmp($a['full_name'], $b['full_name']));

    return ['students' => $students, 'dates' => $dates, 'cells' => $cells, 'enrolled' => $enrolled];
}

/**
 * Batched "how many students are actually coming" counts for a set of session
 * occurrences (class_session_id + class_id + date), using the same per-date
 * presence rule as get_class_session_register(): an ACTIVE roster member
 * (student_classes) counts unless CANCELLED for that date; a non-member only
 * counts if BOOKED (walk-in) for that date. Unlike a plain COUNT(student_classes),
 * this reflects per-date drop-ins/cancellations instead of the static roster size.
 *
 * @param array<array{class_session_id:int,class_id:int,date:string}> $occurrences
 * @return array<string,int> counts keyed "class_session_id|date"
 */
function get_session_date_student_counts(PDO $pdo, array $occurrences): array
{
    if (!$occurrences) {
        return [];
    }
    ensure_class_session_bookings_table($pdo);

    $classIds   = array_values(array_unique(array_column($occurrences, 'class_id')));
    $sessionIds = array_values(array_unique(array_column($occurrences, 'class_session_id')));
    $dates      = array_values(array_unique(array_column($occurrences, 'date')));

    $classPh = implode(',', array_fill(0, count($classIds), '?'));
    $rosterStmt = $pdo->prepare("
        SELECT sc.class_id, sc.student_id
        FROM student_classes sc
        INNER JOIN students s ON sc.student_id = s.id
        WHERE sc.class_id IN ($classPh) AND s.status = 'ACTIVE'
    ");
    $rosterStmt->execute($classIds);
    $rosterByClass = [];
    foreach ($rosterStmt->fetchAll() as $r) {
        $rosterByClass[(int)$r['class_id']][] = (int)$r['student_id'];
    }

    $sessPh = implode(',', array_fill(0, count($sessionIds), '?'));
    $datePh = implode(',', array_fill(0, count($dates), '?'));
    $bookStmt = $pdo->prepare("
        SELECT b.class_session_id, b.session_date, b.student_id, b.status
        FROM class_session_bookings b
        INNER JOIN students s ON b.student_id = s.id
        WHERE b.class_session_id IN ($sessPh) AND b.session_date IN ($datePh) AND s.status = 'ACTIVE'
    ");
    $bookStmt->execute(array_merge($sessionIds, $dates));
    $bookedMap    = [];
    $cancelledMap = [];
    foreach ($bookStmt->fetchAll() as $r) {
        $key = $r['class_session_id'] . '|' . $r['session_date'];
        if ($r['status'] === 'BOOKED') {
            $bookedMap[$key][(int)$r['student_id']] = true;
        } else {
            $cancelledMap[$key][(int)$r['student_id']] = true;
        }
    }

    $counts = [];
    foreach ($occurrences as $occ) {
        $key = $occ['class_session_id'] . '|' . $occ['date'];
        $present = [];
        foreach (($rosterByClass[(int)$occ['class_id']] ?? []) as $sid) {
            if (!isset($cancelledMap[$key][$sid])) {
                $present[$sid] = true;
            }
        }
        foreach (array_keys($bookedMap[$key] ?? []) as $sid) {
            $present[$sid] = true;
        }
        $counts[$key] = count($present);
    }

    return $counts;
}

/**
 * Records (or clears) ONE attendance cell — student × session × date — and reconciles
 * the credit ledger for it. The ledger entry is keyed to the attendance row id, so
 * PRESENT/LATE burns exactly one credit and any other status (or clearing) returns it,
 * no matter how many times the cell changes — making this idempotent and safe to share
 * with the take screen, which keys its deductions the same way.
 *
 * A $status of 'UNMARKED' deletes the attendance row and its credit entry (used by the
 * register's inline editing to clear a cell). Editing status never touches an existing
 * remark. Call inside a transaction. Validation (class active, date in period / not
 * cancelled, student active & enrolled, permissions) is the CALLER's responsibility.
 *
 * @param array{class_id:int,class_session_id:int,level_id:int,teacher_id?:?int} $ctx
 */
function save_attendance_cell(PDO $pdo, array $ctx, int $studentId, string $date, string $status): void
{
    $classId        = (int)$ctx['class_id'];
    $classSessionId = (int)$ctx['class_session_id'];
    $levelId        = (int)($ctx['level_id'] ?? 0);
    $teacherId      = $ctx['teacher_id'] ?? null;
    $canCredit      = ($levelId > 0);

    $findId = $pdo->prepare("
        SELECT id FROM attendance
        WHERE student_id = :s AND class_id = :c AND class_session_id = :cs AND attendance_date = :d
        LIMIT 1
    ");
    $delDeduction = $pdo->prepare("
        DELETE FROM credit_ledger
        WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE'
    ");

    // Clear the cell entirely.
    if ($status === 'UNMARKED') {
        $findId->execute(['s' => $studentId, 'c' => $classId, 'cs' => $classSessionId, 'd' => $date]);
        $attId = (int)$findId->fetchColumn();
        if ($attId > 0) {
            if ($canCredit) {
                $delDeduction->execute(['sid' => $attId]);
            }
            $pdo->prepare("DELETE FROM attendance WHERE id = :id")->execute(['id' => $attId]);
        }
        return;
    }

    // Upsert the status (leaving any existing remark intact). teacher_id is set
    // once, on first insert, and frozen after that — it records who actually
    // marked this student's attendance, for reporting (see
    // class_session_teacher_log for the separate "who was assigned/took over
    // the occurrence" history). A later reassignment of the occurrence must
    // NOT retroactively repaint rows someone else already wrote.
    $pdo->prepare("
        INSERT INTO attendance (class_id, class_session_id, student_id, attendance_date, status, remarks, teacher_id, level_id)
        VALUES (:class_id, :class_session_id, :student_id, :attendance_date, :status, '', :teacher_id, :level_id)
        ON DUPLICATE KEY UPDATE status = VALUES(status), level_id = VALUES(level_id), updated_at = CURRENT_TIMESTAMP
    ")->execute([
        'class_id'         => $classId,
        'class_session_id' => $classSessionId,
        'student_id'       => $studentId,
        'attendance_date'  => $date,
        'status'           => $status,
        'teacher_id'       => $teacherId,
        'level_id'         => $levelId > 0 ? $levelId : null,
    ]);

    if (!$canCredit) {
        return;
    }

    $findId->execute(['s' => $studentId, 'c' => $classId, 'cs' => $classSessionId, 'd' => $date]);
    $attId = (int)$findId->fetchColumn();
    if ($attId <= 0) {
        return;
    }

    $check = $pdo->prepare("
        SELECT id FROM credit_ledger
        WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE' LIMIT 1
    ");
    $check->execute(['sid' => $attId]);
    $hasDeduction = (bool)$check->fetchColumn();
    $consumes     = in_array($status, ['PRESENT', 'LATE'], true);

    if ($consumes && !$hasDeduction) {
        credit_record($pdo, $studentId, $levelId, -1, 'ATTENDANCE', [
            'source_type' => 'attendance',
            'source_id'   => $attId,
            'note'        => 'Attended ' . $date,
        ]);
    } elseif (!$consumes && $hasDeduction) {
        $delDeduction->execute(['sid' => $attId]);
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
/* =========================
   Reporting datetimes
   Date columns the reports read are DATETIME (see the 2026-09-15
   reporting_datetimes migration). These three helpers are the whole contract:
   one turns a picked date into a stored moment, two format it back out.
========================= */

/**
 * Turns a date picked in a <input type="date"> into the value to store in a
 * DATETIME "moment" column.
 *
 * Today's date gets the current time, because that is genuinely when it
 * happened and it is what almost every entry is. A BACKDATED date keeps
 * 00:00:00 — we do not know what time a payment was taken last Tuesday, and
 * stamping it with the current clock would invent a fact. When the real
 * question is "when was this entered", that is created_at, which is exact.
 */
function datetime_from_date_input(?string $date): string
{
    $date = trim((string)$date);
    if ($date === '') {
        return app_today('Y-m-d H:i:s');
    }
    // Normalise whatever the form sent to a bare date first.
    $day = date('Y-m-d', strtotime($date));
    return $day === app_today()
        ? app_today('Y-m-d H:i:s')
        : $day . ' 00:00:00';
}

/** "15 Sep 2026, 4:00 pm" — the reporting display format. */
function format_datetime(?string $value): string
{
    if (empty($value)) {
        return '';
    }
    $ts = strtotime($value);
    return $ts ? date('j M Y, g:i a', $ts) : (string)$value;
}

/**
 * Same, but drops a meaningless midnight.
 *
 * Slot and boundary columns (a billing period, a class date) are stored at
 * 00:00:00 by design, and printing "1 Sep 2026, 12:00 am" for them reads as a
 * bug. Historic rows the backfill could not place also sit at midnight, and
 * showing them a fake time would be worse than showing none.
 */
function format_datetime_smart(?string $value): string
{
    if (empty($value)) {
        return '';
    }
    $ts = strtotime($value);
    if (!$ts) {
        return (string)$value;
    }
    return date('H:i:s', $ts) === '00:00:00'
        ? date('j M Y', $ts)
        : date('j M Y, g:i a', $ts);
}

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
 * Branch-derived prefix for a student code, e.g. branch_code "KL" -> "KL001".
 * Letters only + uppercased so it slots cleanly in front of the numeric suffix
 * generate_sequential_code() appends (digits/symbols in the prefix would corrupt
 * the per-branch sequence). Falls back to 'S' when the branch has no letters.
 */
function student_code_prefix_for_branch(?string $branchCode): string
{
    $prefix = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$branchCode));
    return $prefix !== '' ? $prefix : 'S';
}

/**
 * Default short form for a branch name, used to fill branches.short_code the
 * first time: known branches get their agreed form, others take the initials
 * of the name ("Seri Kembangan" -> "SK").
 */
function branch_default_short_code(string $branchName): string
{
    $known = [
        'taman melawati' => 'MLW',
        'kajang'         => 'KJG',
        'petaling jaya'  => 'PJ',
        'puchong'        => 'PCH',
        'kota kinabalu'  => 'KK',
        'eco botanic'    => 'ECO',
        'online'         => 'ONL',
    ];
    $lower = strtolower($branchName);
    foreach ($known as $needle => $short) {
        if (strpos($lower, $needle) !== false) {
            return $short;
        }
    }
    $initials = '';
    foreach (preg_split('/[^A-Za-z]+/', $branchName, -1, PREG_SPLIT_NO_EMPTY) as $word) {
        $initials .= $word[0];
    }
    return strtoupper(substr($initials, 0, 4)) ?: 'S';
}

/**
 * Adds branches.short_code (MLW, KJG, PJ ...) — the branch short form that
 * starts every student code, so anyone looking at a student can tell their
 * branch. Idempotent. The first time it runs it also fills each branch's
 * short form and re-codes existing students to <short form><number>
 * (MLW001, MLW002 ...), numbered per branch in the order students were added.
 * Students with no branch keep their code.
 */
function ensure_branch_short_codes(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $exists = (int)$pdo->query("
        SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'short_code'
    ")->fetchColumn();
    if ($exists > 0) {
        return;
    }

    try {
        $pdo->exec("ALTER TABLE branches ADD COLUMN short_code VARCHAR(10) NULL DEFAULT NULL AFTER branch_code");
    } catch (PDOException $e) {
        return; // another request added it a moment ago and is doing the re-code
    }

    $setShort = $pdo->prepare("UPDATE branches SET short_code = :s WHERE id = :id");
    foreach ($pdo->query("SELECT id, branch_name FROM branches")->fetchAll() as $b) {
        $setShort->execute(['s' => branch_default_short_code((string)$b['branch_name']), 'id' => (int)$b['id']]);
    }

    recode_students_by_branch($pdo);
}

/**
 * Re-codes every student that belongs to a branch as <branch short form><nnn>.
 * A student in several branches is coded by the branch they were added to
 * first. Runs in two passes (temporary codes, then final ones) so the unique
 * key on student_code is never hit mid-way.
 */
function recode_students_by_branch(PDO $pdo): void
{
    $rows = $pdo->query("
        SELECT s.id, s.student_code, b.short_code, b.branch_code
        FROM students s
        INNER JOIN student_branches sb ON sb.id = (
            SELECT MIN(sb2.id) FROM student_branches sb2 WHERE sb2.student_id = s.id
        )
        INNER JOIN branches b ON b.id = sb.branch_id
        ORDER BY s.id
    ")->fetchAll();
    if (!$rows) {
        return;
    }

    // Branch-less students keep their codes; new codes must not collide with them.
    $kept = [];
    $recoded = array_column($rows, 'id');
    $in = implode(',', array_map('intval', $recoded));
    foreach ($pdo->query("SELECT student_code FROM students WHERE id NOT IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        $kept[(string)$c] = true;
    }

    $next = [];
    $plan = [];
    foreach ($rows as $r) {
        $prefix = student_code_prefix_for_branch($r['short_code'] ?: $r['branch_code']);
        do {
            $next[$prefix] = ($next[$prefix] ?? 0) + 1;
            $code = $prefix . str_pad((string)$next[$prefix], 3, '0', STR_PAD_LEFT);
        } while (isset($kept[$code]));
        $plan[(int)$r['id']] = ['old' => (string)$r['student_code'], 'new' => $code];
    }

    $upd = $pdo->prepare("UPDATE students SET student_code = :c WHERE id = :id");
    $pdo->beginTransaction();
    try {
        foreach ($plan as $id => $p) {
            $upd->execute(['c' => 'TMP' . $id, 'id' => $id]);
        }
        foreach ($plan as $id => $p) {
            $upd->execute(['c' => $p['new'], 'id' => $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    if (function_exists('audit_log')) {
        audit_log('RECODE_STUDENTS', 'STUDENTS', 'Student codes now start with the branch short form (' . count($plan) . ' students re-coded)');
    }
}

/**
 * Student-code prefix for a branch id: the branch short form (MLW, KJG ...),
 * falling back to the letters of branch_code for a branch without one.
 */
function student_code_prefix_for_branch_id(PDO $pdo, int $branchId): string
{
    // No DDL here — this runs inside the account-creating transactions.
    // Callers run ensure_branch_short_codes() before they start.
    try {
        $stmt = $pdo->prepare("SELECT short_code, branch_code FROM branches WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $branchId]);
    } catch (PDOException $e) {
        $stmt = $pdo->prepare("SELECT NULL AS short_code, branch_code FROM branches WHERE id = :id LIMIT 1");
        $stmt->execute(['id' => $branchId]);
    }
    $b = $stmt->fetch();
    if (!$b) {
        return 'S';
    }
    return student_code_prefix_for_branch($b['short_code'] ?: $b['branch_code']);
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

/**
 * Builds a clean weekly-session list from the parallel day/start/end POST arrays,
 * dropping fully-empty rows. Shared by the admin and teacher class create/edit forms.
 */
function normalizeSessions(array $days, array $starts, array $ends): array
{
    $sessions = [];
    for ($i = 0; $i < count($days); $i++) {
        $day   = $days[$i]   ?? '';
        $start = $starts[$i] ?? '';
        $end   = $ends[$i]   ?? '';
        if ($day === '' && $start === '' && $end === '') {
            continue;
        }
        $sessions[] = ['day_of_week' => $day, 'start_time' => $start, 'end_time' => $end];
    }
    return $sessions;
}

/**
 * Snaps a selected date to the date of $dayOfWeek within that same (Monday-anchored)
 * week. Shared by the attendance screens.
 */
function getSessionDateForSelectedWeek(string $selectedDate, string $dayOfWeek): string
{
    $dayMap = [
        'MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4,
        'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7,
    ];
    $selectedTimestamp = strtotime($selectedDate);
    $selectedDayNumber = (int)date('N', $selectedTimestamp);
    $mondayTimestamp   = strtotime('-' . ($selectedDayNumber - 1) . ' days', $selectedTimestamp);
    $targetOffset      = ($dayMap[$dayOfWeek] ?? 1) - 1;
    return date('Y-m-d', strtotime('+' . $targetOffset . ' days', $mondayTimestamp));
}

/**
 * Returns a clash description if any two of the given classes have overlapping
 * weekly sessions, else ''. Used when assigning a SET of classes to a student
 * (distinct from class_schedule_conflict(), which checks one student into one class).
 */
function hasClassSessionConflict(PDO $pdo, array $classIds): string
{
    if (empty($classIds)) {
        return '';
    }
    $placeholders = implode(',', array_fill(0, count($classIds), '?'));
    $stmt = $pdo->prepare("
        SELECT c.id AS class_id, c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM classes c
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.id IN ($placeholders) AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    ");
    $stmt->execute(array_map('intval', $classIds));
    $sessions = $stmt->fetchAll();

    for ($i = 0; $i < count($sessions); $i++) {
        for ($j = $i + 1; $j < count($sessions); $j++) {
            $a = $sessions[$i];
            $b = $sessions[$j];
            if ((int)$a['class_id'] === (int)$b['class_id']) {
                continue;
            }
            if ($a['day_of_week'] === $b['day_of_week']
                && $a['start_time'] < $b['end_time'] && $a['end_time'] > $b['start_time']) {
                return $a['class_name'] . ' conflicts with ' . $b['class_name'] .
                    ' on ' . ucfirst(strtolower($a['day_of_week'])) .
                    ' (' . substr($a['start_time'], 0, 5) . '-' . substr($a['end_time'], 0, 5) .
                    ' overlaps ' . substr($b['start_time'], 0, 5) . '-' . substr($b['end_time'], 0, 5) . ')';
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
 * Validates one uploaded file and moves it into $destDir under a generated name.
 *
 * The generated name is the security control, not a convenience: the browser's
 * filename is attacker-supplied and is never used on disk (it is kept only as
 * original_name, for display). The extension comes from the sniffed MIME type,
 * so "invoice.php" that really is a PNG lands as .png, and a real .php never
 * matches the whitelist at all. uploads/.htaccess is the second layer.
 *
 * $namePrefix must be caller-generated, never user input.
 * Returns ['filename' => string, 'original_name' => string, 'mime_type' => string,
 * 'size_bytes' => int]; throws RuntimeException with a message safe to show a user.
 */
function save_validated_upload(array $file, string $destDir, string $namePrefix, array $allowedMime, int $maxBytes): array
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

    if ($file['size'] > $maxBytes) {
        throw new RuntimeException('File is too large. Maximum size is '
            . (int)round($maxBytes / (1024 * 1024)) . ' MB.');
    }

    // is_uploaded_file() before reading: without it a crafted $_FILES array
    // could point tmp_name at any file the process can read.
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Upload failed.');
    }

    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    if (!isset($allowedMime[$mimeType])) {
        $exts = array_unique(array_values($allowedMime));
        throw new RuntimeException('Only ' . strtoupper(implode(', ', $exts)) . ' files are accepted.');
    }

    $ext      = $allowedMime[$mimeType];
    $filename = $namePrefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;

    if (!is_dir($destDir) && !mkdir($destDir, 0755, true)) {
        throw new RuntimeException('Could not create upload directory.');
    }

    if (!move_uploaded_file($file['tmp_name'], $destDir . '/' . $filename)) {
        throw new RuntimeException('Could not save uploaded file.');
    }

    return [
        'filename'      => $filename,
        'original_name' => basename($file['name']),
        'mime_type'     => $mimeType,
        'size_bytes'    => (int)$file['size'],
    ];
}

/**
 * Validates and moves an uploaded proof file for a student billing record.
 * Returns ['filename' => string, 'original_name' => string, ...] on success,
 * or throws RuntimeException on failure.
 */
function save_payment_proof_upload(array $file, int $studentId, int $paymentId): array
{
    return save_validated_upload(
        $file,
        payment_proof_upload_dir(),
        'proof_' . $studentId . '_' . $paymentId,
        payment_proof_allowed_types(),
        5 * 1024 * 1024 // 5 MB
    );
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

/**
 * Status pill HTML — billing payment statuses and simple ACTIVE/INACTIVE
 * entity statuses share one map since neither set collides on label text.
 */
function status_pill(string $status): string
{
    $map = [
        'UNPAID'   => ['pill-danger',  'Unpaid'],
        'PARTIAL'  => ['pill-warning', 'Partial'],
        'PAID'     => ['pill-success', 'Paid'],
        'WAIVED'   => ['pill-neutral', 'Waived'],
        'ACTIVE'   => ['pill-success', 'Active'],
        'INACTIVE' => ['pill-neutral', 'Inactive'],
    ];
    [$cls, $label] = $map[$status] ?? ['pill-neutral', e($status)];
    return '<span class="pill ' . $cls . '">' . $label . '</span>';
}

/**
 * Human-friendly billing period: "Jun 2026" for a full calendar month,
 * otherwise "1 Jun – 30 Jun 2026" (or "1 Jun 2026 – 5 Jul 2026" across months).
 */
function friendly_period(string $start, string $end): string
{
    if (empty($start) || empty($end)) {
        return e($start) . '–' . e($end);
    }
    $s    = new DateTime($start);
    $e    = new DateTime($end);
    $last = (new DateTime($start))->modify('last day of this month')->format('Y-m-d');
    if ($s->format('d') === '01' && $end === $last) {
        return $s->format('M Y');
    }
    if ($s->format('Y-m') === $e->format('Y-m')) {
        return $s->format('j') . '–' . $e->format('j M Y');
    }
    return $s->format('j M Y') . ' – ' . $e->format('j M Y');
}

/** Human-friendly single date ("3 Jul 2026"), or the fallback for empty/unparseable input. */
function friendly_date(?string $date, string $fallback = '—'): string
{
    if (empty($date)) {
        return $fallback;
    }
    $ts = strtotime($date);
    return $ts !== false ? date('j M Y', $ts) : e($date);
}
/* Teaching: teacher check-in/out, occurrence listing (portal redesign). */
require_once __DIR__ . '/teaching.php';
/* Activity log helpers (2026-12 redesign). */
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/staging.php';
