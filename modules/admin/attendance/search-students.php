<?php
/**
 * AJAX endpoint: search ACTIVE students by name or code, for the walk-in
 * "Add a student" search box on the attendance register. Read-only, so no
 * CSRF token is required (nothing state-changing happens here).
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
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
$classSessionId = (int)($_GET['class_session_id'] ?? 0);

// Branch admin: the walk-in search must not become a directory of every
// student in the company — restrict it to students based at their branch.
$scopeParams = [];
$scopeSql = is_branch_scoped()
    ? " AND s.id IN (SELECT student_id FROM student_branches WHERE 1 = 1"
        . branch_scope_sql('branch_id', $scopeParams) . ") "
    : '';
// A teacher: only students at the branches they teach at.
if (current_user_role() === ROLE_TEACHER) {
    $scopeSql = " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id IN
        (SELECT tb.branch_id FROM teacher_branches tb JOIN teachers t ON t.id = tb.teacher_id WHERE t.user_id = :scope_uid)) ";
    $scopeParams = ['scope_uid' => (int)($_SESSION['user_id'] ?? 0)];
}

// Browse mode (box clicked while empty): list the active students at the
// class's branch so the teacher can pick one without knowing the name — handy
// when nobody is booked yet. Online classes list every student in scope.
if (mb_strlen($q) < 2) {
    if ($classSessionId <= 0) {
        echo json_encode([]);
        exit;
    }
    $clsStmt = $pdo->prepare("
        SELECT c.branch_id, c.is_online
        FROM class_sessions cs
        INNER JOIN classes c ON c.id = cs.class_id
        WHERE cs.id = :id
        LIMIT 1
    ");
    $clsStmt->execute(['id' => $classSessionId]);
    $cls = $clsStmt->fetch();
    if (!$cls) {
        echo json_encode([]);
        exit;
    }

    $branchSql = '';
    $params = $scopeParams;
    if ((int)$cls['is_online'] !== 1 && (int)$cls['branch_id'] > 0) {
        $branchSql = " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id = :class_branch) ";
        $params['class_branch'] = (int)$cls['branch_id'];
    }

    $stmt = $pdo->prepare("
        SELECT s.id, s.student_code, u.full_name
        FROM students s
        INNER JOIN users u ON s.user_id = u.id
        WHERE s.status = 'ACTIVE'
          $branchSql
          $scopeSql
        ORDER BY u.full_name
        LIMIT 300
    ");
    $stmt->execute($params);
    echo json_encode($stmt->fetchAll());
    exit;
}

$stmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.status = 'ACTIVE'
      AND (u.full_name LIKE :q1 OR s.student_code LIKE :q2)
      $scopeSql
    ORDER BY u.full_name
    LIMIT 10
");
$like = '%' . $q . '%';
$stmt->execute(['q1' => $like, 'q2' => $like] + $scopeParams);

echo json_encode($stmt->fetchAll());
