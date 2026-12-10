<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/access.php';

if (session_status() === PHP_SESSION_NONE) {
    // Detect HTTPS (directly or behind a TLS-terminating proxy) so the Secure
    // flag is set in production but local HTTP development still works.
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

    // Reject session ids the server never issued (anti session-fixation).
    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,        // not readable by JavaScript (mitigates XSS cookie theft)
        'samesite' => 'Lax',       // not sent on cross-site POSTs (defence-in-depth vs CSRF)
        'secure'   => $isHttps,    // only sent over HTTPS in production
    ]);

    session_start();
}

// Permission redesign, phase 1: after each signed-in request, compare the old
// checks' verdict with the new model's and log disagreements. Changes nothing.
// Phase 4: work out which portal / role the session is acting in (people with
// extra roles). A no-op for everyone else.
access_resolve_session();

register_shutdown_function(
    'access_shadow_shutdown',
    isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
    $_SESSION['role'] ?? null,
    isset($_SESSION['user_id']) ? access_home_role() : null
);

// Phase 3: pages whose areas were switched to the new rules are checked here.
// Does nothing while no area is switched (app_settings.access_live_areas).
access_enforce_live_page();

function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

function current_user_role(): ?string
{
    return $_SESSION['role'] ?? null;
}

function require_login(): void
{
    if (!is_logged_in()) {
        redirect('login.php');
    }
}

function login_user(string $usernameOrEmail, string $password): array
{
    $db = new Database();
    $pdo = $db->connect();

    $sql = "
        SELECT 
            id,
            username,
            email,
            password_hash,
            full_name,
            status,
            last_login,
            failed_login_attempts,
            locked_until
        FROM users
        WHERE username = :username
           OR email = :email
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'username' => $usernameOrEmail,
        'email' => $usernameOrEmail
    ]);

    $user = $stmt->fetch();

    if (!$user) {
        audit_log('LOGIN_FAILED', 'AUTH', 'Login failed. Username/email not found: ' . $usernameOrEmail);

        return [
            'success' => false,
            'message' => 'Invalid username/email or password.'
        ];
    }

    if ($user['status'] !== STATUS_ACTIVE) {
        audit_log('LOGIN_FAILED', 'AUTH', 'Login failed. Account inactive: ' . $usernameOrEmail);

        return [
            'success' => false,
            'message' => 'Your account is not active. Please contact administrator.'
        ];
    }

    if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
        audit_log('LOGIN_LOCKED', 'AUTH', 'Login blocked. Account locked: ' . $usernameOrEmail);

        return [
            'success' => false,
            'message' => 'Your account is temporarily locked. Please try again later.'
        ];
    }

    if (!password_verify($password, $user['password_hash'])) {
        $failedAttempts = (int)($user['failed_login_attempts'] ?? 0) + 1;
        $lockedUntil = null;

        if ($failedAttempts >= 5) {
            $lockedUntil = date('Y-m-d H:i:s', strtotime('+15 minutes'));
        }

        $updateStmt = $pdo->prepare("
            UPDATE users
            SET 
                failed_login_attempts = :failed_login_attempts,
                locked_until = :locked_until
            WHERE id = :id
        ");

        $updateStmt->execute([
            'failed_login_attempts' => $failedAttempts,
            'locked_until' => $lockedUntil,
            'id' => $user['id']
        ]);

        audit_log(
            'LOGIN_FAILED',
            'AUTH',
            'Login failed for username/email ' . $usernameOrEmail . '. Failed attempts: ' . $failedAttempts
        );

        return [
            'success' => false,
            'message' => 'Invalid username/email or password.'
        ];
    }

    // The main role lives in user_roles (permission redesign, phase 5).
    $user['role'] = access_user_home_role($pdo, (int)$user['id']);
    if ($user['role'] === '') {
        audit_log('LOGIN_FAILED', 'AUTH', 'Login failed. Account has no role: ' . $usernameOrEmail);

        return [
            'success' => false,
            'message' => 'Your account is not set up yet. Please contact administrator.'
        ];
    }

    session_regenerate_id(true);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['role'] = $user['role'];

    $updateStmt = $pdo->prepare("
        UPDATE users
        SET 
            last_login = NOW(),
            failed_login_attempts = 0,
            locked_until = NULL
        WHERE id = :id
    ");

    $updateStmt->execute([
        'id' => $user['id']
    ]);

    audit_log('LOGIN_SUCCESS', 'AUTH', 'User logged in successfully: ' . $usernameOrEmail);

    return [
        'success' => true,
        'role' => $user['role']
    ];
}

function logout_user(): void
{
    if (isset($_SESSION['user_id'])) {
        audit_log('LOGOUT', 'AUTH', 'User logged out.');
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();
}