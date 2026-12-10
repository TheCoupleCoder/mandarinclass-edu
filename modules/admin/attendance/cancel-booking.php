<?php
/**
 * AJAX endpoint: remove a student from one session occurrence — for a student
 * added by mistake. Cancels their booking for this exact class_session_id +
 * date only (not any other date) AND deletes any attendance mark they already
 * have for that date, giving back the credit it used. Symmetric counterpart to
 * book-student.php's walk-in add.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

header('Content-Type: application/json');

function cancel_booking_fail(int $code, string $msg): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    cancel_booking_fail(403, 'You do not have access to attendance.');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    cancel_booking_fail(405, 'Method not allowed.');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
$studentId      = (int)($_POST['student_id'] ?? 0);

if ($classSessionId <= 0 || $date === '' || strtotime($date) === false || $studentId <= 0) {
    cancel_booking_fail(422, 'Invalid request.');
}

$sStmt = $pdo->prepare("
    SELECT c.branch_id, c.id AS class_id, c.class_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.id = :sid
    LIMIT 1
");
$sStmt->execute(['sid' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    cancel_booking_fail(404, 'Class session not found.');
}

// Branch admin: this occurrence belongs to a class at another branch.
// (JSON endpoint — report through cancel_booking_fail(), not the HTML error page.)
if (!can_access_branch($session['branch_id'])) {
    cancel_booking_fail(403, 'That class belongs to another branch.');
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if ($isTeacher) {
    $tStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tStmt->execute(['uid' => $_SESSION['user_id']]);
    $self = $tStmt->fetch();
    if (!$self || !teacher_can_teach_branch($pdo, (int)$self['id'], (int)$session['branch_id'])) {
        cancel_booking_fail(403, 'You are not assigned to this class\'s branch.');
    }
}

ensure_credits_schema($pdo);
$markStmt = $pdo->prepare("
    SELECT id, status FROM attendance
    WHERE class_session_id = :cs AND student_id = :s AND DATE(attendance_date) = :d
    LIMIT 1
");
$markStmt->execute(['cs' => $classSessionId, 's' => $studentId, 'd' => substr($date, 0, 10)]);
$mark = $markStmt->fetch();

// The mark and its credit entry go together, in one transaction.
$cleared = false;
if ($mark) {
    try {
        $pdo->beginTransaction();
        // The credit entry is keyed to the attendance row: delete it whatever the
        // student's level is now, then the mark itself.
        $pdo->prepare("DELETE FROM credit_ledger WHERE source_type = 'attendance' AND source_id = :id AND reason = 'ATTENDANCE'")
            ->execute(['id' => (int)$mark['id']]);
        $pdo->prepare("DELETE FROM attendance WHERE id = :id")->execute(['id' => (int)$mark['id']]);
        $pdo->commit();
        $cleared = true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        cancel_booking_fail(500, 'Could not remove the student. Nothing was changed.');
    }
}

// Then the booking for this date. Not inside the transaction above: the helper
// checks its table first, and that DDL would end a transaction early.
$removed = cancel_class_session_booking($pdo, $classSessionId, $date, $studentId);
if (!$removed && !$cleared) {
    cancel_booking_fail(409, 'That student was not booked or marked for this date.');
}

$nameStmt = $pdo->prepare("SELECT CONCAT(u.full_name, ' (', s.student_code, ')') FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :id");
$nameStmt->execute(['id' => $studentId]);
$studentName = $nameStmt->fetchColumn() ?: ('Student #' . $studentId);
$changes = [[$studentName . ', ' . date('j M', strtotime($date)), 'Booked', 'Removed from this date']];
if ($mark) {
    $changes[] = ['Attendance mark', audit_words($mark['status']), 'Deleted (credit returned if one was used)'];
}
audit_log(
    'CANCEL_STUDENT_BOOKING',
    'ATTENDANCE',
    'Removed ' . $studentName . ' from ' . $session['class_name'] . ', ' . date('D j M Y', strtotime($date)),
    ['entity' => ['class', (int)$session['class_id']], 'branch' => (int)$session['branch_id'], 'changes' => $changes]
);

echo json_encode(['ok' => true, 'cleared_mark' => $mark ? $mark['status'] : null]);
