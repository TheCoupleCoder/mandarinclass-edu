<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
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

// Verify the session exists; teachers may only touch classes at a branch they're
// assigned to (teacher_branches) — classes no longer have one fixed teacher.
$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $teacherStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        render_error_page('Teacher profile not found.', 404);
    }
}

$sessStmt = $pdo->prepare("
    SELECT cs.id, c.id AS class_id, c.branch_id, c.class_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :sid
    LIMIT 1
");
$sessStmt->execute(['sid' => $classSessionId]);
$sess = $sessStmt->fetch();

if (!$sess) {
    redirect('modules/admin/attendance/index.php');
}

// Branch admin: this occurrence belongs to a class at another branch.
require_branch_access($sess['branch_id']);

if ($isTeacher && !teacher_can_teach_branch($pdo, (int)$teacher['id'], (int)$sess['branch_id'])) {
    render_error_page('You are not assigned to this class\'s branch.', 403);
}

$classId     = (int)$sess['class_id'];
$backUrl     = 'modules/admin/attendance/take.php?class_session_id=' . $classSessionId
    . '&date=' . rawurlencode($originalDate);

if ($action === 'remove') {
    // Look up the replacement's date so we can clear any attendance recorded for it.
    $rowStmt = $pdo->prepare("
        SELECT replacement_date
        FROM class_session_replacements
        WHERE original_class_session_id = :sid AND original_date = :d
        LIMIT 1
    ");
    $rowStmt->execute(['sid' => $classSessionId, 'd' => $originalDate]);
    $replacementDate = $rowStmt->fetchColumn();

    $cleared = 0;

    $pdo->beginTransaction();

    try {
        // The makeup's attendance is stored against the original session id on the
        // replacement date — clear it so removing the replacement leaves no orphans.
        if ($replacementDate !== false) {
            $clearStmt = $pdo->prepare("
                DELETE FROM attendance
                WHERE class_session_id = :sid AND attendance_date = :d
            ");
            $clearStmt->execute(['sid' => $classSessionId, 'd' => $replacementDate]);
            $cleared = $clearStmt->rowCount();
        }

        $pdo->prepare("
            DELETE FROM class_session_replacements
            WHERE original_class_session_id = :sid AND original_date = :d
        ")->execute(['sid' => $classSessionId, 'd' => $originalDate]);

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        render_error_page('Failed to remove replacement. Please try again.', 500);
    }

    $changes = [['Replacement for ' . date('j M Y', strtotime($originalDate)),
        $replacementDate !== false ? date('D j M Y', strtotime($replacementDate)) : '—', 'Removed']];
    if ($cleared > 0) {
        $changes[] = ['Attendance on the replacement date', $cleared . ' mark(s)', 'Deleted'];
    }
    audit_log('REPLACEMENT_REMOVED', 'ATTENDANCE',
        'Removed the replacement class for ' . $sess['class_name'] . ' (missed ' . date('D j M Y', strtotime($originalDate)) . ')',
        ['entity' => ['class', $classId], 'branch' => (int)$sess['branch_id'], 'changes' => $changes]);

    redirect($backUrl);
}

// ---- Schedule (create / update) a replacement ----
$replacementDate = $_POST['replacement_date'] ?? '';
$startTime       = $_POST['start_time'] ?? '';
$endTime         = $_POST['end_time'] ?? '';
$note            = trim($_POST['note'] ?? '');

$validDate = $replacementDate !== '' && strtotime($replacementDate) !== false;

if (!$validDate || $startTime === '' || $endTime === '') {
    flash_set('error', 'Please provide a valid replacement date and a start time earlier than the end time.');
    redirect($backUrl);
}

if ($startTime >= $endTime) {
    flash_set('error', 'Please provide a valid replacement date and a start time earlier than the end time.');
    redirect($backUrl);
}

// The earlier replacement for this missed date, if any — for the activity log.
$prevStmt = $pdo->prepare("
    SELECT replacement_date, start_time, end_time, note
    FROM class_session_replacements
    WHERE original_class_session_id = :sid AND original_date = :d
    LIMIT 1
");
$prevStmt->execute(['sid' => $classSessionId, 'd' => $originalDate]);
$prevRepl = $prevStmt->fetch() ?: [];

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

$hhmm = static fn($v) => date('g:i a', strtotime((string)$v));
$changes = audit_changes($prevRepl, [
    'replacement_date' => $replacementDate,
    'start_time'       => substr($startTime, 0, 5) . ':00',
    'end_time'         => substr($endTime, 0, 5) . ':00',
    'note'             => $note,
], [
    'replacement_date' => ['Replacement date', static fn($v) => date('D j M Y', strtotime((string)$v))],
    'start_time'       => ['Starts', $hhmm],
    'end_time'         => ['Ends', $hhmm],
    'note'             => 'Note',
]);
audit_log('REPLACEMENT_SCHEDULED', 'ATTENDANCE',
    ($prevRepl ? 'Changed the replacement class' : 'Scheduled a replacement class') . ' for ' . $sess['class_name']
    . ' (missed ' . date('D j M Y', strtotime($originalDate)) . ') on ' . date('D j M Y', strtotime($replacementDate))
    . ', ' . $hhmm($startTime) . '–' . $hhmm($endTime),
    ['entity' => ['class', $classId], 'branch' => (int)$sess['branch_id'], 'changes' => $changes]);

redirect($backUrl);
