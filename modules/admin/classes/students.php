<?php
$pageTitle = 'Manage Class Students';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_classes');
require_feature('module_students');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo);      // DDL — levels/programmes, for each student's own level
ensure_credits_schema($pdo);       // DDL — credit_ledger
ensure_student_levels_schema($pdo); // DDL — student_levels, for student_current_level()

$classId = (int)($_GET['id'] ?? 0);

$classStmt = $pdo->prepare("
    SELECT c.*, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.id = :id
    LIMIT 1
");
$classStmt->execute(['id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

require_branch_access($class['branch_id']);

ensure_enrollment_history_table($pdo); // DDL — outside any transaction

// A closed / deactivated class can't take new enrollments (removal is still allowed
// so an admin can clean up a roster). Mirrors the guard on Take Attendance.
$classActive = (($class['status'] ?? '') === 'ACTIVE');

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

        if (!$classActive) {
            $error = 'This class is inactive. Re-activate it before enrolling students.';
        } elseif (empty($ids)) {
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

            // The picker above already only offers students at this branch for a
            // branch admin, but the ids arrive by POST — re-check each one so a
            // hand-crafted request can't pull in a student from another branch.
            $branchOkStmt = is_branch_scoped()
                ? $pdo->prepare("SELECT 1 FROM student_branches WHERE student_id = :s AND branch_id = :b LIMIT 1")
                : null;

            foreach ($ids as $sid) {
                if ($branchOkStmt !== null) {
                    $branchOkStmt->execute(['s' => $sid, 'b' => (int)$class['branch_id']]);
                    if (!$branchOkStmt->fetch()) {
                        $skipped[] = $nameOf($sid) . ' — not a student at your branch';
                        continue;
                    }
                }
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
                    open_enrollment_period($pdo, $sid, $classId, app_today('Y-m-d H:i:s'));
                    $pdo->commit();
                    // Label and branch passed in, so no extra lookups per student.
                    audit_log('ENROLL_STUDENT', 'CLASSES',
                        'Enrolled ' . $nameOf($sid) . ' in ' . $class['class_name'] . ' (' . $class['class_code'] . ') at ' . $class['branch_name'],
                        ['entity' => ['student', $sid, $nameOf($sid)], 'branch' => (int)$class['branch_id']]);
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
                close_enrollment_period($pdo, $studentId, $classId, app_today('Y-m-d H:i:s'));
                $pdo->commit();

                $auditStu = $pdo->prepare("SELECT CONCAT(u.full_name, ' (', s.student_code, ')') FROM students s JOIN users u ON u.id = s.user_id WHERE s.id = :id");
                $auditStu->execute(['id' => $studentId]);
                $auditStuName = (string)($auditStu->fetchColumn() ?: 'Student #' . $studentId);
                audit_log('UNENROLL_STUDENT', 'CLASSES',
                    'Removed ' . $auditStuName . ' from ' . $class['class_name'] . ' (' . $class['class_code'] . ') at ' . $class['branch_name'],
                    ['entity' => ['student', $studentId, $auditStuName], 'branch' => (int)$class['branch_id']]);
                $success = 'Student removed from class. Their enrollment period has been closed.';
            } catch (PDOException $e) {
                $pdo->rollBack();
                $error = 'Failed to remove student. Please try again.';
            }
        }
    }

    // Sent from the Classes page: show the outcome there and go back to it.
    $returnTo = (string)($_POST['return_to'] ?? '');
    if (preg_match('/^index\.php(\?[A-Za-z0-9_=&%.+\-]*)?$/', $returnTo)) {
        if ($success !== '') {
            flash_set('success', $success);
        }
        if ($error !== '') {
            flash_set('error', $error);
        }
        redirect('modules/admin/classes/' . $returnTo);
    }
}

// Currently enrolled students (with the open period start date)
$enrolledStmt = $pdo->prepare("
    SELECT
        s.id,
        s.student_code,
        s.status,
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

// By default only offer students who belong to this class's branch; the admin can
// opt into the full cross-branch list with ?all_branches=1. A branch admin never
// can — that switch is exactly the cross-branch view they must not have.
$showAllBranches = isset($_GET['all_branches']) && !is_branch_scoped();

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

// Each student's own GLOBAL level and credit balance (both the same at every
// branch now) — a class no longer carries one fixed level, and neither
// credits nor levels are scoped per branch, so this is looked up per student.
// A student with no level assigned yet shows no balance.
$creditByStudent    = [];
$levelNameByStudent = [];
foreach (array_merge($enrolled, $available) as $st) {
    $sid = (int)$st['id'];
    $lvl = student_current_level($pdo, $sid);
    if ($lvl !== null) {
        $levelNameByStudent[$sid] = $lvl['programme_name'] . ' · ' . $lvl['level_name'];
        $creditByStudent[$sid]    = credit_balance($pdo, $sid, (int)$lvl['level_id']);
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Classes', 'href' => BASE_URL . '/modules/admin/classes/index.php'],
                ['label' => $class['class_name']],
                ['label' => 'Students'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Manage Class Students</h1>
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
                        &nbsp;·&nbsp; <?php echo count($enrolled); ?> enrolled
                    </p>
                </div>
                <a href="edit.php?id=<?php echo e($class['id']); ?>" class="btn-dark">Edit Class</a>
            </div>

            <h3>Add Students</h3>
            <?php if (!$classActive): ?>
                <p class="alert-warning" style="margin-top:0;">
                    This class is <strong>inactive</strong>. Re-activate it from
                    <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">Classes</a>
                    before enrolling new students. You can still review and remove existing students below.
                </p>
            <?php else: ?>
            <p class="muted-text" style="margin-top:0;">
                Showing <?php echo $showAllBranches
                    ? 'students from <strong>all branches</strong>'
                    : 'students at <strong>' . e($class['branch_name']) . '</strong>'; ?>.
                <?php if (!is_branch_scoped()): ?>
                <a href="students.php?id=<?php echo $classId; ?><?php echo $showAllBranches ? '' : '&all_branches=1'; ?>">
                    <?php echo $showAllBranches ? 'Show only this branch' : 'Show students from all branches'; ?>
                </a>
                <?php endif; ?>
                · Credits shown are each student's own balance at their own assigned level — the same everywhere, not tied to this class or branch.
            </p>

            <?php if (empty($available)): ?>
                <p class="muted-text">No students available to add<?php echo $showAllBranches ? '' : ' at this branch'; ?>. They may all be enrolled already<?php echo $showAllBranches ? '' : ', or based at another branch'; ?>.</p>
            <?php else: ?>
                <form method="post" id="enrollForm">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="add">

                    <div class="enroll-grid">
                        <!-- Search + results (max 10 shown) -->
                        <div>
                            <input type="text" id="studentSearch" class="form-control"
                                   placeholder="Search by student code or name…" autocomplete="off">
                            <div class="table-scroll" style="margin-top:10px;">
                                <table>
                                    <thead>
                                    <tr>
                                        <th>Code</th>
                                        <th>Name</th>
                                        <th>Level</th>
                                        <th>Credits</th>
                                        <th></th>
                                    </tr>
                                    </thead>
                                    <tbody id="resultsBody"></tbody>
                                </table>
                            </div>
                            <p class="muted-text" id="resultsHint" style="margin-top:8px;"></p>
                        </div>

                        <!-- Selected to enroll -->
                        <div>
                            <h4 style="margin:0 0 8px;">Selected to enroll (<span id="selCount">0</span>)</h4>
                            <div class="table-scroll">
                                <table>
                                    <thead>
                                    <tr>
                                        <th>Code</th>
                                        <th>Name</th>
                                        <th>Level</th>
                                        <th>Credits</th>
                                        <th></th>
                                    </tr>
                                    </thead>
                                    <tbody id="selectedBody"></tbody>
                                </table>
                            </div>
                            <p class="muted-text" id="selectedEmpty">No students selected yet. Search on the left, then click &ldquo;Add&rdquo;.</p>
                        </div>
                    </div>

                    <div style="margin-top:14px;">
                        <button type="submit" id="enrollBtn" class="primary-btn" disabled>+ Enroll selected</button>
                    </div>

                    <noscript>
                        <p class="action-danger" style="margin-top:10px;">This picker needs JavaScript enabled to search and select students.</p>
                    </noscript>
                </form>
            <?php endif; ?>
            <?php endif; /* classActive */ ?>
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
                            <th>Level</th>
                            <th>Credits</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrolled as $student): ?>
                            <tr>
                                <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                                <td data-label="Name">
                                    <?php echo e($student['full_name']); ?>
                                    <?php if ($student['status'] !== 'ACTIVE'): ?>
                                        <span class="status-badge-inactive" title="This student is deactivated — they are excluded from attendance and credit deductions.">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Email"><?php echo e($student['email']); ?></td>
                                <td data-label="Enrolled Since"><?php echo e($student['joined_date'] ? date('Y-m-d H:i', strtotime($student['joined_date'])) : '—'); ?></td>
                                <td data-label="Level">
                                    <?php echo isset($levelNameByStudent[$student['id']])
                                        ? e($levelNameByStudent[$student['id']])
                                        : '<span class="muted-text">No level</span>'; ?>
                                </td>
                                <td data-label="Credits">
                                    <?php $bal = $creditByStudent[$student['id']] ?? null; ?>
                                    <?php if ($bal !== null): ?>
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
.credit-badge {
    font-size:12px; font-weight:600; color:#1c7a3d; background:#e3f5e8;
    padding:2px 9px; border-radius:999px; white-space:nowrap;
}
.credit-badge-zero { color:#b00020; background:#ffe4e4; }
.status-badge-inactive {
    font-size:11px; font-weight:700; color:#6b7280; background:#eceff1;
    padding:2px 8px; border-radius:999px; margin-left:6px; white-space:nowrap;
    text-transform:uppercase; letter-spacing:.3px;
}
.enroll-grid { display:grid; grid-template-columns:1fr 1fr; gap:20px; margin-top:10px; }
.enroll-grid .table-scroll { max-height:360px; overflow:auto; border:1px solid #e3d3c2; border-radius:10px; }
.enroll-grid table { width:100%; }
#studentSearch { max-width:none; }
@media (max-width: 820px) { .enroll-grid { grid-template-columns:1fr; } }
</style>

<script>
(function () {
    var search = document.getElementById('studentSearch');
    if (!search) return; // picker not rendered (no available students)

    var DATA = <?php
        echo json_encode(array_map(function ($a) use ($creditByStudent, $levelNameByStudent) {
            $sid = (int)$a['id'];
            return [
                'id'      => $sid,
                'name'    => $a['full_name'],
                'code'    => $a['student_code'],
                'level'   => $levelNameByStudent[$sid] ?? null,
                'credits' => isset($creditByStudent[$sid]) ? (int)$creditByStudent[$sid] : null,
            ];
        }, $available), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
    ?>;
    var MAX = 10;
    var selected = {};

    var resultsBody   = document.getElementById('resultsBody');
    var resultsHint   = document.getElementById('resultsHint');
    var selectedBody  = document.getElementById('selectedBody');
    var selectedEmpty = document.getElementById('selectedEmpty');
    var selCount      = document.getElementById('selCount');
    var enrollBtn     = document.getElementById('enrollBtn');

    function esc(s) { var d = document.createElement('div'); d.textContent = (s == null ? '' : s); return d.innerHTML; }
    function levelText(l) {
        return l ? esc(l) : '<span class="muted-text">No level</span>';
    }
    function badge(c) {
        if (c === null) return '<span class="muted-text">—</span>';
        var cls = c <= 0 ? 'credit-badge credit-badge-zero' : 'credit-badge';
        return '<span class="' + cls + '">' + c + ' credit' + (c === 1 ? '' : 's') + '</span>';
    }

    function renderResults() {
        var q = search.value.trim().toLowerCase();
        var pool = DATA.filter(function (s) {
            if (selected[s.id]) return false;
            if (q === '') return true;
            return s.code.toLowerCase().indexOf(q) !== -1 || s.name.toLowerCase().indexOf(q) !== -1;
        });
        var shown = pool.slice(0, MAX);
        resultsBody.innerHTML = shown.map(function (s) {
            return '<tr>' +
                '<td data-label="Code">' + esc(s.code) + '</td>' +
                '<td data-label="Name">' + esc(s.name) + '</td>' +
                '<td data-label="Level">' + levelText(s.level) + '</td>' +
                '<td data-label="Credits">' + badge(s.credits) + '</td>' +
                '<td><button type="button" class="btn-link add-btn" data-id="' + s.id + '">Enrol</button></td>' +
            '</tr>';
        }).join('');

        if (pool.length === 0) {
            resultsHint.textContent = (q === '')
                ? 'No students available to add.'
                : 'No students match “' + search.value + '”.';
        } else if (pool.length > MAX) {
            resultsHint.textContent = 'Showing first ' + MAX + ' of ' + pool.length + ' matches — keep typing to narrow down.';
        } else {
            resultsHint.textContent = pool.length + ' match' + (pool.length === 1 ? '' : 'es') + '.';
        }
    }

    function renderSelected() {
        var ids = Object.keys(selected);
        selCount.textContent = ids.length;
        enrollBtn.disabled = ids.length === 0;
        selectedEmpty.hidden = ids.length !== 0;
        selectedBody.innerHTML = ids.map(function (id) {
            var s = selected[id];
            return '<tr>' +
                '<td data-label="Code">' + esc(s.code) +
                    '<input type="hidden" name="student_ids[]" value="' + esc(String(s.id)) + '"></td>' +
                '<td data-label="Name">' + esc(s.name) + '</td>' +
                '<td data-label="Level">' + levelText(s.level) + '</td>' +
                '<td data-label="Credits">' + badge(s.credits) + '</td>' +
                '<td><button type="button" class="btn-link action-danger remove-btn" data-id="' + s.id + '">Remove</button></td>' +
            '</tr>';
        }).join('');
    }

    resultsBody.addEventListener('click', function (e) {
        var b = e.target.closest('.add-btn'); if (!b) return;
        var id = b.getAttribute('data-id');
        var s = DATA.find(function (x) { return String(x.id) === id; });
        // One click enrols (portal redesign) — no separate "Enroll selected" step.
        if (s) {
            selected = {}; selected[id] = s; renderSelected();
            b.disabled = true; b.textContent = 'Enrolling…';
            document.getElementById('enrollForm').submit();
        }
    });
    selectedBody.addEventListener('click', function (e) {
        var b = e.target.closest('.remove-btn'); if (!b) return;
        delete selected[b.getAttribute('data-id')];
        renderSelected(); renderResults();
    });
    search.addEventListener('input', renderResults);

    renderResults();
    renderSelected();
})();
</script>

<?php if (audit_can_read()): ?><div class="page-content"><?php audit_history_panel($pdo, 'class', $classId); ?></div><?php endif; ?>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
