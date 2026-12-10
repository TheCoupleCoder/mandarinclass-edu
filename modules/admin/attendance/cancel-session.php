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

ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$sessionDate    = $_POST['attendance_date'] ?? '';
$action         = $_POST['action'] ?? '';

if ($classSessionId <= 0 || $sessionDate === '') {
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

    $changes = [['Class on ' . date('j M Y', strtotime($sessionDate)), 'Not held', 'Held']];
    if ($replacementDate !== false) {
        $changes[] = ['Replacement date', date('D j M Y', strtotime($replacementDate)), 'Removed'];
        if ($clearedRepl > 0) {
            $changes[] = ['Attendance on the replacement date', $clearedRepl . ' mark(s)', 'Deleted'];
        }
    }
    audit_log('SESSION_UNCANCELLED', 'ATTENDANCE',
        'Marked ' . $sess['class_name'] . ' on ' . date('D j M Y', strtotime($sessionDate)) . ' as held again'
        . ($replacementDate !== false ? ' and removed its replacement on ' . date('D j M Y', strtotime($replacementDate)) : ''),
        ['entity' => ['class', $classId], 'branch' => (int)$sess['branch_id'], 'changes' => $changes]);
} else {
    $reason = $_POST['reason'] ?? 'CANCELLED';
    if (!in_array($reason, ['CANCELLED', 'HOLIDAY', 'OTHER'], true)) {
        $reason = 'CANCELLED';
    }
    $note = trim($_POST['note'] ?? '');

    // The date's earlier "not held" entry, if any — for the activity log.
    $prevStmt = $pdo->prepare("SELECT reason, note FROM class_session_cancellations WHERE class_session_id = :sid AND session_date = :d LIMIT 1");
    $prevStmt->execute(['sid' => $classSessionId, 'd' => $sessionDate]);
    $prevCancel = $prevStmt->fetch();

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

    if ($prevCancel) {
        $changes = audit_changes($prevCancel, ['reason' => $reason, 'note' => $note], [
            'reason' => ['Reason', 'audit_words'],
            'note'   => 'Note',
        ]);
    } else {
        $changes = [['Class on ' . date('j M Y', strtotime($sessionDate)), 'Held', 'Not held (' . audit_words($reason) . ')']];
        if ($note !== '') {
            $changes[] = ['Note', '—', $note];
        }
    }
    if ($cleared > 0) {
        $changes[] = ['Attendance on that date', $cleared . ' mark(s)', 'Deleted'];
    }
    audit_log('SESSION_CANCELLED', 'ATTENDANCE',
        'Marked ' . $sess['class_name'] . ' on ' . date('D j M Y', strtotime($sessionDate)) . ' as not held (' . audit_words($reason) . ')',
        ['entity' => ['class', $classId], 'branch' => (int)$sess['branch_id'], 'changes' => $changes]);
}

redirect($redirectUrl);
