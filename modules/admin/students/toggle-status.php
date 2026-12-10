<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('edit', 'module_students');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/students/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/students/index.php');
}

$db = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT s.status, s.student_code, u.full_name FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$student = $stmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

// Branch admin: only students based at their own branch.
require_student_branch_access($pdo, $id);

$newStatus = $student['status'] === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';

ensure_enrollment_history_table($pdo); // DDL — outside the transaction

$today = app_today('Y-m-d H:i:s'); // precise join/leave timestamp

try {
    $pdo->beginTransaction();

    $pdo->prepare("UPDATE students SET status = :status WHERE id = :id")
        ->execute(['status' => $newStatus, 'id' => $id]);

    if ($newStatus === 'INACTIVE') {
        // Archive the student: close every open enrollment period so the history
        // reflects the leave date. Roster rows (student_classes), attendance,
        // payments and the credit ledger are all left intact for reporting.
        $pdo->prepare("
            UPDATE student_enrollment_history
            SET end_date = :end
            WHERE student_id = :s AND end_date IS NULL
        ")->execute(['end' => $today, 's' => $id]);
    } else {
        // Re-activating: resume the active span by opening a fresh enrollment period
        // for each class the student is still rostered in. A class that already has
        // an open period is left untouched by open_enrollment_period().
        $rosterStmt = $pdo->prepare("SELECT class_id FROM student_classes WHERE student_id = :s");
        $rosterStmt->execute(['s' => $id]);
        foreach ($rosterStmt->fetchAll(PDO::FETCH_COLUMN) as $rosterClassId) {
            open_enrollment_period($pdo, $id, (int)$rosterClassId, $today);
        }
    }

    $pdo->commit();
} catch (PDOException $e) {
    $pdo->rollBack();
    flash_set('error', 'Could not update student status. Please try again.');
    redirect('modules/admin/students/index.php');
}

audit_log('TOGGLE_STUDENT_STATUS', 'STUDENTS',
    ($newStatus === 'ACTIVE' ? 'Re-activated' : 'Deactivated') . ' student ' . $student['full_name'] . ' (' . $student['student_code'] . ')',
    ['entity' => ['student', $id, $student['full_name'] . ' (' . $student['student_code'] . ')'],
     'changes' => [['Status', audit_words($student['status']), audit_words($newStatus)]]]);

// On deactivation, warn if the student still owes money — invoices are student-
// scoped and persist after deactivation, so dues shouldn't be silently forgotten.
$redirectUrl = 'modules/admin/students/index.php';
if ($newStatus === 'INACTIVE') {
    try {
        $owedStmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount_due - amount_paid), 0) AS owed, COUNT(*) AS n
            FROM student_class_payments
            WHERE student_id = :s AND payment_status IN ('UNPAID', 'PARTIAL')
        ");
        $owedStmt->execute(['s' => $id]);
        $owe = $owedStmt->fetch();
        if ($owe && (float)$owe['owed'] > 0) {
            flash_set('warning',
                'Student deactivated — note they still have RM' . number_format((float)$owe['owed'], 2)
                . ' outstanding across ' . (int)$owe['n'] . ' unpaid invoice' . ((int)$owe['n'] === 1 ? '' : 's') . '.'
            );
        }
    } catch (PDOException $e) {
        // Billing table unavailable — skip the dues notice; deactivation still stands.
    }
}

redirect(rd_return_or($redirectUrl));
