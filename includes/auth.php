<?php

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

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

function login_user($username, $password)
{
    require_once __DIR__ . '/../config/database.php';

    $db = new Database();
    $pdo = $db->connect();

    $stmt = $pdo->prepare("
        SELECT 
            id,
            username,
            password,
            full_name,
            role,
            status,
            failed_login_attempts,
            locked_until
        FROM users
        WHERE username = :username
        LIMIT 1
    ");

    $stmt->execute([
        'username' => $username
    ]);

    $user = $stmt->fetch();

    if (!$user) {
        audit_log('LOGIN_FAILED', 'AUTH', 'Login failed. Username not found: ' . $username);
        return false;
    }

    if ($user['status'] !== 'ACTIVE') {
        audit_log('LOGIN_FAILED', 'AUTH', 'Login failed. Account inactive: ' . $username);
        return false;
    }

    if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
        audit_log('LOGIN_LOCKED', 'AUTH', 'Login blocked. Account locked: ' . $username);
        return false;
    }

    if (!password_verify($password, $user['password'])) {
        $failedAttempts = (int)$user['failed_login_attempts'] + 1;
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
            'Login failed for username ' . $username . '. Failed attempts: ' . $failedAttempts
        );

        return false;
    }

    $resetStmt = $pdo->prepare("
        UPDATE users
        SET 
            failed_login_attempts = 0,
            locked_until = NULL,
            last_login = NOW()
        WHERE id = :id
    ");

    $resetStmt->execute([
        'id' => $user['id']
    ]);

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role'] = $user['role'];

    audit_log('LOGIN_SUCCESS', 'AUTH', 'User logged in successfully: ' . $username);

    return true;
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