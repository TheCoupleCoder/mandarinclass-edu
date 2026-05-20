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