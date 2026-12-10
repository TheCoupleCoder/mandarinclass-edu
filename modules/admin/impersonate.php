<?php
/**
 * Super-admin "login as user" (impersonation) — hardened.
 *
 * Security model:
 *  - Must be logged in (require_login) and the request must be POST.
 *  - CSRF token enforced (enforce_csrf_protection).
 *  - Authorisation is re-derived from the DB every request: the action is only
 *    allowed if the *real* account behind this session is an ACTIVE SUPER_ADMIN
 *    (either the current user, or — while already impersonating — the stored
 *    impersonator). impersonator_id lives only in the server session, so it
 *    cannot be forged by the client.
 *  - Starting/switching into another account requires re-entering the super
 *    admin password (so a stolen/!fixated session still can't impersonate).
 *  - Cannot impersonate another SUPER_ADMIN.
 *  - Session id is regenerated on every identity change.
 *  - Every allowed and denied attempt is written to the audit log.
 */

require_once __DIR__ . '/../../includes/auth.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

function imp_load_user_by_id(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("SELECT id, username, full_name, email, " . access_home_role_sql('users.id') . " AS role, status, password_hash FROM users WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => $id]);
    return $stmt->fetch() ?: null;
}

function imp_load_active_user_by_login(PDO $pdo, string $login): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, username, full_name, email, " . access_home_role_sql('users.id') . " AS role, status
        FROM users
        WHERE (username = :login_u OR email = :login_e) AND status = 'ACTIVE'
        LIMIT 1
    ");
    $stmt->execute(['login_u' => $login, 'login_e' => $login]);
    return $stmt->fetch() ?: null;
}

function imp_apply_session(array $user): void
{
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['username']  = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['email']     = $user['email'];
    $_SESSION['role']      = $user['role'];
}

function imp_deny(string $reason): void
{
    audit_log('IMPERSONATE_DENIED', 'AUTH',
        'Blocked impersonation by user id ' . ($_SESSION['user_id'] ?? '?') .
        ' (' . (current_user_role() ?? 'none') . '): ' . $reason);
    http_response_code(403);
    render_error_page('Forbidden.', 403);
}

$action         = $_POST['action'] ?? 'start';
$impersonatorId = (int)($_SESSION['impersonator_id'] ?? 0);
$isSuper        = current_user_role() === ROLE_SUPER_ADMIN;

/* ---- Authorise: the real account behind this session must be an active super admin ---- */
$realSuperId = $isSuper ? (int)$_SESSION['user_id'] : $impersonatorId;
$realSuper   = $realSuperId > 0 ? imp_load_user_by_id($pdo, $realSuperId) : null;

if (!$realSuper || $realSuper['role'] !== ROLE_SUPER_ADMIN || $realSuper['status'] !== STATUS_ACTIVE) {
    imp_deny('not an active super admin context');
}

/* --------------------------- Return to super-admin --------------------------- */
if ($action === 'stop') {
    session_regenerate_id(true);
    imp_apply_session($realSuper);
    unset($_SESSION['impersonator_id'], $_SESSION['impersonator_name']);
    audit_log('IMPERSONATE_STOP', 'AUTH', 'Returned to super admin: ' . $realSuper['username']);
    redirect('modules/admin/dashboard.php');
}

/* --------------------------- Start / switch account -------------------------- */
$returnTo = $isSuper
    ? 'modules/admin/dashboard.php'
    : dashboard_path_by_role(current_user_role());

// Re-confirm the super admin password for any move INTO another account.
$confirmPassword = (string)($_POST['confirm_password'] ?? '');
if ($confirmPassword === '' || !password_verify($confirmPassword, (string)$realSuper['password_hash'])) {
    audit_log('IMPERSONATE_DENIED', 'AUTH', 'Wrong/empty super admin password for impersonation by ' . $realSuper['username']);
    redirect($returnTo . '?imp_error=' . rawurlencode('Super admin password is incorrect.'));
}

$login = trim($_POST['username'] ?? '');
if ($login === '') {
    redirect($returnTo . '?imp_error=' . rawurlencode('Please enter a username.'));
}

$target = imp_load_active_user_by_login($pdo, $login);
if (!$target) {
    redirect($returnTo . '?imp_error=' . rawurlencode('No active account found for "' . $login . '".'));
}

// Returning to your own account just ends impersonation.
if ((int)$target['id'] === $realSuperId) {
    session_regenerate_id(true);
    imp_apply_session($realSuper);
    unset($_SESSION['impersonator_id'], $_SESSION['impersonator_name']);
    redirect('modules/admin/dashboard.php');
}

// Never allow impersonating another super admin.
if ($target['role'] === ROLE_SUPER_ADMIN) {
    audit_log('IMPERSONATE_DENIED', 'AUTH', $realSuper['username'] . ' attempted to impersonate super admin ' . $target['username']);
    redirect($returnTo . '?imp_error=' . rawurlencode('You cannot log in as another super admin.'));
}

session_regenerate_id(true);
imp_apply_session($target);
$_SESSION['impersonator_id']   = $realSuperId;
$_SESSION['impersonator_name'] = $realSuper['full_name'] ?: $realSuper['username'];

audit_log(
    'IMPERSONATE_START',
    'AUTH',
    ($realSuper['full_name'] ?: $realSuper['username']) . ' started viewing the portal as ' . ($target['full_name'] ?? $target['username'])
    . ' (' . audit_words($target['role']) . ')',
    ['entity' => ['user', (int)$target['id'], $target['full_name'] ?? $target['username']]]
);

redirect(dashboard_path_by_role($target['role']));
