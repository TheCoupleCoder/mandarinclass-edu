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

ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$sessionDate    = $_POST['attendance_date'] ?? '';
$action         = $_POST['action'] ?? '';

if ($classSessionId <= 0 || $sessionDate === '') {
    redirect('modules/admin/attendance/index.php');
}

// Verify the session exists; teachers may only touch their own classes.
$isTeacher = current_user_role() === ROLE_TEACHER;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $teacherStmt->execute(['uid' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        render_error_page('Teacher profile not found.', 404);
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
$redirectUrl = 'modules/admin/attendance/take.php?class_session_id=' . $classSessionId
    . '&date=' . rawurlencode($sessionDate);

if ($action === 'uncancel') {
    // A replacement only exists to make up for this cancellation, so marking the
    // session as held again also removes any scheduled makeup — and, like
    // replacement.php's "remove", clears the attendance recorded for the makeup date
    // (stored against this session id on the replacement_date) so no orphan is left.
    $rowStmt = $pdo->prepare("
        SELECT replacement_date
        FROM class_session_replacements
        WHERE original_class_session_id = :sid AND original_date = :d
        LIMIT 1
    ");
    $rowStmt->execute(['sid' => $classSessionId, 'd' => $sessionDate]);
    $replacementDate = $rowStmt->fetchColumn();

    $clearedRepl = 0;

    $pdo->beginTransaction();

    try {
        if ($replacementDate !== false) {
            $clearStmt = $pdo->prepare("
                DELETE FROM attendance
                WHERE class_session_id = :sid AND attendance_date = :d
            ");
            $clearStmt->execute(['sid' => $classSessionId, 'd' => $replacementDate]);
            $clearedRepl = $clearStmt->rowCount();

            $pdo->prepare("
                DELETE FROM class_session_replacements
                WHERE original_class_session_id = :sid AND original_date = :d
            ")->execute(['sid' => $classSessionId, 'd' => $sessionDate]);
        }

        $pdo->prepare("
            DELETE FROM class_session_cancellations
            WHERE class_session_id = :sid AND session_date = :d
        ")->execute(['sid' => $classSessionId, 'd' => $sessionDate]);

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        render_error_page('Failed to mark session as held. Please try again.', 500);
    }

    audit_log('SESSION_UNCANCELLED', 'ATTENDANCE',
        'Marked session ID ' . $classSessionId . ' as held again on ' . $sessionDate
        . ($replacementDate !== false
            ? '; removed replacement on ' . $replacementDate . ' and cleared ' . $clearedRepl . ' attendance record(s)'
            : ''));
} else {
    $reason = $_POST['reason'] ?? 'CANCELLED';
    if (!in_array($reason, ['CANCELLED', 'HOLIDAY', 'OTHER'], true)) {
        $reason = 'CANCELLED';
    }
    $note = trim($_POST['note'] ?? '');

    $pdo->beginTransaction();

    try {
        $pdo->prepare("
            INSERT INTO class_session_cancellations
                (class_session_id, class_id, session_date, reason, note, created_by)
            VALUES (:sid, :cid, :d, :reason, :note, :uid)
            ON DUPLICATE KEY UPDATE reason = VALUES(reason), note = VALUES(note)
        ")->execute([
            'sid'    => $classSessionId,
            'cid'    => $classId,
            'd'      => $sessionDate,
            'reason' => $reason,
            'note'   => $note,
            'uid'    => $_SESSION['user_id'] ?? null,
        ]);

        // Class didn't run — clear any attendance already recorded for this date so
        // no student shows present/absent for a session that didn't happen.
        $clearStmt = $pdo->prepare("
            DELETE FROM attendance
            WHERE class_session_id = :sid AND attendance_date = :d
        ");
        $clearStmt->execute(['sid' => $classSessionId, 'd' => $sessionDate]);
        $cleared = $clearStmt->rowCount();

        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        render_error_page('Failed to mark session as not held. Please try again.', 500);
    }

    audit_log('SESSION_CANCELLED', 'ATTENDANCE',
        'Marked session ID ' . $classSessionId . ' as not held (' . $reason . ') on ' . $sessionDate
        . '; cleared ' . $cleared . ' attendance record(s)');
}

redirect($redirectUrl);
