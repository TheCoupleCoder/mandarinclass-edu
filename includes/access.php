<?php
/**
 * Roles & permissions, new model — PHASE 1 (shadow mode).
 * Design: _brain/06 - Dev/Permission Redesign.md
 *
 * A role gives each AREA one level (none / view / edit / full) plus named
 * sensitive ACTIONS ("ticks"). A user's access is every role they hold, each
 * with its own branches. Pages are listed in includes/access_registry.php.
 *
 * Phase 1 changes NOTHING a user sees: the old checks (role gates,
 * require_permission, branch checks) still decide every request. At the end of
 * each signed-in request, access_shadow_shutdown() works out what the new model
 * WOULD have decided for the page and records any disagreement in
 * access_mismatches, so the new model can be proven before it is switched on.
 *
 * Built-in roles are created once from the saved role_permissions matrix
 * (access_seed_builtin_roles). Until phase 4 a user's role comes from
 * users.role (via roles.legacy_role); user_roles holds only extra roles.
 */

const ACCESS_SCHEMA_VERSION = 3;

/* =========================
   Catalogue: areas, levels, actions
========================= */

/** Level order. Higher includes everything below it. */
function access_level_rank(?string $level): int
{
    return ['none' => 0, 'view' => 1, 'edit' => 2, 'full' => 3][$level ?? 'none'] ?? 0;
}

/**
 * Every area: label, portal, levels it offers, and its sensitive actions
 * (action key => [label, minimum area level for the tick to count]).
 * An area with no levels ('system') is ticks only.
 */
function access_areas(): array
{
    return [
        // ---- Office portal ----
        'students' => ['label' => 'Students', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => []],
        'registrations' => ['label' => 'Registrations', 'portal' => 'office', 'levels' => ['view', 'edit'], 'actions' => [
            'registrations.approve' => ['Approve registrations', 'edit'],
        ]],
        'teachers' => ['label' => 'Teachers', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'teachers.clock_history' => ['See check-in history & locations', 'view'],
            'teachers.hours_export'  => ['Export teacher hours', 'view'],
        ]],
        'hiring' => ['label' => 'Teacher hiring', 'portal' => 'office', 'levels' => ['view'], 'actions' => [
            'hiring.approve' => ['Approve applicants', 'view'],
        ]],
        'users' => ['label' => 'User accounts', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'users.reset_password' => ['Reset passwords', 'edit'],
            'users.impersonate'    => ['Log in as another user', 'edit'],
            'users.manage_roles'   => ['Manage roles', 'full'],
        ]],
        'classes' => ['label' => 'Classes', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => []],
        'attendance' => ['label' => 'Attendance', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'attendance.not_held'      => ['Mark class not held / replacement', 'edit'],
            'attendance.promote'       => ['Promote students to the next level', 'edit'],
            'attendance.assign_others' => ['Assign other teachers to a class date', 'edit'],
            'attendance.edit_times'    => ["Edit other teachers' check-in times", 'edit'],
        ]],
        'billing' => ['label' => 'Billing', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'billing.review_proofs'  => ['Review payment proofs', 'edit'],
            'billing.waive'          => ['Waive a bill', 'edit'],
            'billing.refund_deposit' => ['Refund deposits', 'edit'],
            'billing.edit_bill'      => ['Edit a bill after payment', 'edit'],
            'billing.delete'         => ['Delete bills and payments', 'full'],
        ]],
        'prices' => ['label' => 'Prices & credits', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'prices.adjust_credits' => ['Adjust student credits by hand', 'edit'],
        ]],
        'reports' => ['label' => 'Reports', 'portal' => 'office', 'levels' => ['view'], 'actions' => [
            'reports.money' => ['Money reports', 'view'],
            'reports.pay'   => ['Teacher pay reports', 'view'],
        ]],
        'setup' => ['label' => 'Centre setup', 'portal' => 'office', 'levels' => ['view', 'edit', 'full'], 'actions' => []],
        'audit' => ['label' => 'Activity log', 'portal' => 'office', 'levels' => ['view'], 'actions' => []],
        'system' => ['label' => 'System', 'portal' => 'office', 'levels' => [], 'actions' => [
            'system.switches'    => ['Feature switches', null],
            'system.backup'      => ['Backup', null],
            'system.email'       => ['Email setup & test', null],
            'system.security'    => ['Website security', null],
            'system.time_travel' => ['Time travel (test site, Owner only)', null],
        ]],
        // ---- Teacher portal ----
        'my_teaching' => ['label' => 'My teaching', 'portal' => 'teacher', 'levels' => ['view', 'edit', 'full'], 'actions' => [
            'my_teaching.students' => ['See students at my branches', 'view'],
        ]],
        // ---- Student portal ----
        'my_learning' => ['label' => 'My learning', 'portal' => 'student', 'levels' => ['view', 'edit'], 'actions' => []],
    ];
}

/** action key => [area, label, min level]. */
function access_actions(): array
{
    static $map = null;
    if ($map === null) {
        $map = [];
        foreach (access_areas() as $area => $def) {
            foreach ($def['actions'] as $key => [$label, $min]) {
                $map[$key] = ['area' => $area, 'label' => $label, 'min' => $min];
            }
        }
    }
    return $map;
}

/* =========================
   Schema + built-in roles
========================= */

function ensure_access_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS roles (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            role_key    VARCHAR(40)  NULL,
            legacy_role VARCHAR(20)  NULL,
            name        VARCHAR(80)  NOT NULL,
            description VARCHAR(255) NOT NULL DEFAULT '',
            portal      ENUM('office','teacher','student','none') NOT NULL DEFAULT 'office',
            branch_rule ENUM('all','chosen','own') NOT NULL DEFAULT 'all',
            is_owner    TINYINT(1) NOT NULL DEFAULT 0,
            is_builtin  TINYINT(1) NOT NULL DEFAULT 0,
            created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_role_key (role_key),
            UNIQUE KEY uniq_legacy_role (legacy_role),
            UNIQUE KEY uniq_role_name (name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS role_areas (
            role_id  INT NOT NULL,
            area_key VARCHAR(40) NOT NULL,
            level    ENUM('none','view','edit','full') NOT NULL DEFAULT 'none',
            PRIMARY KEY (role_id, area_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS role_actions (
            role_id    INT NOT NULL,
            action_key VARCHAR(60) NOT NULL,
            PRIMARY KEY (role_id, action_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_roles (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            user_id    INT NOT NULL,
            role_id    INT NOT NULL,
            is_home    TINYINT(1) NOT NULL DEFAULT 0,
            created_by INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_user_role (user_id, role_id),
            KEY idx_user_roles_role (role_id),
            KEY idx_user_roles_home (user_id, is_home)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_role_branches (
            user_role_id INT NOT NULL,
            branch_id    INT NOT NULL,
            PRIMARY KEY (user_role_id, branch_id),
            KEY idx_urb_branch (branch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS access_mismatches (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            page         VARCHAR(190) NOT NULL,
            role         VARCHAR(20)  NOT NULL,
            method       VARCHAR(8)   NOT NULL,
            old_verdict  VARCHAR(10)  NOT NULL,
            new_verdict  VARCHAR(10)  NOT NULL,
            new_reason   VARCHAR(255) NOT NULL DEFAULT '',
            hits         INT NOT NULL DEFAULT 1,
            last_user_id INT NULL,
            first_seen   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_seen    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_mismatch (page, role, method, old_verdict, new_verdict)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Old matrix bits for one module => new level. */
function access_level_from_bits(array $b): string
{
    if (!empty($b['delete'])) return 'full';
    if (!empty($b['create']) || !empty($b['edit'])) return 'edit';
    if (!empty($b['view'])) return 'view';
    return 'none';
}

/** Highest of several levels, capped to what the area offers. */
function access_max_level(string $area, string ...$levels): string
{
    $best = 'none';
    foreach ($levels as $l) {
        if (access_level_rank($l) > access_level_rank($best)) {
            $best = $l;
        }
    }
    $offered = access_areas()[$area]['levels'] ?? [];
    while ($best !== 'none' && !in_array($best, $offered, true)) {
        $best = ['full' => 'edit', 'edit' => 'view', 'view' => 'none'][$best];
    }
    return $best;
}

/**
 * Translate one old role's saved matrix (plus today's hard-coded role rules)
 * into new area levels and ticks. See design §10.
 * @return array{areas: array<string,string>, actions: string[]}
 */
function access_map_legacy_role(string $legacyRole): array
{
    $bits = function (string $module) use ($legacyRole): array {
        $map = get_role_permissions();
        return $map[$legacyRole][$module] ?? default_role_permission($legacyRole, $module);
    };
    $lv = fn(string $module) => access_level_from_bits($bits($module));
    $has = fn(string $module, string $a) => !empty($bits($module)[$a]);

    $areas = [];
    $actions = [];

    if ($legacyRole === ROLE_ADMIN || $legacyRole === ROLE_BRANCH_ADMIN) {
        $areas['students']      = access_max_level('students', $lv('module_students'));
        $areas['registrations'] = access_max_level('registrations', $lv('module_students'));
        $areas['teachers']      = access_max_level('teachers', $lv('module_teachers'));
        $areas['hiring']        = $has('module_teachers', 'view') ? 'view' : 'none';
        $areas['users']         = access_max_level('users', $lv('module_users'));
        $areas['classes']       = access_max_level('classes', $lv('module_classes'), $lv('module_online_classes'));
        $areas['attendance']    = access_max_level('attendance', $lv('module_attendance'));
        $areas['billing']       = access_max_level('billing', $lv('module_billing'));
        $areas['prices']        = access_max_level('prices', $lv('module_packages'));
        $areas['reports']       = access_max_level('reports', $lv('module_reports'));
        $areas['setup']         = access_max_level('setup', $lv('module_branches'));
        // The activity log is also role-gated to SA/A today.
        $areas['audit']         = $legacyRole === ROLE_ADMIN ? access_max_level('audit', $lv('module_audit')) : 'none';

        if ($has('module_students', 'create'))  $actions[] = 'registrations.approve';
        if ($has('module_teachers', 'view'))    { $actions[] = 'teachers.clock_history'; $actions[] = 'teachers.hours_export'; $actions[] = 'hiring.approve'; }
        if ($has('module_users', 'edit'))       $actions[] = 'users.reset_password';
        if ($has('module_attendance', 'create')) {
            array_push($actions, 'attendance.not_held', 'attendance.promote', 'attendance.assign_others', 'attendance.edit_times');
        }
        if ($has('module_billing', 'create') || $has('module_billing', 'edit')) $actions[] = 'billing.review_proofs';
        if ($has('module_billing', 'edit'))     { $actions[] = 'billing.waive'; $actions[] = 'billing.edit_bill'; }
        if ($has('module_billing', 'create'))   $actions[] = 'billing.refund_deposit';
        if ($has('module_packages', 'create') && $has('module_packages', 'edit')) $actions[] = 'prices.adjust_credits';
        if ($has('module_reports', 'view'))     { $actions[] = 'reports.money'; $actions[] = 'reports.pay'; }
        // Website security is SA + A today; Login as, delete bills/payments,
        // switches, backup, email and time travel stay Owner only.
        if ($legacyRole === ROLE_ADMIN)         $actions[] = 'system.security';
    } elseif ($legacyRole === ROLE_TEACHER) {
        // The teacher portal always opens (gated only by its feature switch).
        $areas['my_teaching'] = access_max_level('my_teaching', 'view',
            $lv('module_attendance'), $lv('module_classes'), $lv('module_online_classes'));
        if ($has('module_students', 'view')) $actions[] = 'my_teaching.students';
    } elseif ($legacyRole === ROLE_STUDENT) {
        $areas['my_learning'] = access_max_level('my_learning', 'view',
            $lv('module_classes'), $lv('module_online_classes'), $lv('module_billing'));
    }

    // Drop ticks whose area level is too low for them to count.
    $catalogue = access_actions();
    $actions = array_values(array_unique(array_filter($actions, function ($a) use ($catalogue, $areas) {
        $min = $catalogue[$a]['min'] ?? null;
        return $min === null || access_level_rank($areas[$catalogue[$a]['area']] ?? 'none') >= access_level_rank($min);
    })));

    return ['areas' => array_filter($areas, fn($l) => $l !== 'none'), 'actions' => $actions];
}

/** The five built-in roles. */
function access_builtin_roles(): array
{
    return [
        'owner'          => ['legacy' => ROLE_SUPER_ADMIN,  'name' => 'Owner',          'portal' => 'office',  'branch_rule' => 'all',    'is_owner' => 1, 'description' => 'Everything, every branch. Locked.'],
        'office_admin'   => ['legacy' => ROLE_ADMIN,        'name' => 'Office admin',   'portal' => 'office',  'branch_rule' => 'all',    'is_owner' => 0, 'description' => 'Head-office staff, all branches.'],
        'branch_manager' => ['legacy' => ROLE_BRANCH_ADMIN, 'name' => 'Branch manager', 'portal' => 'office',  'branch_rule' => 'chosen', 'is_owner' => 0, 'description' => 'Runs the branches they are given.'],
        'teacher'        => ['legacy' => ROLE_TEACHER,      'name' => 'Teacher',        'portal' => 'teacher', 'branch_rule' => 'chosen', 'is_owner' => 0, 'description' => 'Teacher portal; branches from the teacher\'s branch list.'],
        'student'        => ['legacy' => ROLE_STUDENT,      'name' => 'Student',        'portal' => 'student', 'branch_rule' => 'own',    'is_owner' => 0, 'description' => 'Student portal, own records only.'],
        // Phase 5: every account's main role lives in user_roles, so parents need a role too.
        'parent'         => ['legacy' => ROLE_PARENT,       'name' => 'Parent',         'portal' => 'none',    'branch_rule' => 'own',    'is_owner' => 0, 'description' => 'No portal yet.'],
    ];
}

/**
 * Creates each built-in role that does not exist yet, filled from today's
 * saved matrix. An existing role is never overwritten (later edits in the
 * roles screen must survive). Returns how many roles were created.
 */
function access_seed_builtin_roles(PDO $pdo): int
{
    $created = 0;
    $find = $pdo->prepare("SELECT id FROM roles WHERE role_key = :k LIMIT 1");
    $ins = $pdo->prepare("
        INSERT INTO roles (role_key, legacy_role, name, description, portal, branch_rule, is_owner, is_builtin)
        VALUES (:k, :legacy, :name, :d, :portal, :br, :owner, 1)
    ");
    $insArea = $pdo->prepare("INSERT IGNORE INTO role_areas (role_id, area_key, level) VALUES (:r, :a, :l)");
    $insAct  = $pdo->prepare("INSERT IGNORE INTO role_actions (role_id, action_key) VALUES (:r, :a)");

    $nameTaken = $pdo->prepare("SELECT 1 FROM roles WHERE name = :n LIMIT 1");
    foreach (access_builtin_roles() as $key => $def) {
        $find->execute(['k' => $key]);
        if ($find->fetchColumn() !== false) {
            continue;
        }
        // A custom role may already use the standard name (e.g. "Parent").
        $name = $def['name'];
        $nameTaken->execute(['n' => $name]);
        if ($nameTaken->fetchColumn() !== false) {
            $name .= ' (standard)';
        }
        try {
            $ins->execute([
                'k' => $key, 'legacy' => $def['legacy'], 'name' => $name, 'd' => $def['description'],
                'portal' => $def['portal'], 'br' => $def['branch_rule'], 'owner' => $def['is_owner'],
            ]);
        } catch (PDOException $e) {
            // Two first requests after a deploy can race: if the other one
            // has just made this role, carry on; otherwise it's a real error.
            $find->execute(['k' => $key]);
            if ($find->fetchColumn() !== false) {
                continue;
            }
            throw $e;
        }
        $roleId = (int)$pdo->lastInsertId();
        // The Owner's access is implied by is_owner; no rows needed.
        if (!$def['is_owner']) {
            $m = access_map_legacy_role($def['legacy']);
            foreach ($m['areas'] as $area => $level) {
                $insArea->execute(['r' => $roleId, 'a' => $area, 'l' => $level]);
            }
            foreach ($m['actions'] as $a) {
                $insAct->execute(['r' => $roleId, 'a' => $a]);
            }
        }
        $created++;
    }
    return $created;
}

/** Runs the schema + seed once per ACCESS_SCHEMA_VERSION. Cheap afterwards. */
function access_bootstrap(PDO $pdo): void
{
    if ((int)get_app_setting($pdo, 'access_schema_version', '0') >= ACCESS_SCHEMA_VERSION) {
        return;
    }
    ensure_access_schema($pdo);
    access_ensure_home_role_schema($pdo);
    access_ensure_roles_editor_flag($pdo);
    access_seed_builtin_roles($pdo);
    access_backfill_home_roles($pdo);
    access_bump_roles_version($pdo);
    set_app_setting($pdo, 'access_schema_version', (string)ACCESS_SCHEMA_VERSION);
}

/* =========================
   Phase 5a: the main role moves from users.role into user_roles
   Every account gets one user_roles row with is_home = 1 pointing at a
   built-in role (Owner, Office admin, Branch manager, Teacher, Student,
   Parent). All code reads the main role through access_user_home_role() /
   access_home_role_sql() and writes it through access_set_home_role().
   users.role is still written while the column exists, so older code and the
   rollback path keep working; database/migrations/…_access_phase5_drop_users_role.sql
   removes it once production is checked. Branch managers keep users.branch_id.
========================= */

function access_ensure_home_role_schema(PDO $pdo): void
{
    $has = $pdo->query("SHOW COLUMNS FROM user_roles LIKE 'is_home'")->fetch();
    if (!$has) {
        $pdo->exec("ALTER TABLE user_roles ADD COLUMN is_home TINYINT(1) NOT NULL DEFAULT 0 AFTER role_id, ADD KEY idx_user_roles_home (user_id, is_home)");
    }
    $col = $pdo->query("SHOW COLUMNS FROM roles LIKE 'portal'")->fetch();
    if ($col && stripos((string)$col['Type'], "'none'") === false) {
        $pdo->exec("ALTER TABLE roles MODIFY portal ENUM('office','teacher','student','none') NOT NULL DEFAULT 'office'");
    }
}

/** Does users.role still exist? (Cached per request.) */
function users_role_column_exists(PDO $pdo): bool
{
    static $exists = null;
    if ($exists === null) {
        try {
            $exists = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
        } catch (Throwable $e) {
            $exists = false;
        }
    }
    return $exists;
}

/** Give every account without a main-role row one, from users.role. Idempotent. */
function access_backfill_home_roles(PDO $pdo, ?int $onlyUserId = null): int
{
    if (!users_role_column_exists($pdo)) {
        return 0;
    }
    $sql = "
        INSERT INTO user_roles (user_id, role_id, is_home)
        SELECT u.id, r.id, 1
        FROM users u
        JOIN roles r ON r.is_builtin = 1
             AND r.legacy_role COLLATE utf8mb4_general_ci = CONVERT(u.role USING utf8mb4) COLLATE utf8mb4_general_ci
        WHERE NOT EXISTS (SELECT 1 FROM user_roles h WHERE h.user_id = u.id AND h.is_home = 1)
          AND NOT EXISTS (SELECT 1 FROM user_roles x WHERE x.user_id = u.id AND x.role_id = r.id)
    ";
    $params = [];
    if ($onlyUserId !== null) {
        $sql .= " AND u.id = :uid";
        $params['uid'] = $onlyUserId;
    }
    $q = $pdo->prepare($sql);
    $q->execute($params);
    return $q->rowCount();
}

/**
 * Someone's main role as a legacy role string ('ADMIN', 'TEACHER', ...), or ''
 * when they have none. Reads user_roles; falls back to users.role (and fills
 * the row in) while that column exists.
 */
function access_user_home_role(PDO $pdo, int $userId): string
{
    // Sign-in can be the first request after a deploy: make sure the roles
    // tables exist and every account has its main role before reading it.
    access_bootstrap($pdo);
    $q = $pdo->prepare("
        SELECT r.legacy_role FROM user_roles ur JOIN roles r ON r.id = ur.role_id
        WHERE ur.user_id = :uid AND ur.is_home = 1 LIMIT 1
    ");
    $q->execute(['uid' => $userId]);
    $role = $q->fetchColumn();
    if ($role === false && access_backfill_home_roles($pdo, $userId) > 0) {
        $q->execute(['uid' => $userId]);
        $role = $q->fetchColumn();
    }
    return $role === false ? '' : (string)$role;
}

/**
 * SQL expression for an account's main role (use like a column):
 *   "SELECT u.*, " . access_home_role_sql('u.id') . " AS home_role FROM users u"
 */
function access_home_role_sql(string $userIdColumn): string
{
    return "(SELECT hr.legacy_role FROM user_roles hu JOIN roles hr ON hr.id = hu.role_id
             WHERE hu.user_id = {$userIdColumn} AND hu.is_home = 1 LIMIT 1)";
}

/**
 * Set someone's main role (account create / edit). Keeps users.role in step
 * while it exists. An extra role for the same portal as the new main role is
 * removed (one role per portal).
 */
function access_set_home_role(PDO $pdo, int $userId, string $legacyRole): void
{
    // Inside the caller's transaction (account create / edit) nothing here may
    // run DDL: MySQL would silently commit the caller's half-done work. The
    // bootstrap has already run on that request (auth.php), and the
    // roles_version bump (app_settings DDL guard) is skipped.
    $own = !$pdo->inTransaction();
    if ($own) {
        access_bootstrap($pdo);
    }
    $q = $pdo->prepare("SELECT id, portal FROM roles WHERE legacy_role = :l AND is_builtin = 1 LIMIT 1");
    $q->execute(['l' => $legacyRole]);
    $role = $q->fetch();
    if (!$role) {
        throw new RuntimeException('Unknown role ' . $legacyRole);
    }
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare("DELETE urb FROM user_role_branches urb JOIN user_roles ur ON ur.id = urb.user_role_id
                       WHERE ur.user_id = :u AND (ur.is_home = 1 OR ur.role_id IN (SELECT id FROM roles WHERE portal = :p))")
            ->execute(['u' => $userId, 'p' => $role['portal']]);
        $pdo->prepare("DELETE FROM user_roles WHERE user_id = :u AND (is_home = 1 OR role_id = :r
                       OR role_id IN (SELECT id FROM roles WHERE portal = :p AND portal <> 'none'))")
            ->execute(['u' => $userId, 'r' => (int)$role['id'], 'p' => $role['portal']]);
        $pdo->prepare("INSERT INTO user_roles (user_id, role_id, is_home, created_by) VALUES (:u, :r, 1, :by)")
            ->execute(['u' => $userId, 'r' => (int)$role['id'], 'by' => (int)($_SESSION['user_id'] ?? 0) ?: null]);
        if (users_role_column_exists($pdo)) {
            $pdo->prepare("UPDATE users SET role = :role WHERE id = :u")->execute(['role' => $legacyRole, 'u' => $userId]);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($own) {
        access_bump_roles_version($pdo);
    }
}

/* =========================
   Phase 5b: the lock
   The old checks (matrix, hard-coded "super admin only" gates) are replaced
   by the new rules ONLY once every area has been switched over on the
   Switch-over panel. Until then everything behaves as in phase 4.
========================= */

function access_phase5_active(): bool
{
    return count(access_live_areas()) === count(access_areas());
}

/** Switch-over progress for banners: 'off' (no area live), 'partly' or 'on'. */
function access_rollout_state(): string
{
    $live = count(access_live_areas());
    return $live === 0 ? 'off' : ($live === count(access_areas()) ? 'on' : 'partly');
}

/** Plain-words "who it's for" line for a role row. */
function access_role_scope_text(array $r): string
{
    if ((int)$r['is_owner'] === 1) {
        return 'Office staff · every branch';
    }
    switch ($r['portal']) {
        case 'office':
            return $r['branch_rule'] === 'all' ? 'Office staff · every branch' : 'Office staff · one branch';
        case 'teacher':
            return 'Teachers';
        case 'student':
            return 'Students';
        default:
            return 'Parents (nothing to set yet)';
    }
}

/**
 * A page-level privilege check that used to be hard-coded. Before the lock it
 * returns $legacy (exactly what the page did before); after it, the new rule.
 * $requirement uses the registry tokens: 'area:level' or '@action'.
 */
function access_gate(string $requirement, bool $legacy): bool
{
    if (!access_phase5_active()) {
        return $legacy;
    }
    try {
        return access_requirement_met($requirement, access_effective());
    } catch (Throwable $e) {
        return $legacy;
    }
}

/** Call after any change to roles, role_areas, role_actions or assignments. */
function access_bump_roles_version(PDO $pdo): void
{
    set_app_setting($pdo, 'roles_version', (string)time());
}

/* =========================
   Effective access
========================= */

/**
 * Everything the user's roles give them, as a list of grants (one per role),
 * each with its own branches. null user = the signed-in user.
 *
 * Grant: ['role_id','role_key','name','portal','owner'=>bool,
 *         'areas'=>[area=>level], 'actions'=>[key=>true],
 *         'branches'=> null (all) | int[] | 'own']
 */
function access_effective(?int $userId = null, ?string $legacyRole = null): array
{
    static $cache = [];
    $userId = $userId ?? (int)($_SESSION['user_id'] ?? 0);
    // $legacyRole is the user's HOME role (users.role), not the portal they
    // are acting in right now (phase 4) — see access_home_role().
    $legacyRole = $legacyRole ?? access_home_role();
    // Someone with roles in several portals only uses the roles of the portal
    // they are working in right now (they switch portal to use the others).
    $onlyPortal = (access_is_multi_role() && $userId === (int)($_SESSION['user_id'] ?? 0))
        ? ($_SESSION['access_portal'] ?? null) : null;
    $ck = $userId . '|' . $legacyRole . '|' . $onlyPortal;
    if (isset($cache[$ck])) {
        return $cache[$ck];
    }

    $pdo = (new Database())->connect();
    access_bootstrap($pdo);

    // Built-in role from users.role, plus any extra assignments (phase 4).
    $stmt = $pdo->prepare("
        SELECT r.*, NULL AS user_role_id FROM roles r WHERE r.legacy_role = :legacy
        UNION
        SELECT r.*, ur.id AS user_role_id FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = :uid AND ur.is_home = 0
    ");
    $stmt->execute(['legacy' => $legacyRole, 'uid' => $userId]);
    $roles = [];
    foreach ($stmt->fetchAll() as $r) {
        $roles[(int)$r['id']] = $roles[(int)$r['id']] ?? $r; // a role held twice counts once
    }

    $grants = [];
    foreach ($roles as $roleId => $r) {
        $g = [
            'role_id'  => $roleId,
            'role_key' => $r['role_key'],
            'name'     => $r['name'],
            'portal'   => $r['portal'],
            'owner'    => (bool)$r['is_owner'],
            'areas'    => [],
            'actions'  => [],
            'branches' => null,
        ];
        if ($g['owner']) {
            foreach (access_areas() as $area => $def) {
                if ($def['portal'] === 'office' && $def['levels']) {
                    $g['areas'][$area] = end($def['levels']);
                }
            }
            foreach (access_actions() as $key => $a) {
                if (access_areas()[$a['area']]['portal'] === 'office') {
                    $g['actions'][$key] = true;
                }
            }
        } else {
            $q = $pdo->prepare("SELECT area_key, level FROM role_areas WHERE role_id = :r");
            $q->execute(['r' => $roleId]);
            foreach ($q->fetchAll() as $row) {
                $g['areas'][$row['area_key']] = $row['level'];
            }
            $q = $pdo->prepare("SELECT action_key FROM role_actions WHERE role_id = :r");
            $q->execute(['r' => $roleId]);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $a) {
                $g['actions'][$a] = true;
            }
        }
        $g['branches'] = access_grant_branches($pdo, $r, $userId);
        if ($onlyPortal === null || $g['portal'] === $onlyPortal) {
            $grants[] = $g;
        }
    }

    return $cache[$ck] = ['user_id' => $userId, 'legacy_role' => $legacyRole, 'grants' => $grants];
}

/** Branches one grant covers: null = all, int[] = these, 'own' = own records. */
function access_grant_branches(PDO $pdo, array $role, int $userId)
{
    if ($role['branch_rule'] === 'all' || (int)$role['is_owner'] === 1) {
        return null;
    }
    if ($role['branch_rule'] === 'own') {
        return 'own';
    }
    try {
        if ($role['portal'] === 'teacher') {
            // Any teacher-portal role works at the teacher's own branches.
            $q = $pdo->prepare("SELECT tb.branch_id FROM teacher_branches tb JOIN teachers t ON t.id = tb.teacher_id WHERE t.user_id = :uid");
            $q->execute(['uid' => $userId]);
        } elseif ($role['user_role_id'] !== null) {
            $q = $pdo->prepare("SELECT branch_id FROM user_role_branches WHERE user_role_id = :id");
            $q->execute(['id' => (int)$role['user_role_id']]);
        } elseif ($role['role_key'] === 'teacher') {
            $q = $pdo->prepare("SELECT tb.branch_id FROM teacher_branches tb JOIN teachers t ON t.id = tb.teacher_id WHERE t.user_id = :uid");
            $q->execute(['uid' => $userId]);
        } else {
            // Branch manager (built-in): the branches on their main role
            // (users.branch_id when none are listed).
            return branch_admin_branch_ids($pdo, $userId);
        }
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    } catch (Exception $e) {
        return []; // fail closed
    }
}

/** Does one grant cover this branch? (null branch = "any branch".) */
function access_grant_covers(array $g, ?int $branchId): bool
{
    if ($branchId === null || $g['branches'] === null) {
        return true;
    }
    return is_array($g['branches']) && in_array($branchId, $g['branches'], true);
}

/** True if any of the user's roles gives $area at $level or higher (at $branchId if given). */
function can_area(string $area, string $level = 'view', ?int $branchId = null, ?array $eff = null): bool
{
    $eff = $eff ?? access_effective();
    foreach ($eff['grants'] as $g) {
        if (access_level_rank($g['areas'][$area] ?? 'none') >= access_level_rank($level) && access_grant_covers($g, $branchId)) {
            return true;
        }
    }
    return false;
}

/** True if any role has the tick AND enough area level for it to count. */
function can_action(string $action, ?int $branchId = null, ?array $eff = null): bool
{
    $eff = $eff ?? access_effective();
    $def = access_actions()[$action] ?? null;
    if ($def === null) {
        return false;
    }
    foreach ($eff['grants'] as $g) {
        if (empty($g['actions'][$action]) || !access_grant_covers($g, $branchId)) {
            continue;
        }
        if ($def['min'] === null || access_level_rank($g['areas'][$def['area']] ?? 'none') >= access_level_rank($def['min'])) {
            return true;
        }
    }
    return false;
}

/** Portals the user can enter, highest first. */
function access_portals(?array $eff = null): array
{
    $eff = $eff ?? access_effective();
    $p = [];
    foreach ($eff['grants'] as $g) {
        $p[$g['portal']] = true;
    }
    return array_values(array_filter(['office', 'teacher', 'student'], fn($x) => isset($p[$x])));
}

/**
 * Branches the user may see in $area at $level: null = all, int[] = only these
 * (empty = none). For list queries, replacing branch_scope_sql() in phase 3.
 */
function access_branch_ids(string $area, string $level = 'view', ?array $eff = null): ?array
{
    $eff = $eff ?? access_effective();
    $ids = [];
    foreach ($eff['grants'] as $g) {
        if (access_level_rank($g['areas'][$area] ?? 'none') < access_level_rank($level)) {
            continue;
        }
        if ($g['branches'] === null) {
            return null;
        }
        if (is_array($g['branches'])) {
            $ids = array_merge($ids, $g['branches']);
        }
    }
    return array_values(array_unique($ids));
}

/** SQL fragment limiting $column to the user's branches for $area. Adds params. */
function access_scope_sql(string $area, string $column, array &$params, string $level = 'view', string $placeholder = 'acc_branch'): string
{
    $ids = access_branch_ids($area, $level);
    if ($ids === null) {
        return '1=1';
    }
    if (!$ids) {
        return '1=0';
    }
    $names = [];
    foreach ($ids as $i => $id) {
        $names[] = ':' . $placeholder . $i;
        $params[$placeholder . $i] = $id;
    }
    return $column . ' IN (' . implode(',', $names) . ')';
}

/* =========================
   Pages
========================= */

function access_registry(): array
{
    static $reg = null;
    return $reg ?? ($reg = require __DIR__ . '/access_registry.php');
}

/** Page key (path from the web root) for a script file, or null if outside the app. */
function access_page_key(?string $scriptFile = null): ?string
{
    $root = realpath(__DIR__ . '/..');
    $file = realpath($scriptFile ?? ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (!$root || !$file || strncmp($file, $root, strlen($root)) !== 0) {
        return null;
    }
    return ltrim(str_replace('\\', '/', substr($file, strlen($root))), '/');
}

/** One requirement token: 'open', 'portal:office', 'area:level' or '@action'. */
function access_requirement_met(string $req, array $eff): bool
{
    if ($req === 'open') {
        return true;
    }
    if ($req[0] === '@') {
        return can_action(substr($req, 1), null, $eff);
    }
    [$a, $b] = explode(':', $req, 2) + [1 => 'view'];
    if ($a === 'portal') {
        return in_array($b, access_portals($eff), true);
    }
    return can_area($a, $b, null, $eff);
}

/**
 * New-model verdict for a page: [allowed, reason]. A page that is not in the
 * registry is denied (fails closed).
 */
function access_page_verdict(string $page, ?array $eff = null): array
{
    $eff = $eff ?? access_effective();
    $entry = access_registry()[$page] ?? null;
    if ($entry === null) {
        return [false, 'not in page list'];
    }
    foreach ($entry['any'] as $req) {
        if (access_requirement_met($req, $eff)) {
            return [true, $req];
        }
    }
    return [false, 'needs ' . implode(' or ', $entry['any'])];
}

/**
 * For showing or hiding a link, card or button: false when opening $page
 * would turn the signed-in person away under the roles & permissions rules.
 * Same decision as access_enforce_live_page(), so the screen never offers
 * what the page then refuses. $page may be 'modules/admin/x.php', a path with
 * BASE_URL, a leading '/', or a query string. Pages still on the old rules
 * answer true here (their own old check decides, as before).
 */
function can_open(string $page): bool
{
    try {
        if (empty($_SESSION['user_id']) || !access_any_live()) {
            return true;
        }
        if (defined('BASE_URL') && BASE_URL !== '' && strncmp($page, rtrim(BASE_URL, '/'), strlen(rtrim(BASE_URL, '/'))) === 0) {
            $page = substr($page, strlen(rtrim(BASE_URL, '/')));
        }
        $page = ltrim((string)preg_replace('/[?#].*$/s', '', $page), '/');
        $entry = access_registry()[$page] ?? null;
        if ($entry === null || !access_page_is_live($entry)) {
            return true;
        }
        static $memo = [];
        $key = session_id() . '|' . ($_SESSION['access_portal'] ?? '') . '|' . $page;
        return $memo[$key] ??= access_page_verdict($page)[0];
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * App page key for a link as written on the current page (absolute URL,
 * root-relative, or relative to the current page's folder), or null when it
 * points outside the app or at no .php page.
 */
function access_link_page(string $href): ?string
{
    $href = html_entity_decode(trim($href), ENT_QUOTES);
    if ($href === '' || $href[0] === '#' || preg_match('#^(mailto:|tel:|javascript:|data:)#i', $href)) {
        return null;
    }
    $href = (string)preg_replace('/[?#].*$/s', '', $href);
    if (preg_match('#^https?://#i', $href)) {
        $base = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
        if ($base === '' || strncasecmp($href, $base, strlen($base)) !== 0) {
            return null;
        }
        $href = '/' . ltrim(substr($href, strlen($base)), '/');
    }
    if ($href === '') {
        return null; // the page itself
    }
    if ($href[0] !== '/') {
        $here = access_page_key() ?? '';
        $href = '/' . (strpos($here, '/') !== false ? dirname($here) . '/' : '') . $href;
    }
    $parts = [];
    foreach (explode('/', $href) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $page = implode('/', $parts);
    return substr($page, -4) === '.php' ? $page : null;
}

/**
 * Last pass over a signed-in page's HTML (output buffer, header.php): takes
 * out every link, form and button that leads to a page this person can't
 * open, so no screen offers what its page would refuse. Buttons, cards and
 * forms go entirely; a plain text link (e.g. a student's name) stays as text.
 * Does nothing while no area is on the new rules.
 */
function access_filter_html(string $html): string
{
    try {
        if ($html === '' || stripos($html, '<a') === false && stripos($html, '<form') === false && stripos($html, 'formaction') === false) {
            return $html;
        }
        $denied = static function (string $href): bool {
            $page = access_link_page($href);
            return $page !== null && !can_open($page);
        };
        $attr = static function (string $attrs, string $name): ?string {
            return preg_match('/\s' . $name . '\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $attrs, $m) ? ($m[2] !== '' ? $m[2] : ($m[3] ?? '')) : null;
        };
        // Forms (they don't nest).
        $html = (string)preg_replace_callback('#<form\b([^>]*)>.*?</form>#si', static function ($m) use ($denied, $attr) {
            $action = $attr($m[1], 'action');
            return $action !== null && $action !== '' && $denied($action) ? '' : $m[0];
        }, $html);
        // Buttons that post somewhere else.
        $dropIfDenied = static function ($m) use ($denied, $attr) {
            $to = $attr($m[1], 'formaction');
            return $to !== null && $denied($to) ? '' : $m[0];
        };
        $html = (string)preg_replace_callback('#<button\b([^>]*\sformaction\s*=[^>]*)>.*?</button>#si', $dropIfDenied, $html);
        $html = (string)preg_replace_callback('#<input\b([^>]*\sformaction\s*=[^>]*)>#si', $dropIfDenied, $html);
        // Links (they don't nest).
        $html = (string)preg_replace_callback('#<a\b([^>]*)>(.*?)</a>#si', static function ($m) use ($denied, $attr) {
            $href = $attr($m[1], 'href');
            if ($href === null || !$denied($href)) {
                return $m[0];
            }
            $class = (string)$attr($m[1], 'class');
            if (preg_match('/(^|\s)(rd-btn|btn[\w-]*|[\w-]*-btn|rd-card|ba-more-card|rd-step|table-action[\w-]*)(\s|$)/i', $class)) {
                return '';
            }
            $keep = (string)preg_replace('/\s(href|target|rel|onclick|download)\s*=\s*("[^"]*"|\'[^\']*\')/i', '', $m[1]);
            return '<span' . $keep . '>' . $m[2] . '</span>';
        }, $html);
        return $html;
    } catch (Throwable $e) {
        return $html;
    }
}

/**
 * Page guard for phase 3 (NOT called by any page yet). Feature switches are
 * still checked by the page itself, first.
 */
function require_page_access(): void
{
    $page = access_page_key();
    if ($page === null || !access_page_verdict($page)[0]) {
        redirect('index.php');
    }
}

/** Action guard for phase 3 (NOT called by any page yet). */
function require_action(string $action, ?int $branchId = null): void
{
    if (!can_action($action, $branchId)) {
        audit_log('ACCESS_DENIED', 'SECURITY', 'Blocked action ' . $action);
        redirect('index.php');
    }
}

/* =========================
   Roles editor (phase 2)
   Settings → Roles & permissions. Behind feature_roles_editor (ships OFF, and
   unlike other switches it is NOT bypassed by the super admin) and the
   "Manage roles" tick, which only the Owner has at launch. Until phase 3 the
   roles edited here decide nothing: the old checks still do.
========================= */

function access_ensure_roles_editor_flag(PDO $pdo): void
{
    $pdo->exec("
        INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
        VALUES ('feature_roles_editor', 'Roles & permissions (new)',
                'Show the new Roles & permissions screens (Owner only). Preview: the roles edited there do not decide access yet.',
                'Admin Modules', 0)
    ");
}

/** Feature switch on (strict: a missing row means off) AND the Manage roles tick. */
function access_roles_editor_allowed(): bool
{
    try {
        $flags = get_feature_flags();
        return !empty($flags['feature_roles_editor']) && can_action('users.manage_roles');
    } catch (Throwable $e) {
        return false;
    }
}

function access_require_roles_editor(): void
{
    if (!access_roles_editor_allowed()) {
        redirect('index.php');
    }
}

/** Areas a role of this portal can be given, in catalogue order. */
function access_portal_areas(string $portal): array
{
    return array_filter(access_areas(), fn($d) => $d['portal'] === $portal);
}

/** All roles with user counts (main and extra roles). */
function access_list_roles(PDO $pdo): array
{
    return $pdo->query("
        SELECT r.*,
               -- main roles (is_home = 1, phase 5) and extra roles alike
               (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) AS user_count
        FROM roles r
        ORDER BY r.is_owner DESC, r.is_builtin DESC, FIELD(r.portal, 'office', 'teacher', 'student', 'none'),
                 CASE WHEN r.is_builtin = 1 THEN r.id END, r.name
    ")->fetchAll();
}

/** One role with its areas and ticks, or null. */
function access_load_role(PDO $pdo, int $id): ?array
{
    $q = $pdo->prepare("SELECT * FROM roles WHERE id = :id");
    $q->execute(['id' => $id]);
    $role = $q->fetch();
    if (!$role) {
        return null;
    }
    $role['areas'] = [];
    $role['actions'] = [];
    if ((int)$role['is_owner'] === 1) {
        foreach (access_portal_areas('office') as $area => $def) {
            if ($def['levels']) {
                $role['areas'][$area] = end($def['levels']);
            }
            foreach ($def['actions'] as $k => $_) {
                $role['actions'][] = $k;
            }
        }
        return $role;
    }
    $q = $pdo->prepare("SELECT area_key, level FROM role_areas WHERE role_id = :id");
    $q->execute(['id' => $id]);
    foreach ($q->fetchAll() as $r) {
        $role['areas'][$r['area_key']] = $r['level'];
    }
    $q = $pdo->prepare("SELECT action_key FROM role_actions WHERE role_id = :id");
    $q->execute(['id' => $id]);
    $role['actions'] = $q->fetchAll(PDO::FETCH_COLUMN);
    return $role;
}

/**
 * Cleans submitted levels/ticks for a portal: unknown areas, levels an area
 * doesn't offer, ticks of other portals, ticks without enough level and the
 * Owner-only time travel tick are dropped. Returns [areas, actions].
 */
function access_clean_role_input(string $portal, array $levels, array $ticks): array
{
    $areas = [];
    foreach (access_portal_areas($portal) as $area => $def) {
        $l = (string)($levels[$area] ?? 'none');
        if ($l !== 'none' && in_array($l, $def['levels'], true)) {
            $areas[$area] = $l;
        }
    }
    $actions = [];
    $catalogue = access_actions();
    foreach ($ticks as $t) {
        $t = (string)$t;
        $def = $catalogue[$t] ?? null;
        if (!$def || $t === 'system.time_travel' || access_areas()[$def['area']]['portal'] !== $portal) {
            continue;
        }
        if ($def['min'] !== null && access_level_rank($areas[$def['area']] ?? 'none') < access_level_rank($def['min'])) {
            continue;
        }
        $actions[] = $t;
    }
    return [$areas, array_values(array_unique($actions))];
}

/**
 * No escalation (design §8): an editor may only give office levels and ticks
 * they hold themselves. Teacher/student portal areas only cover the holder's
 * own records, so anyone with Manage roles may set them. Returns problems.
 */
function access_escalation_problems(array $areas, array $actions, ?array $eff = null): array
{
    $eff = $eff ?? access_effective();
    $problems = [];
    foreach ($areas as $area => $level) {
        if (access_areas()[$area]['portal'] === 'office' && !can_area($area, $level, null, $eff)) {
            $problems[] = access_areas()[$area]['label'] . ': you can only give up to the level you have yourself.';
        }
    }
    foreach ($actions as $a) {
        $def = access_actions()[$a];
        if (access_areas()[$def['area']]['portal'] === 'office' && !can_action($a, null, $eff)) {
            $problems[] = '"' . $def['label'] . '": you can only give ticks you have yourself.';
        }
    }
    return $problems;
}

/** Short summary of a role's levels and ticks, for the activity log. */
function access_role_summary(array $areas, array $actions): string
{
    $parts = [];
    foreach ($areas as $a => $l) {
        $parts[] = (access_areas()[$a]['label'] ?? $a) . '=' . $l;
    }
    sort($actions);
    return ($parts ? implode(', ', $parts) : 'no areas') . ($actions ? ' | ticks: ' . implode(', ', $actions) : '');
}

/**
 * Create ($id null) or update a role. $in: name, description, portal,
 * branch_rule, levels[area], ticks[]. Returns [roleId|null, errors[]].
 */
function access_save_role(PDO $pdo, ?int $id, array $in): array
{
    $errors = [];
    $existing = $id ? access_load_role($pdo, $id) : null;
    if ($id && !$existing) {
        return [null, ['That role no longer exists.']];
    }
    if ($existing && (int)$existing['is_owner'] === 1) {
        return [null, ['The Owner role is locked.']];
    }
    $builtin = $existing && (int)$existing['is_builtin'] === 1;

    $name = trim((string)($in['name'] ?? ''));
    $desc = trim((string)($in['description'] ?? ''));
    // A built-in role keeps its portal and branch rule (users.role decides who holds it).
    $portal = $builtin ? $existing['portal'] : (string)($in['portal'] ?? 'office');
    if (!in_array($portal, ['office', 'teacher', 'student'], true)) {
        $portal = 'office';
    }
    if ($builtin) {
        $branchRule = $existing['branch_rule'];
    } elseif ($portal === 'teacher') {
        $branchRule = 'chosen';
    } elseif ($portal === 'student') {
        $branchRule = 'own';
    } else {
        $branchRule = ($in['branch_rule'] ?? '') === 'chosen' ? 'chosen' : 'all';
    }

    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
        $errors[] = 'Give the role a name (2 to 80 characters).';
    }
    if (mb_strlen($desc) > 255) {
        $errors[] = 'Keep the description under 255 characters.';
    }
    $dupe = $pdo->prepare("SELECT id FROM roles WHERE name = :n AND id <> :id LIMIT 1");
    $dupe->execute(['n' => $name, 'id' => (int)$id]);
    if ($dupe->fetchColumn() !== false) {
        $errors[] = 'Another role already has that name.';
    }

    [$areas, $actions] = access_clean_role_input($portal, (array)($in['levels'] ?? []), (array)($in['ticks'] ?? []));
    $errors = array_merge($errors, access_escalation_problems($areas, $actions));
    if ($p = access_every_branch_problem($portal, $branchRule)) {
        $errors[] = $p;
    }
    if ($errors) {
        return [null, $errors];
    }

    $pdo->beginTransaction();
    try {
        if ($existing) {
            $pdo->prepare("UPDATE roles SET name = :n, description = :d, portal = :p, branch_rule = :b WHERE id = :id")
                ->execute(['n' => $name, 'd' => $desc, 'p' => $portal, 'b' => $branchRule, 'id' => $id]);
            $pdo->prepare("DELETE FROM role_areas WHERE role_id = :id")->execute(['id' => $id]);
            $pdo->prepare("DELETE FROM role_actions WHERE role_id = :id")->execute(['id' => $id]);
        } else {
            $pdo->prepare("INSERT INTO roles (name, description, portal, branch_rule) VALUES (:n, :d, :p, :b)")
                ->execute(['n' => $name, 'd' => $desc, 'p' => $portal, 'b' => $branchRule]);
            $id = (int)$pdo->lastInsertId();
        }
        $ia = $pdo->prepare("INSERT INTO role_areas (role_id, area_key, level) VALUES (:r, :a, :l)");
        foreach ($areas as $a => $l) {
            $ia->execute(['r' => $id, 'a' => $a, 'l' => $l]);
        }
        $it = $pdo->prepare("INSERT INTO role_actions (role_id, action_key) VALUES (:r, :a)");
        foreach ($actions as $a) {
            $it->execute(['r' => $id, 'a' => $a]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return [null, ['Could not save the role. Please try again.']];
    }

    access_bump_roles_version($pdo);
    $after = access_role_summary($areas, $actions);
    if ($existing) {
        $before = access_role_summary($existing['areas'], $existing['actions']);
        $renamed = $existing['name'] !== $name ? ' (renamed from "' . $existing['name'] . '")' : '';
        audit_log('ROLE_UPDATE', 'ACCESS', 'Edited the role "' . $name . '"' . $renamed, [
            'entity' => ['role', (int)$id, $name],
            'changes' => $before === $after && $renamed === '' ? [] : array_values(array_filter([
                $renamed !== '' ? ['Name', $existing['name'], $name] : null,
                $before !== $after ? ['What it can do', $before, $after] : null,
            ])),
        ]);
    } else {
        audit_log('ROLE_CREATE', 'ACCESS', 'Made the role "' . $name . '" (' . $portal . ' portal)', [
            'entity' => ['role', (int)$id, $name],
            'changes' => [['What it can do', '—', $after]],
        ]);
    }
    return [$id, []];
}

/** Copy a role as a new, non-built-in role. Returns [newId|null, errors]. */
function access_duplicate_role(PDO $pdo, int $id): array
{
    $role = access_load_role($pdo, $id);
    if (!$role) {
        return [null, ['That role no longer exists.']];
    }
    if ($role['portal'] === 'none') {
        return [null, ['This role has no portal to copy.']];
    }
    $base = mb_substr('Copy of ' . $role['name'], 0, 70);
    $name = $base;
    $n = 2;
    $q = $pdo->prepare("SELECT 1 FROM roles WHERE name = :n");
    while (true) {
        $q->execute(['n' => $name]);
        if ($q->fetchColumn() === false) {
            break;
        }
        $name = $base . ' (' . $n++ . ')';
    }
    return access_save_role($pdo, null, [
        'name' => $name, 'description' => $role['description'],
        'portal' => $role['portal'], 'branch_rule' => $role['branch_rule'] === 'all' ? 'all' : 'chosen',
        'levels' => $role['areas'], 'ticks' => $role['actions'],
    ]);
}

/** Delete a custom role nobody holds. Returns errors. */
function access_delete_role(PDO $pdo, int $id): array
{
    foreach (access_list_roles($pdo) as $r) {
        if ((int)$r['id'] !== $id) {
            continue;
        }
        if ((int)$r['is_builtin'] === 1) {
            return ["Built-in roles can't be deleted."];
        }
        if ((int)$r['user_count'] > 0) {
            return ['Move the ' . (int)$r['user_count'] . ' user(s) who have this role to another role first.'];
        }
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM role_areas WHERE role_id = :id")->execute(['id' => $id]);
        $pdo->prepare("DELETE FROM role_actions WHERE role_id = :id")->execute(['id' => $id]);
        $pdo->prepare("DELETE FROM roles WHERE id = :id")->execute(['id' => $id]);
        $pdo->commit();
        access_bump_roles_version($pdo);
        audit_log('ROLE_DELETE', 'ACCESS', 'Deleted the role "' . $r['name'] . '"', [
            'entity' => ['role', $id, $r['name']],
            'changes' => [['Role', $r['name'], 'Deleted']],
        ]);
        return [];
    }
    return ['That role no longer exists.'];
}

/** What the role editor's live preview needs (page list + catalogue). */
function access_preview_payload(): array
{
    $pages = [];
    foreach (access_registry() as $page => $e) {
        $pages[] = ['page' => $page, 'label' => $e['label'], 'any' => $e['any']];
    }
    $areas = [];
    foreach (access_areas() as $k => $d) {
        $areas[$k] = ['label' => $d['label'], 'portal' => $d['portal']];
    }
    $actions = [];
    foreach (access_actions() as $k => $d) {
        $actions[$k] = ['area' => $d['area'], 'label' => $d['label'], 'min' => $d['min']];
    }
    return ['pages' => $pages, 'areas' => $areas, 'actions' => $actions];
}

/* =========================
   Phase 3: switching areas to the new rules, one at a time
   app_settings.access_live_areas = comma list of areas on the NEW rules.
   Empty (the default) = everything on the old rules, exactly as before.

   For a live area:
     1. Pages: access_enforce_live_page() (run from auth.php) blocks a page
        the new model denies, when EVERY area its registry entry names is live.
     2. Old checks: role_can() asks access_legacy_override(), so can() and
        require_permission() for that area's old module follow the new levels
        (menus, buttons and page guards alike).
     3. In-page sensitive actions: access_tick() (approve registrations,
        review proofs, assign other teachers, edit others' times...).
   Hard-coded role gates (e.g. "super admin only") still apply on top until
   phase 5, so the new model can't yet open those pages to more roles.
   Emergency rollback: set access_live_areas to '' (or switch areas back on
   the Roles & permissions page).
========================= */

/** Areas currently on the new rules. */
function access_live_areas(): array
{
    static $live = null;
    if ($live !== null) {
        return $live;
    }
    try {
        $pdo = (new Database())->connect();
        $raw = (string)get_app_setting($pdo, 'access_live_areas', '');
    } catch (Throwable $e) {
        $raw = '';
    }
    $known = access_areas();
    return $live = array_values(array_filter(array_map('trim', explode(',', $raw)), fn($a) => isset($known[$a])));
}

function access_area_is_live(string $area): bool
{
    // People with extra roles always use the new rules: the old matrix only
    // knows one role per person (phase 4).
    return access_is_multi_role() || in_array($area, access_live_areas(), true);
}

/** True when any area is on the new rules for the signed-in user. */
function access_any_live(): bool
{
    return access_is_multi_role() || (bool)access_live_areas();
}

/** Switch one area to the new rules ($live) or back. Audited. */
function access_set_area_live(PDO $pdo, string $area, bool $live): void
{
    $areas = access_live_areas();
    $areas = $live ? array_values(array_unique(array_merge($areas, [$area]))) : array_values(array_diff($areas, [$area]));
    set_app_setting($pdo, 'access_live_areas', implode(',', $areas));
    audit_log($live ? 'ACCESS_AREA_LIVE' : 'ACCESS_AREA_OLD', 'ACCESS',
        (access_areas()[$area]['label'] ?? $area) . ($live ? ' switched to the new permission rules' : ' switched back to the old permission rules'));
}

/** Areas a registry entry names (via 'area:level' and '@action' tokens). */
function access_entry_areas(array $entry): array
{
    $areas = [];
    foreach ($entry['any'] as $tok) {
        if ($tok === 'open' || strncmp($tok, 'portal:', 7) === 0) {
            continue;
        }
        $areas[] = $tok[0] === '@' ? (access_actions()[substr($tok, 1)]['area'] ?? '?') : explode(':', $tok)[0];
    }
    return array_values(array_unique($areas));
}

/** A page is on the new rules when every area it names is live. */
function access_page_is_live(array $entry): bool
{
    $areas = access_entry_areas($entry);
    if (!$areas) {
        return false;
    }
    foreach ($areas as $a) {
        if (!access_area_is_live($a)) {
            return false;
        }
    }
    return true;
}

/** Called from auth.php for signed-in requests. Never throws; does nothing while no area is live. */
function access_enforce_live_page(): void
{
    try {
        if (PHP_SAPI === 'cli' || empty($_SESSION['user_id']) || !access_any_live()) {
            return;
        }
        $page = access_page_key();
        // While logged in as someone else, the Owner must still reach this
        // page to return or switch: it checks the real Owner behind the
        // session itself, which the signed-in person's rules can't see.
        if ($page === 'modules/admin/impersonate.php' && !empty($_SESSION['impersonator_id'])) {
            return;
        }
        $entry = $page !== null ? (access_registry()[$page] ?? null) : null;
        if ($entry === null || !access_page_is_live($entry) || access_page_verdict($page)[0]) {
            return;
        }
    } catch (Throwable $e) {
        return; // fail open to the old checks, which still run in the page
    }
    $wantsJson = stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false
        || !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'json') !== false;
    if ($wantsJson) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'You do not have access to this.']);
        exit;
    }
    redirect('index.php');
}

/**
 * Which new area/tick an old (module, action) check means for a legacy role.
 * Returns ['area', level] or ['@', action] or null (no equivalent: old logic).
 */
function access_legacy_equivalent(string $action, string $module, string $legacyRole): ?array
{
    $level = ['view' => 'view', 'create' => 'edit', 'edit' => 'edit', 'delete' => 'full'][$action] ?? null;
    if ($level === null) {
        return null;
    }
    if ($legacyRole === ROLE_ADMIN || $legacyRole === ROLE_BRANCH_ADMIN) {
        $area = [
            'module_users' => 'users', 'module_teachers' => 'teachers', 'module_students' => 'students',
            'module_branches' => 'setup', 'module_classes' => 'classes', 'module_online_classes' => 'classes',
            'module_packages' => 'prices', 'module_attendance' => 'attendance', 'module_billing' => 'billing',
            'module_reports' => 'reports', 'module_audit' => 'audit',
        ][$module] ?? null;
        if ($area === null) {
            return null;
        }
        $offered = access_areas()[$area]['levels'];
        return ['area', $area, in_array($level, $offered, true) ? $level : end($offered)];
    }
    if ($legacyRole === ROLE_TEACHER) {
        if ($module === 'module_students') {
            return $action === 'view' ? ['@', 'my_teaching.students'] : ['area', 'my_teaching', 'never'];
        }
        if (in_array($module, ['module_classes', 'module_online_classes', 'module_attendance'], true)) {
            return ['area', 'my_teaching', $level];
        }
        return null;
    }
    if ($legacyRole === ROLE_STUDENT) {
        if (in_array($module, ['module_classes', 'module_online_classes', 'module_billing'], true)) {
            return ['area', 'my_learning', $level === 'full' ? 'never' : $level];
        }
        return null;
    }
    return null;
}

/**
 * Called by role_can() for the signed-in user: the new model's answer when the
 * matching area is live, or null to use the old matrix.
 */
function access_legacy_override(string $action, string $module, string $legacyRole): ?bool
{
    try {
        if (!access_any_live()) {
            return null;
        }
        $eq = access_legacy_equivalent($action, $module, $legacyRole);
        if ($eq === null) {
            // Phase 5 lock: once every area is on the new rules the old matrix
            // no longer grants anything the new model has no word for.
            return access_phase5_active() ? false : null;
        }
        if ($eq[0] === '@') {
            $area = access_actions()[$eq[1]]['area'];
            return access_area_is_live($area) ? can_action($eq[1]) : null;
        }
        [, $area, $level] = $eq;
        if (!access_area_is_live($area)) {
            return null;
        }
        return $level !== 'never' && can_area($area, $level);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * In-page sensitive action: the tick when its area is live, otherwise
 * $legacyAllowed (what the page allowed before).
 */
function access_tick(string $action, bool $legacyAllowed = true): bool
{
    $def = access_actions()[$action] ?? null;
    if ($def === null || !access_area_is_live($def['area'])) {
        return $legacyAllowed;
    }
    return can_action($action);
}

/** Differences logged in the last $days days, per area (sum of hits). */
function access_recent_mismatches_by_area(PDO $pdo, int $days = 7): array
{
    $out = [];
    $q = $pdo->prepare("SELECT page, SUM(hits) h FROM access_mismatches WHERE last_seen >= NOW() - INTERVAL :d DAY GROUP BY page");
    $q->bindValue(':d', $days, PDO::PARAM_INT);
    $q->execute();
    $reg = access_registry();
    foreach ($q->fetchAll() as $r) {
        $areas = isset($reg[$r['page']]) ? access_entry_areas($reg[$r['page']]) : ['(not in page list)'];
        foreach ($areas as $a) {
            $out[$a] = ($out[$a] ?? 0) + (int)$r['h'];
        }
    }
    return $out;
}

/* =========================
   Phase 4: several roles per person, portal switcher
   A person's HOME role is users.role (set at sign-in). They may also hold
   EXTRA roles (user_roles), at most one per portal, e.g. a teacher who also
   works the front desk. The session acts in one portal at a time:
     office  → $_SESSION['role'] = ADMIN (role covers all branches) or
               BRANCH_ADMIN (its chosen branches, $_SESSION['access_branches'])
     teacher → TEACHER, student → STUDENT
   so every existing page, menu and branch filter keeps working unchanged.
   Anyone with an extra role always uses the new rules (access_area_is_live).
   Limits for now: one role per portal; an office extra role covers all
   branches or ONE branch (the branch-scoped pages take a single branch).
========================= */

/** Portal a legacy role belongs to, or null (PARENT). */
function access_portal_of_legacy(string $role): ?string
{
    if (in_array($role, [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_BRANCH_ADMIN], true)) {
        return 'office';
    }
    return [ROLE_TEACHER => 'teacher', ROLE_STUDENT => 'student'][$role] ?? null;
}

/** The signed-in person's home role (main role at sign-in). */
function access_home_role(): string
{
    $home = $_SESSION['access_home'] ?? null;
    if (is_array($home) && (int)($home['user_id'] ?? 0) === (int)($_SESSION['user_id'] ?? -1)) {
        return (string)$home['role'];
    }
    return (string)($_SESSION['role'] ?? '');
}

/** Set by access_resolve_session(): does the signed-in person hold extra roles? */
function access_is_multi_role(?bool $set = null): bool
{
    static $multi = false;
    if ($set !== null) {
        $multi = $set;
    }
    return $multi;
}

/** A person's extra roles: user_role_id, role row fields, branch_ids[]. */
function access_user_extra_roles(PDO $pdo, int $userId): array
{
    $q = $pdo->prepare("
        SELECT ur.id AS user_role_id, r.*
        FROM user_roles ur JOIN roles r ON r.id = ur.role_id
        WHERE ur.user_id = :uid AND ur.is_home = 0
        ORDER BY FIELD(r.portal, 'office', 'teacher', 'student')
    ");
    $q->execute(['uid' => $userId]);
    $rows = $q->fetchAll();
    $b = $pdo->prepare("SELECT branch_id FROM user_role_branches WHERE user_role_id = :id");
    foreach ($rows as &$r) {
        $b->execute(['id' => (int)$r['user_role_id']]);
        $r['branch_ids'] = array_map('intval', $b->fetchAll(PDO::FETCH_COLUMN));
    }
    return $rows;
}

/**
 * Runs on every signed-in request (auth.php). For a person with no extra
 * roles it only makes sure the session role is their home role. Otherwise it
 * sets the session role for the portal they are acting in.
 */
function access_resolve_session(): void
{
    try {
        if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) {
            return;
        }
        $uid = (int)$_SESSION['user_id'];
        $home = $_SESSION['access_home'] ?? null;
        // New sign-in, "log in as", or someone else changed the session role:
        // the role in the session is the home role.
        if (!is_array($home) || (int)$home['user_id'] !== $uid
            || ($_SESSION['role'] ?? null) !== ($_SESSION['access_applied_role'] ?? null)) {
            $_SESSION['access_home'] = ['user_id' => $uid, 'role' => (string)($_SESSION['role'] ?? '')];
            unset($_SESSION['access_portal'], $_SESSION['access_branch'], $_SESSION['access_branches']);
        }
        $homeRole = (string)$_SESSION['access_home']['role'];

        $pdo = (new Database())->connect();
        access_bootstrap($pdo);

        // Re-read the account on every request, so locking, deleting or
        // changing someone's role takes effect at once, not at their next
        // sign-in. A locked or deleted account is signed out here; the page's
        // require_login() then sends them to the sign-in page.
        $st = $pdo->prepare("SELECT status FROM users WHERE id = :id LIMIT 1");
        $st->execute(['id' => $uid]);
        $status = $st->fetchColumn();
        if ($status === false || $status !== STATUS_ACTIVE) {
            $_SESSION = [];
            session_regenerate_id(true);
            return;
        }
        $dbHome = access_user_home_role($pdo, $uid);
        if ($dbHome !== '' && $dbHome !== $homeRole) {
            $_SESSION['role'] = $dbHome;
            $_SESSION['access_home'] = ['user_id' => $uid, 'role' => $dbHome];
            unset($_SESSION['access_portal'], $_SESSION['access_branch'], $_SESSION['access_branches']);
            $homeRole = $dbHome;
        }
        $extras = access_user_extra_roles($pdo, $uid);

        $role = $homeRole;
        $branch = null;
        $portal = access_portal_of_legacy($homeRole);
        if ($extras) {
            access_is_multi_role(true);
            $portals = access_session_portals($homeRole, $extras);
            $want = $_SESSION['access_portal'] ?? $portals[0];
            $portal = in_array($want, $portals, true) ? $want : $portals[0];
            if ($portal !== access_portal_of_legacy($homeRole)) {
                foreach ($extras as $x) {
                    if ($x['portal'] !== $portal) {
                        continue;
                    }
                    if ($portal === 'office') {
                        if ($x['branch_rule'] === 'all') {
                            $role = ROLE_ADMIN;
                        } else {
                            $role = ROLE_BRANCH_ADMIN;
                            // Every branch of the role ([] = none: sees nothing).
                            $branch = array_values(array_map('intval', $x['branch_ids']));
                        }
                    } else {
                        $role = $portal === 'teacher' ? ROLE_TEACHER : ROLE_STUDENT;
                    }
                    break;
                }
            }
        }
        $_SESSION['access_portal'] = $portal;
        $_SESSION['role'] = $role;
        $_SESSION['access_applied_role'] = $role;
        if ($branch !== null) {
            $_SESSION['access_branches'] = $branch;
            $_SESSION['access_branch'] = (int)($branch[0] ?? 0); // first one, for older readers
        } else {
            unset($_SESSION['access_branch'], $_SESSION['access_branches']);
        }
    } catch (Throwable $e) {
        // Leave the session as it was: the person keeps their home role.
    }
}

/** Portals the person can switch between, highest first. */
function access_session_portals(string $homeRole, array $extras): array
{
    $have = [];
    if ($p = access_portal_of_legacy($homeRole)) {
        $have[$p] = true;
    }
    foreach ($extras as $x) {
        $have[$x['portal']] = true;
    }
    return array_values(array_filter(['office', 'teacher', 'student'], fn($p) => isset($have[$p])));
}

/** Branch an office extra role is acting at, or null (not acting via one). */
function access_session_branch(): ?int
{
    return isset($_SESSION['access_branch']) && ($_SESSION['access_portal'] ?? '') === 'office'
        ? (int)$_SESSION['access_branch'] : null;
}

/**
 * Branches an office extra role is acting at (one or several), or null when
 * the session is not acting through one. [] = the role has no branch.
 */
function access_session_branches(): ?array
{
    if (($_SESSION['access_portal'] ?? '') !== 'office') {
        return null;
    }
    if (isset($_SESSION['access_branches']) && is_array($_SESSION['access_branches'])) {
        return array_values(array_filter(array_map('intval', $_SESSION['access_branches'])));
    }
    if (isset($_SESSION['access_branch'])) {
        return (int)$_SESSION['access_branch'] > 0 ? [(int)$_SESSION['access_branch']] : [];
    }
    return null;
}

/** Name of the extra role the session is acting through, or null (home role). */
function access_acting_role_name(): ?string
{
    if (!access_is_multi_role() || empty($_SESSION['user_id'])) {
        return null;
    }
    if (($_SESSION['access_portal'] ?? null) === access_portal_of_legacy(access_home_role())) {
        return null;
    }
    try {
        $pdo = (new Database())->connect();
        foreach (access_user_extra_roles($pdo, (int)$_SESSION['user_id']) as $x) {
            if ($x['portal'] === ($_SESSION['access_portal'] ?? '')) {
                return $x['name'];
            }
        }
    } catch (Throwable $e) {
    }
    return null;
}

/** Portals the signed-in person can switch to (for the sidebar). */
function access_switchable_portals(): array
{
    if (!access_is_multi_role() || empty($_SESSION['user_id'])) {
        return [];
    }
    try {
        $pdo = (new Database())->connect();
        return access_session_portals(access_home_role(), access_user_extra_roles($pdo, (int)$_SESSION['user_id']));
    } catch (Throwable $e) {
        return [];
    }
}

/** Who may give extra roles: the switch on, and Edit on User accounts. */
function access_can_assign_roles(): bool
{
    try {
        return !empty(get_feature_flags()['feature_roles_editor']) && can_area('users', 'edit');
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Roles the signed-in person could give $target (a users row) as an extra
 * role now: not Owner, a portal the target doesn't have yet, no escalation,
 * teacher portal only with a teacher profile, no student-portal extras.
 */
function access_assignable_roles(PDO $pdo, array $target): array
{
    $taken = access_session_portals(access_target_home_role($pdo, $target), access_user_extra_roles($pdo, (int)$target['id']));
    $hasTeacher = (bool)$pdo->query("SELECT 1 FROM teachers WHERE user_id = " . (int)$target['id'] . " LIMIT 1")->fetchColumn();
    $out = [];
    foreach (access_list_roles($pdo) as $r) {
        if ((int)$r['is_owner'] === 1 || in_array($r['portal'], $taken, true) || in_array($r['portal'], ['student', 'none'], true)) {
            continue;
        }
        if ($r['portal'] === 'teacher' && !$hasTeacher) {
            continue;
        }
        if (access_every_branch_problem($r['portal'], $r['branch_rule'])) {
            continue;
        }
        // Someone who looks after only some branches gives teacher roles
        // only, the same as they can only create teacher and student accounts:
        // no handing out office access, not even a copy of their own.
        if ($r['portal'] === 'office' && access_assignable_branch_ids() !== null) {
            continue;
        }
        $full = access_load_role($pdo, (int)$r['id']);
        if (access_escalation_problems($full['areas'], $full['actions'])) {
            continue;
        }
        $out[] = $r;
    }
    return $out;
}

/**
 * Does $target hold a second role the signed-in person could not give
 * themselves? Then they may not open or change that account (a password
 * reset would hand them the role). Returns a problem or ''. The Owner is
 * never limited.
 */
function access_target_extra_role_problem(PDO $pdo, array $target): string
{
    if (current_user_role() === ROLE_SUPER_ADMIN || (int)($target['id'] ?? 0) <= 0
        || (int)$target['id'] === (int)($_SESSION['user_id'] ?? 0)) {
        return '';
    }
    try {
        $extras = access_user_extra_roles($pdo, (int)$target['id']);
    } catch (Throwable $e) {
        return '';
    }
    $allowed = access_assignable_branch_ids();
    foreach ($extras as $x) {
        if ($x['portal'] !== 'office') {
            continue;
        }
        $full = access_load_role($pdo, (int)$x['id']);
        if (access_every_branch_problem($x['portal'], $x['branch_rule'])
            || ($allowed !== null && array_diff($x['branch_ids'], $allowed))
            || ($full && access_escalation_problems($full['areas'], $full['actions']))) {
            return 'This person also has the office role "' . $x['name'] . '", which gives more than you have, so only someone above that can change their account.';
        }
    }
    return '';
}

/** Main role of a users row ($target['home_role'] if the query added it). */
function access_target_home_role(PDO $pdo, array $target): string
{
    return (string)($target['home_role'] ?? access_user_home_role($pdo, (int)$target['id']));
}

/** Branches the signed-in person may give an office role at (null = any). */
function access_assignable_branch_ids(): ?array
{
    return access_branch_ids('users', 'edit');
}

/**
 * An office role that covers every branch can only be given, taken away or
 * made by someone who looks after every branch themselves; otherwise a branch
 * manager could hand out access to other branches. Returns a problem or ''.
 */
function access_every_branch_problem(string $portal, string $branchRule): string
{
    if ($portal === 'office' && $branchRule === 'all' && access_assignable_branch_ids() !== null) {
        return 'Only someone who works at every branch can give, take away or make a role for every branch.';
    }
    return '';
}

/**
 * Signed in through a second role rather than their main role? The session
 * role is then only a portal marker (an every-branch office second role shows
 * as ADMIN), not the built-in role's full rights, so such a session never
 * creates, promotes or changes office admin accounts.
 */
function access_acting_via_extra_role(): bool
{
    return access_is_multi_role()
        && isset($_SESSION['access_portal'])
        && $_SESSION['access_portal'] !== access_portal_of_legacy(access_home_role());
}

/** Checks shared by add/remove. Returns an error or ''. */
function access_assignment_guard(array $target): string
{
    if (!access_can_assign_roles()) {
        return 'You can\'t change people\'s roles.';
    }
    if ((int)$target['id'] === (int)($_SESSION['user_id'] ?? 0)) {
        return 'You can\'t change your own roles. Ask someone else to do it.';
    }
    if (access_target_home_role((new Database())->connect(), $target) === ROLE_SUPER_ADMIN) {
        return 'The owner account already has every permission.';
    }
    return '';
}

/** Give $target an extra role (an office role at one or several branches). Returns errors. */
function access_add_user_role(PDO $pdo, array $target, int $roleId, array $branchIds = []): array
{
    if ($err = access_assignment_guard($target)) {
        return [$err];
    }
    $role = null;
    foreach (access_assignable_roles($pdo, $target) as $r) {
        if ((int)$r['id'] === $roleId) {
            $role = $r;
        }
    }
    if (!$role) {
        return ['That role can\'t be given to this person (they may already have a second role, or it gives more than you have).'];
    }
    $branches = [];
    $branchName = '';
    if ($role['portal'] === 'office' && $role['branch_rule'] === 'chosen') {
        $allowed = access_assignable_branch_ids();
        $branches = array_values(array_unique(array_filter(array_map('intval', $branchIds))));
        sort($branches);
        if (!$branches) {
            return ['Choose at least one branch.'];
        }
        $names = [];
        $exists = $pdo->prepare("SELECT branch_name FROM branches WHERE id = :id");
        foreach ($branches as $b) {
            $exists->execute(['id' => $b]);
            $n = $exists->fetchColumn();
            if ($n === false || ($allowed !== null && !in_array($b, $allowed, true))) {
                return ['Choose branches you look after.'];
            }
            $names[] = (string)$n;
        }
        $branchName = implode(', ', $names);
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO user_roles (user_id, role_id, created_by) VALUES (:u, :r, :by)")
            ->execute(['u' => (int)$target['id'], 'r' => $roleId, 'by' => (int)($_SESSION['user_id'] ?? 0) ?: null]);
        $urId = (int)$pdo->lastInsertId();
        foreach ($branches as $b) {
            $pdo->prepare("INSERT INTO user_role_branches (user_role_id, branch_id) VALUES (:ur, :b)")->execute(['ur' => $urId, 'b' => $b]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['Could not add the role. Please try again.'];
    }
    access_bump_roles_version($pdo);
    audit_log('USER_ROLE_ADD', 'ACCESS', 'Gave ' . $target['full_name'] . ' the extra role "' . $role['name'] . '"'
        . ($branches ? ' at ' . $branchName : ''), [
        'entity' => ['user', (int)$target['id'], $target['full_name']],
        'changes' => [['Extra role', '—', $role['name'] . ($branches ? ' · ' . $branchName : '')]],
    ]);
    return [];
}

/** Take an extra role away. Returns errors. */
function access_remove_user_role(PDO $pdo, array $target, int $userRoleId): array
{
    if ($err = access_assignment_guard($target)) {
        return [$err];
    }
    foreach (access_user_extra_roles($pdo, (int)$target['id']) as $x) {
        if ((int)$x['user_role_id'] !== $userRoleId) {
            continue;
        }
        $full = access_load_role($pdo, (int)$x['id']);
        if (access_escalation_problems($full['areas'], $full['actions'])) {
            return ['You can only take away roles you could give.'];
        }
        if ($p = access_every_branch_problem($x['portal'], $x['branch_rule'])) {
            return [$p];
        }
        $allowed = access_assignable_branch_ids();
        if ($allowed !== null && array_diff($x['branch_ids'], $allowed)) {
            return ['That role is at a branch you don\'t look after.'];
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare("DELETE FROM user_role_branches WHERE user_role_id = :id")->execute(['id' => $userRoleId]);
            $pdo->prepare("DELETE FROM user_roles WHERE id = :id")->execute(['id' => $userRoleId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            return ['Could not take the role away. Please try again.'];
        }
        access_bump_roles_version($pdo);
        audit_log('USER_ROLE_REMOVE', 'ACCESS', 'Took the extra role "' . $x['name'] . '" away from ' . $target['full_name'], [
            'entity' => ['user', (int)$target['id'], $target['full_name']],
            'changes' => [['Extra role', $x['name'], '—']],
        ]);
        return [];
    }
    return ['That role was already removed.'];
}

/* =========================
   Shadow mode (phase 1–3)
========================= */

/** Called from redirect(): remembers where the request was sent and by whom. */
function access_shadow_note_redirect(string $path): void
{
    $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);
    // [0] = this function, [1] = redirect(), [2] = whoever called redirect().
    $GLOBALS['__access_redirect'] = [
        'path'   => ltrim($path, '/'),
        'caller' => $trace[2]['function'] ?? '',
    ];
}

/** Registered in auth.php. Compares old and new verdicts; never throws. */
function access_shadow_shutdown(?int $startUserId, ?string $startRole, ?string $startHome = null): void
{
    try {
        if (PHP_SAPI === 'cli' || $startUserId === null || $startRole === null || $startRole === '') {
            return;
        }
        // Signed in/out or "logged in as" mid-request: not comparable.
        if ((int)($_SESSION['user_id'] ?? 0) !== $startUserId || current_user_role() !== $startRole) {
            return;
        }
        $page = access_page_key();
        if ($page === null) {
            return;
        }
        $entry = access_registry()[$page] ?? null;
        if ($entry !== null && in_array('open', $entry['any'], true)) {
            return; // no page-level check, old or new
        }

        $pdo = (new Database())->connect();
        if (get_app_setting($pdo, 'access_shadow', '1') === '0') {
            return;
        }

        // Old verdict: did an access check turn the request away?
        $r = $GLOBALS['__access_redirect'] ?? null;
        if ($r !== null) {
            $caller = $r['caller'];
            if ($caller === 'require_feature' || $caller === 'access_require_roles_editor') {
                return; // feature switch: unchanged in the new model
            }
            if (in_array($caller, ['require_branch_access', 'require_payment_branch_access', 'require_student_branch_access', 'require_login'], true)) {
                return; // record-level branch check (phase 3), or not signed in
            }
        }
        $denyTargets = array_merge(['index.php', 'login.php', dashboard_path_by_role($startRole)], $entry['old_deny_to'] ?? []);
        $oldDenied = ($r !== null && in_array(strtok($r['path'], '?'), $denyTargets, true))
            || http_response_code() === 403;

        [$newAllowed, $reason] = access_page_verdict($page, access_effective($startUserId, $startHome ?? $startRole));

        if ($newAllowed === !$oldDenied) {
            return;
        }
        $pdo->prepare("
            INSERT INTO access_mismatches (page, role, method, old_verdict, new_verdict, new_reason, last_user_id)
            VALUES (:p, :r, :m, :o, :n, :why, :u)
            ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = CURRENT_TIMESTAMP,
                new_reason = VALUES(new_reason), last_user_id = VALUES(last_user_id)
        ")->execute([
            'p' => substr($page, 0, 190), 'r' => $startRole, 'm' => substr($_SERVER['REQUEST_METHOD'] ?? 'GET', 0, 8),
            'o' => $oldDenied ? 'deny' : 'allow', 'n' => $newAllowed ? 'allow' : 'deny',
            'why' => substr($reason, 0, 255), 'u' => $startUserId,
        ]);
    } catch (Throwable $e) {
        // Shadow mode must never affect a real request.
    }
}
