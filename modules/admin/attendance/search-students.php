<?php
/**
 * AJAX endpoint: search ACTIVE students by name or code, for the walk-in
 * "Add a student" search box on the attendance register. Read-only, so no
 * CSRF token is required (nothing state-changing happens here).
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    http_response_code(403);
    echo json_encode([]);
    exit;
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$q = trim($_GET['q'] ?? '');
if (mb_strlen($q) < 2) {
    echo json_encode([]);
    exit;
}

$stmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.status = 'ACTIVE'
      AND (u.full_name LIKE :q1 OR s.student_code LIKE :q2)
    ORDER BY u.full_name
    LIMIT 10
");
$like = '%' . $q . '%';
$stmt->execute(['q1' => $like, 'q2' => $like]);

echo json_encode($stmt->fetchAll());
