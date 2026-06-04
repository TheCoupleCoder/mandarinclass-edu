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