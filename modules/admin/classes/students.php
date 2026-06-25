<?php
$pageTitle = 'Manage Class Students';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');
require_feature('module_students');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — levels/programmes for the Level display
ensure_credits_schema($pdo);  // DDL — classes.level_id column

$classId = (int)($_GET['id'] ?? 0);

$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name,
           lv.name AS level_name, pr.name AS programme_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT  JOIN levels lv    ON c.level_id = lv.id
    LEFT  JOIN programmes pr ON lv.programme_id = pr.id
    WHERE c.id = :id
    LIMIT 1
");
$classStmt->execute(['id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

ensure_enrollment_history_table($pdo); // DDL — outside any transaction

$error   = '';
$success = '';

// Schedule-conflict check lives in includes/functions.php as class_schedule_conflict().

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        // Bulk enroll: accept one or many students, check each individually so a
        // single conflict/duplicate doesn't block the rest, and report the outcome.
        $ids = array_map('intval', (array)($_POST['student_ids'] ?? []));
        $ids = array_values(array_unique(array_filter($ids, fn($v) => $v > 0)));

        if (empty($ids)) {
            $error = 'Please select at least one student to enroll.';
        } else {
            // Names up front, for human-readable result messages.
            $nameMap = [];
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $ns = $pdo->prepare("
                SELECT s.id, u.full_name, s.student_code
                FROM students s INNER JOIN users u ON s.user_id = u.id
                WHERE s.id IN ($ph)
            ");
            $ns->execute($ids);
            foreach ($ns->fetchAll() as $r) {
                $nameMap[(int)$r['id']] = $r['full_name'] . ' (' . $r['student_code'] . ')';
            }
            $nameOf = fn($sid) => $nameMap[$sid] ?? ('Student #' . $sid);

            $okCount = 0;
            $skipped = [];
            $dupStmt = $pdo->prepare("SELECT 1 FROM student_classes WHERE student_id = :s AND class_id = :c LIMIT 1");
            $insStmt = $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)");

            foreach ($ids as $sid) {
                $dupStmt->execute(['s' => $sid, 'c' => $classId]);
                if ($dupStmt->fetch()) {
                    $skipped[] = $nameOf($sid) . ' — already enrolled';
                    continue;
                }
                if (class_schedule_conflict($pdo, $sid, $classId) !== '') {
                    $skipped[] = $nameOf($sid) . ' — schedule conflict';
                    continue;
                }
                try {
                    $pdo->beginTransaction();
                    $insStmt->execute(['s' => $sid, 'c' => $classId]);
                    open_enrollment_period($pdo, $sid, $classId, date('Y-m-d'));
                    $pdo->commit();
                    audit_log('ENROLL_STUDENT', 'CLASSES', 'Enrolled student ID ' . $sid . ' into class ID ' . $classId);
                    $okCount++;
                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $skipped[] = $nameOf($sid) . ' — error, please retry';
                }
            }

            if ($okCount > 0) {
                $success = $okCount . ' student' . ($okCount === 1 ? '' : 's') . ' enrolled.';
            }
            if ($skipped) {
                $error = 'Not enrolled: ' . implode('; ', $skipped) . '.';
            }
        }
    } elseif ($action === 'remove') {
        $studentId = (int)($_POST['student_id'] ?? 0);
        if ($studentId <= 0) {
            $error = 'Please select a valid student.';
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare("DELETE FROM student_classes WHERE student_id = :s AND class_id = :c")
                    ->execute(['s' => $studentId, 'c' => $classId]);
                close_enrollment_period($pdo, $studentId, $classId, date('Y-m-d'));
                $pdo->commit();

                audit_log('UNENROLL_STUDENT', 'CLASSES', 'Removed student ID ' . $studentId . ' from class ID ' . $classId);
                $success = 'Student removed from class. Their enrollment period has been closed.';
            } catch (PDOException $e) {
                $pdo->rollBack();
                $error = 'Failed to remove student. Please try again.';
            }
        }
    }
}

// Currently enrolled students (with the open period start date)
$enrolledStmt = $pdo->prepare("
    SELECT
        s.id,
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
$enrolledStmt->execute([
    'class_id'     => $classId,
    'class_id_sub' => $classId,
]);
$enrolled = $enrolledStmt->fetchAll();

$classBranchId = (int)$class['branch_id'];
$classLevelId  = (int)($class['level_id'] ?? 0);

// By default only offer students who belong to this class's branch; the admin can
// opt into the full cross-branch list with ?all_branches=1.
$showAllBranches = isset($_GET['all_branches']);

// Active students not currently enrolled in this class.
$availSql = "
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.status = 'ACTIVE'
      AND s.id NOT IN (SELECT student_id FROM student_classes WHERE class_id = :class_id)
";
$availParams = ['class_id' => $classId];
if (!$showAllBranches) {
    $availSql .= " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id = :branch_id)";
    $availParams['branch_id'] = $classBranchId;
}
$availSql .= " ORDER BY u.full_name ASC";
$availableStmt = $pdo->prepare($availSql);
$availableStmt->execute($availParams);
$available = $availableStmt->fetchAll();

// Credit balance per student for THIS class's branch+level, so enrollment shows
// whether a student can actually pay for the class. Only meaningful with a level.
$creditByStudent = [];
if ($classLevelId > 0) {
    $cb = $pdo->prepare("
        SELECT student_id, COALESCE(SUM(delta), 0) AS bal
        FROM credit_ledger
        WHERE branch_id = :b AND level_id = :l
        GROUP BY student_id
    ");
    $cb->execute(['b' => $classBranchId, 'l' => $classLevelId]);
    foreach ($cb->fetchAll() as $r) {
        $creditByStudent[(int)$r['student_id']] = (int)$r['bal'];
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Manage Class Students</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">← Back to Classes</a>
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
                        &nbsp;·&nbsp; <?php echo e($class['branch_name']); ?>
                        &nbsp;·&nbsp; <?php echo !empty($class['level_name'])
                            ? e($class['programme_name'] . ' · ' . $class['level_name'])
                            : 'No level'; ?>
                        &nbsp;·&nbsp; <?php echo count($enrolled); ?> enrolled
                    </p>
                </div>
                <a href="edit.php?id=<?php echo e($class['id']); ?>" class="btn-dark">Edit Class</a>
            </div>

            <h3>Add Students</h3>
            <p class="muted-text" style="margin-top:0;">
                Showing <?php echo $showAllBranches
                    ? 'students from <strong>all branches</strong>'
                    : 'students at <strong>' . e($class['branch_name']) . '</strong>'; ?>.
                <a href="students.php?id=<?php echo $classId; ?><?php echo $showAllBranches ? '' : '&all_branches=1'; ?>">
                    <?php echo $showAllBranches ? 'Show only this branch' : 'Show students from all branches'; ?>
                </a>
                <?php if ($classLevelId > 0): ?>
                    · Credits shown are for <strong><?php echo e($class['programme_name'] . ' · ' . $class['level_name']); ?></strong>.
                <?php else: ?>
                    · <span class="action-danger">This class has no level set</span>, so credit balances can't be shown.
                <?php endif; ?>
            </p>

            <?php if (empty($available)): ?>
                <p class="muted-text">No students available to add<?php echo $showAllBranches ? '' : ' at this branch'; ?>. They may all be enrolled already<?php echo $showAllBranches ? '' : ', or based at another branch'; ?>.</p>
            <?php else: ?>
                <form method="post">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="add">

                    <input type="text" id="studentFilter" class="form-control"
                           placeholder="Filter by name or code…" style="max-width:360px;"
                           autocomplete="off">

                    <div class="enroll-picklist" id="enrollPicklist">
                        <?php foreach ($available as $a):
                            $bal = $creditByStudent[$a['id']] ?? 0; ?>
                        <label class="enroll-pick" data-name="<?php echo e(strtolower($a['full_name'] . ' ' . $a['student_code'])); ?>">
                            <input type="checkbox" name="student_ids[]" value="<?php echo e($a['id']); ?>">
                            <span class="enroll-pick-name"><?php echo e($a['full_name']); ?>
                                <span class="muted-text">(<?php echo e($a['student_code']); ?>)</span></span>
                            <?php if ($classLevelId > 0): ?>
                                <span class="credit-badge <?php echo $bal <= 0 ? 'credit-badge-zero' : ''; ?>"
                                      title="Credit balance for this level">
                                    <?php echo $bal; ?> credit<?php echo $bal === 1 ? '' : 's'; ?>
                                </span>
                            <?php endif; ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="muted-text" id="enrollNoMatch" hidden>No students match that filter.</p>

                    <div style="margin-top:12px; display:flex; gap:12px; align-items:center; flex-wrap:wrap;">
                        <button type="submit" class="primary-btn">+ Enroll selected</button>
                        <span class="muted-text" id="pickCount"></span>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <h2>Enrolled Students (<?php echo count($enrolled); ?>)</h2>

            <?php if (empty($enrolled)): ?>
                <p class="muted-text">No students are enrolled in this class yet.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Code</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Enrolled Since</th>
                            <th>Credits</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrolled as $student): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                                <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                                <td data-label="Email"><?php echo e($student['email']); ?></td>
                                <td data-label="Enrolled Since"><?php echo e($student['joined_date'] ?: '—'); ?></td>
                                <td data-label="Credits">
                                    <?php if ($classLevelId > 0):
                                        $bal = $creditByStudent[$student['id']] ?? 0; ?>
                                        <span class="credit-badge <?php echo $bal <= 0 ? 'credit-badge-zero' : ''; ?>"><?php echo $bal; ?></span>
                                        <?php if ($bal <= 0): ?>
                                            <a href="<?php echo BASE_URL; ?>/modules/admin/packages/credit-student.php?student_id=<?php echo e($student['id']); ?>">add</a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="muted-text">—</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="">
                                    <div class="table-actions">
                                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?student_id=<?php echo e($student['id']); ?>">View</a>
                                        <form method="post" style="display:contents;" onsubmit="return confirm('Remove this student from the class? Their enrollment period will be closed.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                            <input type="hidden" name="action" value="remove">
                                            <input type="hidden" name="student_id" value="<?php echo e($student['id']); ?>">
                                            <button type="submit" class="btn-link action-danger">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<style>
.enroll-picklist {
    max-height:340px; overflow:auto; border:1px solid #e3d3c2; border-radius:10px;
    margin-top:10px; background:#fff;
}
.enroll-pick {
    display:flex; align-items:center; gap:10px; padding:9px 14px;
    border-bottom:1px solid #f0e6da; cursor:pointer;
}
.enroll-pick:last-child { border-bottom:none; }
.enroll-pick:hover { background:#fbf4ec; }
.enroll-pick-name { flex:1; }
.credit-badge {
    font-size:12px; font-weight:600; color:#1c7a3d; background:#e3f5e8;
    padding:2px 9px; border-radius:999px; white-space:nowrap;
}
.credit-badge-zero { color:#b00020; background:#ffe4e4; }
</style>

<script>
(function () {
    // Filter the pick list by name / code.
    var filter   = document.getElementById('studentFilter');
    var picks     = Array.prototype.slice.call(document.querySelectorAll('.enroll-pick'));
    var noMatch   = document.getElementById('enrollNoMatch');
    if (filter) {
        filter.addEventListener('input', function () {
            var q = filter.value.trim().toLowerCase();
            var shown = 0;
            picks.forEach(function (p) {
                var hit = q === '' || p.getAttribute('data-name').indexOf(q) !== -1;
                p.hidden = !hit;
                if (hit) shown++;
            });
            if (noMatch) noMatch.hidden = shown !== 0;
        });
    }

    // Live "N selected" counter.
    var countEl = document.getElementById('pickCount');
    function updateCount() {
        var n = document.querySelectorAll('.enroll-pick input:checked').length;
        if (countEl) countEl.textContent = n ? (n + ' selected') : '';
    }
    document.querySelectorAll('.enroll-pick input').forEach(function (c) {
        c.addEventListener('change', updateCount);
    });
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
