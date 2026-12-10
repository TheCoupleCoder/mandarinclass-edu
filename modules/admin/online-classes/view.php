<?php
$pageTitle = 'Online Class Detail';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_online_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$classId = (int)($_GET['id'] ?? $_POST['class_id'] ?? 0);

$error   = '';
$success = '';

// Branch admin: check the class's branch BEFORE the POST handler below, which
// mutates the roster — the full class row is only loaded further down.
if (is_branch_scoped()) {
    $scopeStmt = $pdo->prepare("SELECT branch_id FROM classes WHERE id = :id LIMIT 1");
    $scopeStmt->execute(['id' => $classId]);
    $scopeBranchId = $scopeStmt->fetchColumn();
    if ($scopeBranchId === false) {
        redirect('modules/admin/online-classes/index.php');
    }
    require_branch_access((int)$scopeBranchId);
}

// Admin removes a student from this online class (unenrol + close period).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_booking') {
    $studentId = (int)($_POST['student_id'] ?? 0);

    if ($studentId > 0) {
        try {
            $pdo->beginTransaction();

            $pdo->prepare("DELETE FROM student_classes WHERE student_id = :s AND class_id = :c")
                ->execute(['s' => $studentId, 'c' => $classId]);
            close_enrollment_period($pdo, $studentId, $classId, date('Y-m-d H:i:s'));

            $pdo->commit();

            $auditInfo = $pdo->prepare("
                SELECT CONCAT(u.full_name, ' (', s.student_code, ')') AS student,
                       (SELECT CONCAT(c.class_name, ' (', c.class_code, ')') FROM classes c WHERE c.id = :c) AS class_label,
                       (SELECT c.branch_id FROM classes c WHERE c.id = :c2) AS branch_id
                FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :s
            ");
            $auditInfo->execute(['c' => $classId, 'c2' => $classId, 's' => $studentId]);
            $auditInfo = $auditInfo->fetch() ?: [];
            $auditStu = (string)($auditInfo['student'] ?? 'Student #' . $studentId);
            audit_log('ADMIN_REMOVE_ONLINE_BOOKING', 'ONLINE_CLASSES',
                'Removed ' . $auditStu . ' from online class ' . ($auditInfo['class_label'] ?? '#' . $classId),
                ['entity' => ['student', $studentId, $auditStu],
                 'branch' => !empty($auditInfo['branch_id']) ? (int)$auditInfo['branch_id'] : null]);
            $success = 'Student removed from this class.';
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to remove the student. Please try again.';
        }
    }
}

$classStmt = $pdo->prepare("
    SELECT
        c.*,
        b.branch_name,
        u.full_name AS teacher_name,
        t.employee_code,
        (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS booked_count,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.id = :id AND c.is_online = 1
    GROUP BY c.id, c.branch_id, b.branch_name, u.full_name, t.employee_code
    LIMIT 1
");
$classStmt->execute(['id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/online-classes/index.php');
}

// Branch admin: only online classes run by their own branch.
require_branch_access($class['branch_id']);

$rosterStmt = $pdo->prepare("
    SELECT
        s.id AS student_id,
        s.student_code,
        u.full_name,
        u.email,
        (SELECT h.start_date
         FROM student_enrollment_history h
         WHERE h.student_id = s.id AND h.class_id = :class_id_sub AND h.end_date IS NULL
         ORDER BY h.start_date DESC LIMIT 1) AS joined_date
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u    ON s.user_id = u.id
    WHERE sc.class_id = :class_id
    ORDER BY u.full_name ASC
");
$rosterStmt->execute(['class_id' => $classId, 'class_id_sub' => $classId]);
$roster = $rosterStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Online Classes', 'href' => BASE_URL . '/modules/admin/online-classes/index.php'],
                ['label' => $class['class_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Online Class Detail</h1>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($class['class_name']); ?></h2>
                    <p class="muted-text">
                        <?php echo e($class['class_code']); ?>
                        <?php echo $class['subject'] ? ' · ' . e($class['subject']) : ''; ?>
                        · <?php echo e($class['teacher_name'] ?? '—'); ?><?php echo $class['employee_code'] ? ' (' . e($class['employee_code']) . ')' : ''; ?>
                        · <?php echo e($class['branch_name']); ?>
                    </p>
                </div>
                <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                    <?php echo e($class['status']); ?>
                </span>
            </div>

            <p>
                <strong>Weekly sessions:</strong>
                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '—'; ?>
                <br>
                <strong>Capacity:</strong> <?php echo (int)$class['booked_count']; ?> / <?php echo (int)$class['capacity']; ?>
                &nbsp;·&nbsp;
                <strong>Fee:</strong> RM<?php echo number_format((float)$class['fee_amount'], 2); ?> (<?php echo e(fee_type_label($class['fee_type'])); ?>)
                <br>
                <strong>Period:</strong> <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
            </p>
            <p>
                <strong>Meeting link:</strong>
                <?php if (!empty($class['meeting_link'])): ?>
                    <a href="<?php echo e($class['meeting_link']); ?>" target="_blank" rel="noopener"><?php echo e($class['meeting_link']); ?></a>
                <?php else: ?>
                    <span class="muted-text">Not set yet</span>
                <?php endif; ?>
            </p>
        </div>

        <div class="content-card">
            <h2>Booked Students (<?php echo count($roster); ?>)</h2>

            <?php if (empty($roster)): ?>
                <p class="muted-text">No students are currently booked into this class.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Booked Since</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($roster as $r): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($r['student_code']); ?></td>
                                <td data-label="Name"><?php echo e($r['full_name']); ?></td>
                                <td data-label="Email"><?php echo e($r['email']); ?></td>
                                <td data-label="Booked Since"><?php echo e($r['joined_date'] ?: '—'); ?></td>
                                <td data-label="">
                                    <form method="post" style="display:inline;"
                                          onsubmit="return confirm('Remove this student from the class? Their booking will be cancelled.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="action" value="remove_booking">
                                        <input type="hidden" name="class_id" value="<?php echo e($class['id']); ?>">
                                        <input type="hidden" name="student_id" value="<?php echo e($r['student_id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
