<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/attendance/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_class_session_replacements_table($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$originalDate   = $_POST['original_date'] ?? '';
$action         = $_POST['action'] ?? '';

if ($classSessionId <= 0 || $originalDate === '') {
    redirect('modules/admin/attendance/index.php');
}

// Verify the session exists; teachers may only touch their own classes.
$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $teacherStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $sessStmt = $pdo->prepare("
        SELECT cs.id, c.id AS class_id
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid AND c.teacher_id = :tid
        LIMIT 1
    ");
    $sessStmt->execute(['sid' => $classSessionId, 'tid' => $teacher['id']]);
} else {
    $sessStmt = $pdo->prepare("
        SELECT cs.id, c.id AS class_id
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :sid
        LIMIT 1
    ");
    $sessStmt->execute(['sid' => $classSessionId]);
}

$sess = $sessStmt->fetch();

if (!$sess) {
    redirect('modules/admin/attendance/index.php');
}

$classId     = (int)$sess['class_id'];
$backUrl     = 'modules/admin/attendance/take.php?class_session_id=' . $classSessionId
    . '&date=' . rawurlencode($originalDate);

if ($action === 'remove') {
    $pdo->prepare("
        DELETE FROM class_session_replacements
        WHERE original_class_session_id = :sid AND original_date = :d
    ")->execute(['sid' => $classSessionId, 'd' => $originalDate]);

    audit_log('REPLACEMENT_REMOVED', 'ATTENDANCE',
        'Removed replacement for session ID ' . $classSessionId . ' (missed ' . $originalDate . ')');

    redirect($backUrl);
}

// ---- Schedule (create / update) a replacement ----
$replacementDate = $_POST['replacement_date'] ?? '';
$startTime       = $_POST['start_time'] ?? '';
$endTime         = $_POST['end_time'] ?? '';
$note            = trim($_POST['note'] ?? '');

$validDate = $replacementDate !== '' && strtotime($replacementDate) !== false;

if (!$validDate || $startTime === '' || $endTime === '') {
    redirect($backUrl . '&repl_error=1');
}

if ($startTime >= $endTime) {
    redirect($backUrl . '&repl_error=1');
}

$pdo->prepare("
    INSERT INTO class_session_replacements
        (class_id, original_class_session_id, original_date, replacement_date, start_time, end_time, note, created_by)
    VALUES (:cid, :sid, :odate, :rdate, :start, :end, :note, :uid)
    ON DUPLICATE KEY UPDATE
        replacement_date = VALUES(replacement_date),
        start_time       = VALUES(start_time),
        end_time         = VALUES(end_time),
        note             = VALUES(note)
")->execute([
    'cid'   => $classId,
    'sid'   => $classSessionId,
    'odate' => $originalDate,
    'rdate' => $replacementDate,
    'start' => $startTime,
    'end'   => $endTime,
    'note'  => $note,
    'uid'   => $_SESSION['user_id'] ?? null,
]);

audit_log('REPLACEMENT_SCHEDULED', 'ATTENDANCE',
    'Scheduled replacement for session ID ' . $classSessionId . ' (missed ' . $originalDate
    . ') on ' . $replacementDate);

redirect($backUrl);
