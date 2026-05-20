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

function login_user(string $usernameOrEmail, string $password): array
{
    $db = new Database();
    $pdo = $db->connect();

    $sql = "
        SELECT *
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
        return [
            'success' => false,
            'message' => 'Invalid username/email or password.'
        ];
    }

    if ($user['status'] !== STATUS_ACTIVE) {
        return [
            'success' => false,
            'message' => 'Your account is not active. Please contact administrator.'
        ];
    }

    if (!password_verify($password, $user['password_hash'])) {
        return [
            'success' => false,
            'message' => 'Invalid username/email or password.'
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
        SET last_login = NOW()
        WHERE id = :id
    ");

    $updateStmt->execute([
        'id' => $user['id']
    ]);

    return [
        'success' => true,
        'role' => $user['role']
    ];
}

function logout_user(): void
{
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