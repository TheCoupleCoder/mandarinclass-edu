<?php
/**
 * Interstitial confirm page for permanently deleting a student — shows the
 * actual blast radius (record counts) instead of a one-line browser confirm(),
 * and requires typing the student code before the delete button enables.
 */
$pageTitle = 'Delete Student';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('delete', 'module_students');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$studentStmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.id = :id
    LIMIT 1
");
$studentStmt->execute(['id' => $id]);
$student = $studentStmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

// Branch admin: only students based at their own branch.
require_student_branch_access($pdo, $id);

/** COUNT(*) for a table keyed by student_id — the blast-radius figures below. */
$countFor = static function (PDO $pdo, string $table, int $studentId): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE student_id = :id");
    $stmt->execute(['id' => $studentId]);
    return (int)$stmt->fetchColumn();
};

$billingCount    = $countFor($pdo, 'student_class_payments', $id);
$attendanceCount = $countFor($pdo, 'attendance', $id);
$classesCount    = $countFor($pdo, 'student_classes', $id);
$branchesCount   = $countFor($pdo, 'student_branches', $id);
$historyCount    = $countFor($pdo, 'student_enrollment_history', $id);

$blocked = $billingCount > 0;

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Delete Student</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php">← Back to Students</a>
        </div>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card" style="max-width:600px;">
            <h2 style="margin-top:0;">
                Delete <?php echo e($student['full_name']); ?>
                <span class="muted-text" style="font-weight:400;">(<?php echo e($student['student_code']); ?>)</span>
            </h2>

            <?php if ($blocked): ?>
                <div class="alert-error">
                    Cannot delete — <strong><?php echo $billingCount; ?></strong>
                    billing record<?php echo $billingCount === 1 ? '' : 's'; ?> exist<?php echo $billingCount === 1 ? 's' : ''; ?> for this student.
                    Delete the billing records first.
                </div>
                <p style="display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="<?php echo BASE_URL; ?>/modules/admin/billing/index.php?search=<?php echo e($student['student_code']); ?>" class="btn-dark">View billing records</a>
                    <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="btn-link">Cancel</a>
                </p>
            <?php else: ?>
                <div class="alert-warning">
                    This permanently deletes the student record. This cannot be undone.
                </div>

                <p style="font-weight:600;margin:16px 0 6px;">This will also delete:</p>
                <ul style="margin:0 0 20px;padding-left:22px;line-height:1.9;">
                    <li><?php echo $attendanceCount; ?> attendance record<?php echo $attendanceCount === 1 ? '' : 's'; ?></li>
                    <li><?php echo $classesCount; ?> class enrolment<?php echo $classesCount === 1 ? '' : 's'; ?></li>
                    <li><?php echo $branchesCount; ?> branch assignment<?php echo $branchesCount === 1 ? '' : 's'; ?></li>
                    <li><?php echo $historyCount; ?> enrolment history record<?php echo $historyCount === 1 ? '' : 's'; ?></li>
                </ul>
                <p class="muted-text" style="margin:0 0 20px;">
                    The linked user account is <strong>not</strong> deleted — remove it separately from Users if needed.
                </p>

                <form method="post" action="delete.php" id="delete-confirm-form">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="id" value="<?php echo e($student['id']); ?>">

                    <label style="font-weight:600;display:block;margin-bottom:6px;">
                        Type <code><?php echo e($student['student_code']); ?></code> to confirm
                    </label>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                        <input type="text" name="confirm_code" class="filter-input" autocomplete="off"
                               placeholder="<?php echo e($student['student_code']); ?>" style="max-width:220px;">
                        <button type="submit" class="btn-link action-danger" id="delete-confirm-btn" disabled
                                style="padding:9px 18px;border:1.5px solid var(--border);border-radius:8px;opacity:.5;cursor:not-allowed;">
                            Permanently delete
                        </button>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/students/index.php" class="btn-link">Cancel</a>
                    </div>
                </form>

                <script>
                (function () {
                    var expected = <?php echo json_encode($student['student_code']); ?>;
                    var input = document.querySelector('#delete-confirm-form input[name="confirm_code"]');
                    var btn   = document.getElementById('delete-confirm-btn');
                    function check() {
                        var ok = input.value.trim() === expected;
                        btn.disabled = !ok;
                        btn.style.opacity = ok ? '1' : '.5';
                        btn.style.cursor  = ok ? 'pointer' : 'not-allowed';
                    }
                    input.addEventListener('input', check);
                })();
                </script>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
