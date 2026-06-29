<?php
$pageTitle = 'Take Attendance';

require_once __DIR__ . '/../../../includes/header.php';

if (
    current_user_role() !== ROLE_SUPER_ADMIN &&
    current_user_role() !== ROLE_ADMIN &&
    current_user_role() !== ROLE_TEACHER
) {
    redirect('index.php');
}
require_feature('module_attendance');
require_permission('create', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_credits_schema($pdo); // DDL — credit_ledger + classes.level_id for attendance deduction

$classSessionId = (int)($_GET['class_session_id'] ?? 0);
$attendanceDate = $_GET['date'] ?? app_today();

$isTeacher = current_user_role() === ROLE_TEACHER;

// getSessionDateForSelectedWeek() lives in includes/functions.php (shared by the attendance screens).

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        die('Teacher profile not found.');
    }

    $sessionStmt = $pdo->prepare("
        SELECT
            cs.id AS class_session_id,
            cs.day_of_week,
            cs.start_time,
            cs.end_time,
            c.id AS class_id,
            c.class_name,
            c.class_code,
            c.start_date,
            c.end_date,
            c.level_id,
            c.branch_id,
            c.status AS class_status,
            b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id
          AND c.teacher_id = :teacher_id
        LIMIT 1
    ");

    $sessionStmt->execute([
        'class_session_id' => $classSessionId,
        'teacher_id' => $teacher['id']
    ]);
} else {
    $sessionStmt = $pdo->prepare("
        SELECT
            cs.id AS class_session_id,
            cs.day_of_week,
            cs.start_time,
            cs.end_time,
            c.id AS class_id,
            c.class_name,
            c.class_code,
            c.start_date,
            c.end_date,
            c.level_id,
            c.branch_id,
            c.status AS class_status,
            b.branch_name
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id = :class_session_id
        LIMIT 1
    ");

    $sessionStmt->execute([
        'class_session_id' => $classSessionId
    ]);
}

$session = $sessionStmt->fetch();

if (!$session) {
    redirect('modules/admin/attendance/index.php');
}

// A closed / deactivated class is read-only: no new attendance, no credit spend.
$classActive = (($session['class_status'] ?? '') === 'ACTIVE');

$makeupDate = $_GET['makeup_date'] ?? '';
$isMakeup   = $makeupDate !== '';
if ($isMakeup) {
    // One-off replacement / makeup class — use the exact date, no weekday snapping.
    $attendanceDate = $makeupDate;
} else {
    $attendanceDate = getSessionDateForSelectedWeek($attendanceDate, $session['day_of_week']);
}

// Attendance is only valid within the class's run period.
// A blank end date means the class is ongoing (no upper bound).
$periodStart = !empty($session['start_date']) ? $session['start_date'] : null;
$periodEnd   = !empty($session['end_date'])   ? $session['end_date']   : null;
$dateInPeriod = function (string $d) use ($periodStart, $periodEnd): bool {
    if ($periodStart !== null && $d < $periodStart) return false;
    if ($periodEnd !== null && $d > $periodEnd) return false;
    return true;
};

// Whether this session occurrence is marked "not held" (cancelled / holiday),
// plus any replacement scheduled for it. (Not applicable in makeup mode.)
ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);
$cancellation = $isMakeup ? null : get_session_cancellation($pdo, $classSessionId, $attendanceDate);
$replacement  = $cancellation ? get_session_replacement($pdo, $classSessionId, $attendanceDate) : null;

$success = '';
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $attendanceDate = $_POST['attendance_date'];
    $statuses = $_POST['status'] ?? [];
    $remarks = $_POST['remarks'] ?? [];

    if (!$classActive) {
        $error = 'This class is inactive, so attendance was not saved.';
    } elseif (!$isMakeup && !$dateInPeriod($attendanceDate)) {
        $error = 'This date is outside the class period, so attendance was not saved.';
    } elseif (!$isMakeup && $cancellation) {
        $error = 'This session is marked as not held, so attendance was not saved.';
    } else {
        // Only active students may be marked — a deactivated student can't accrue
        // attendance or burn credits, even via a crafted POST.
        $validIdStmt = $pdo->prepare("
            SELECT sc.student_id
            FROM student_classes sc
            INNER JOIN students s ON sc.student_id = s.id
            WHERE sc.class_id = :class_id AND s.status = 'ACTIVE'
        ");
        $validIdStmt->execute(['class_id' => $session['class_id']]);
        $validStudentIds = array_column($validIdStmt->fetchAll(), 'student_id');

        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("
                INSERT INTO attendance (
                    class_id,
                    class_session_id,
                    student_id,
                    attendance_date,
                    status,
                    remarks
                ) VALUES (
                    :class_id,
                    :class_session_id,
                    :student_id,
                    :attendance_date,
                    :status,
                    :remarks
                )
                ON DUPLICATE KEY UPDATE
                    status = VALUES(status),
                    remarks = VALUES(remarks),
                    updated_at = CURRENT_TIMESTAMP
            ");

            // Credit deduction is only possible when the class is mapped to a level.
            $creditLevel  = (int)($session['level_id'] ?? 0);
            $creditBranch = (int)($session['branch_id'] ?? 0);
            $canCredit    = ($creditLevel > 0 && $creditBranch > 0);

            $attIdStmt = $pdo->prepare("
                SELECT id FROM attendance
                WHERE student_id = :s AND class_id = :c
                  AND class_session_id = :cs AND attendance_date = :d
                LIMIT 1
            ");
            $deductCheck = $pdo->prepare("
                SELECT id FROM credit_ledger
                WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE'
                LIMIT 1
            ");
            $deductDelete = $pdo->prepare("
                DELETE FROM credit_ledger
                WHERE source_type = 'attendance' AND source_id = :sid AND reason = 'ATTENDANCE'
            ");

            foreach ($statuses as $studentId => $status) {
                if (!in_array((int)$studentId, $validStudentIds, true)) {
                    continue;
                }
                if (!in_array($status, ['PRESENT', 'ABSENT', 'LATE', 'MC', 'HOLIDAY'], true)) {
                    continue; // 'Unmarked' (or anything invalid) records no row
                }
                $stmt->execute([
                    'class_id' => $session['class_id'],
                    'class_session_id' => $classSessionId,
                    'student_id' => (int)$studentId,
                    'attendance_date' => $attendanceDate,
                    'status' => $status,
                    'remarks' => trim($remarks[$studentId] ?? '')
                ]);

                // Reconcile the credit ledger for this attendance occurrence.
                // Attending (PRESENT/LATE) burns one credit; any other status returns it.
                // Keyed to the attendance row id so it is idempotent and reverses cleanly
                // when a status is changed. Skipped entirely when the class has no level.
                if ($canCredit) {
                    $attIdStmt->execute([
                        's'  => (int)$studentId,
                        'c'  => $session['class_id'],
                        'cs' => $classSessionId,
                        'd'  => $attendanceDate,
                    ]);
                    $attId = (int)$attIdStmt->fetchColumn();

                    if ($attId > 0) {
                        $deductCheck->execute(['sid' => $attId]);
                        $hasDeduction = (bool)$deductCheck->fetchColumn();
                        $consumes     = in_array($status, ['PRESENT', 'LATE'], true);

                        if ($consumes && !$hasDeduction) {
                            credit_record($pdo, (int)$studentId, $creditBranch, $creditLevel, -1, 'ATTENDANCE', [
                                'source_type' => 'attendance',
                                'source_id'   => $attId,
                                'note'        => 'Attended ' . $attendanceDate,
                            ]);
                        } elseif (!$consumes && $hasDeduction) {
                            $deductDelete->execute(['sid' => $attId]);
                        }
                    }
                }
            }

            $pdo->commit();
            $success = 'Attendance saved successfully.';

            audit_log(
                'SAVE_ATTENDANCE',
                'ATTENDANCE',
                'Saved attendance for class session ID ' . $classSessionId . ' on ' . $attendanceDate
            );
        } catch (PDOException $e) {
            $pdo->rollBack();
            die('Failed to save attendance.');
        }
    }
}

ensure_avatar_table($pdo); // so the avatar join below is safe on a fresh DB

$studentStmt = $pdo->prepare("
    SELECT
        s.id AS student_id,
        s.student_code,
        s.status AS student_status,
        u.full_name,
        u.email,
        ua.filename AS avatar_file,
        a.status AS attendance_status,
        a.remarks AS attendance_remarks
    FROM student_classes sc
    INNER JOIN students s ON sc.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN user_avatars ua ON ua.user_id = u.id
    LEFT JOIN attendance a
        ON a.student_id = s.id
       AND a.class_id = sc.class_id
       AND a.class_session_id = :class_session_id
       AND a.attendance_date = :attendance_date
    WHERE sc.class_id = :class_id
      AND s.status = 'ACTIVE'
    ORDER BY u.full_name ASC
");

$studentStmt->execute([
    'class_id' => $session['class_id'],
    'class_session_id' => $classSessionId,
    'attendance_date' => $attendanceDate
]);

$students = $studentStmt->fetchAll();

// Credit balance per student for THIS class's branch+level. Attendance spends a
// credit, so showing it flags who is low / already negative before you mark them
// present. Only meaningful when the class has a level set.
$creditByStudent = [];
$classLevelId  = (int)($session['level_id'] ?? 0);
$classBranchId = (int)($session['branch_id'] ?? 0);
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

$statusList = [
    'UNMARKED' => 'Unmarked',
    'PRESENT'  => 'Present',
    'ABSENT'   => 'Absent',
    'LATE'     => 'Late',
    'MC'       => 'MC',
    'HOLIDAY'  => 'Holiday',
];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<style>
    .att-toolbar { display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between; margin:18px 0; }
    .att-mark-all { background:#2d6a4f; color:#fff; border:none; border-radius:8px; padding:11px 18px; font-weight:700; cursor:pointer; font-size:15px; }
    .att-mark-all:hover { filter:brightness(1.08); }

    .att-list { display:flex; flex-direction:column; gap:10px; }
    .att-row { display:flex; align-items:center; gap:14px; flex-wrap:wrap; padding:12px 14px;
               border:1px solid var(--border-light); border-radius:12px; background:var(--card-bg); }
    .att-student { display:flex; align-items:center; gap:12px; min-width:200px; flex:1; }
    .att-name { font-weight:700; font-size:16px; color:var(--text-main); }
    .att-code { font-size:12px; color:var(--text-muted); }
    .att-credit { display:inline-block; margin-top:3px; font-size:11px; font-weight:600;
                  color:#1c7a3d; background:#e3f5e8; padding:1px 8px; border-radius:999px; }
    .att-credit-low { color:#b00020; background:#ffe4e4; }

    .att-options { display:flex; gap:6px; flex-wrap:wrap; }
    .att-opt { position:relative; cursor:pointer; margin:0; }
    .att-opt input { position:absolute; opacity:0; width:0; height:0; }
    .att-opt span { display:inline-block; padding:9px 15px; border-radius:8px; border:2px solid var(--border);
                    font-weight:700; font-size:14px; color:var(--text-muted); background:#fff; user-select:none; }
    .att-opt input:focus-visible + span { outline:3px solid #000; outline-offset:1px; }
    .att-present input:checked + span { background:#2d6a4f; border-color:#2d6a4f; color:#fff; }
    .att-absent  input:checked + span { background:#c0392b; border-color:#c0392b; color:#fff; }
    .att-late    input:checked + span { background:#d98200; border-color:#d98200; color:#fff; }
    .att-mc      input:checked + span { background:#2b6cb0; border-color:#2b6cb0; color:#fff; }
    .att-holiday input:checked + span { background:#6d584a; border-color:#6d584a; color:#fff; }
    .att-unmarked input:checked + span { background:#6b7280; border-color:#6b7280; color:#fff; }

    .att-note-btn { background:none; border:none; color:var(--primary); font-weight:700; cursor:pointer; font-size:13px; white-space:nowrap; }
    .att-note { display:none; flex-basis:100%; margin-top:8px; }
    .att-note.show { display:block; }
    .att-note input { width:100%; }

    .att-savebar { position:sticky; bottom:0; margin-top:18px; display:flex; flex-wrap:wrap; gap:14px;
                   align-items:center; justify-content:space-between; background:var(--card-bg);
                   border-top:2px solid var(--border); padding:14px; border-radius:0 0 12px 12px; }
    .att-counts { font-size:15px; color:var(--text-body); }
    .att-counts b { font-size:18px; }
    .att-counts .warn { color:#c0392b; }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Take Attendance</h1>
        <div class="user-info">
            <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($classSessionId); ?>&date=<?php echo e($attendanceDate); ?>">
                Back to Records
            </a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2><?php echo e($session['class_name']); ?></h2>
            <p>
                <strong>Class Code:</strong> <?php echo e($session['class_code']); ?><br>
                <strong>Branch:</strong> <?php echo e($session['branch_name']); ?><br>
                <strong>Session:</strong>
                <?php echo e(ucfirst(strtolower($session['day_of_week']))); ?>
                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                -
                <?php echo e(substr($session['end_time'], 0, 5)); ?>
            </p>

            <?php if ($success): ?>
                <div class="alert-success"><?php echo e($success); ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['repl_error'])): ?>
                <div class="alert-error">Please provide a valid replacement date and a start time earlier than the end time.</div>
            <?php endif; ?>

            <?php if ($isMakeup): ?>
                <div class="alert-warning">
                    <strong>Replacement / makeup class</strong> on <?php echo e($attendanceDate); ?>
                    — making up the <?php echo e(ucfirst(strtolower($session['day_of_week']))); ?>
                    <?php echo e(substr($session['start_time'], 0, 5)); ?>–<?php echo e(substr($session['end_time'], 0, 5)); ?> session.
                    Mark attendance for the students who attended.
                </div>
            <?php else: ?>
                <form method="get" class="mb-20">
                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                    <label>Attendance Date</label>
                    <input type="date" name="date" value="<?php echo e($attendanceDate); ?>"<?php echo $periodStart ? ' min="' . e($periodStart) . '"' : ''; ?><?php echo $periodEnd ? ' max="' . e($periodEnd) . '"' : ''; ?> class="filter-input">
                    <button type="submit" class="btn-dark">Load</button>
                </form>
            <?php endif; ?>

            <?php if (!$classActive): ?>
                <div class="alert-error">
                    This class is <strong>inactive</strong>. Re-activate it from
                    <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">Classes</a>
                    to take attendance.
                </div>
            <?php elseif (!$isMakeup && !$dateInPeriod($attendanceDate)): ?>
                <div class="alert-error">
                    The selected date (<?php echo e($attendanceDate); ?>) is outside this class's period
                    (<?php echo e(class_period_label($periodStart, $periodEnd)); ?>). Attendance can only be
                    recorded within the class period.
                </div>
            <?php elseif (!$isMakeup && $cancellation): ?>
                <div class="alert-warning">
                    This session is marked <strong>NOT HELD</strong> —
                    <?php echo e(session_cancellation_label($cancellation['reason'])); ?><?php if ($cancellation['note'] !== ''): ?> (<?php echo e($cancellation['note']); ?>)<?php endif; ?>
                    for <?php echo e($attendanceDate); ?>. Attendance is disabled for this date.
                    <form method="post" action="cancel-session.php" style="margin-top:12px;"
                          onsubmit="return confirm('Mark this class as held again on <?php echo e($attendanceDate); ?>?');">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                        <input type="hidden" name="attendance_date" value="<?php echo e($attendanceDate); ?>">
                        <input type="hidden" name="action" value="uncancel">
                        <button type="submit" class="btn-dark">Mark as held / Undo</button>
                    </form>

                    <div style="margin-top:16px;padding-top:14px;border-top:1px solid rgba(0,0,0,0.12);">
                        <?php if ($replacement): ?>
                            <strong>Replacement class</strong> scheduled for
                            <?php echo e($replacement['replacement_date']); ?>
                            (<?php echo e(substr($replacement['start_time'], 0, 5)); ?>–<?php echo e(substr($replacement['end_time'], 0, 5)); ?>)<?php if ($replacement['note'] !== ''): ?> — <?php echo e($replacement['note']); ?><?php endif; ?>.
                            <div style="margin-top:10px;display:flex;gap:10px;flex-wrap:wrap;">
                                <a class="primary-btn" href="take.php?class_session_id=<?php echo e($classSessionId); ?>&makeup_date=<?php echo e($replacement['replacement_date']); ?>">
                                    Take replacement attendance
                                </a>
                                <form method="post" action="replacement.php"
                                      onsubmit="return confirm('Remove the scheduled replacement class? Any attendance recorded for the replacement date will be cleared.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                    <input type="hidden" name="original_date" value="<?php echo e($attendanceDate); ?>">
                                    <input type="hidden" name="action" value="remove">
                                    <button type="submit" class="btn-dark">Remove replacement</button>
                                </form>
                            </div>
                        <?php else: ?>
                            <form method="post" action="replacement.php">
                                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                <input type="hidden" name="original_date" value="<?php echo e($attendanceDate); ?>">
                                <input type="hidden" name="action" value="schedule">
                                <label style="font-weight:600;">Schedule a replacement class</label>
                                <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
                                    <input type="date" name="replacement_date" required class="filter-input">
                                    <input type="time" name="start_time" value="<?php echo e(substr($session['start_time'], 0, 5)); ?>" required class="filter-input">
                                    <input type="time" name="end_time" value="<?php echo e(substr($session['end_time'], 0, 5)); ?>" required class="filter-input">
                                    <button type="submit" class="btn-dark">Schedule replacement</button>
                                </div>
                                <input name="note" placeholder="Note (optional)" maxlength="255" class="form-control" style="flex:1;min-width:160px;margin-top:10px;">
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php elseif (empty($students)): ?>
                <p class="muted-text">No students enrolled in this class.</p>
            <?php else: ?>
                <form method="post" onsubmit="return attConfirmSave();">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="attendance_date" value="<?php echo e($attendanceDate); ?>">

                    <div class="att-toolbar">
                        <button type="button" class="att-mark-all" onclick="attMarkAllPresent()">✓ Mark all Present</button>
                        <span class="muted-text">Students start <strong>Unmarked</strong> — tap a status for each, or use "Mark all Present". Anyone left Unmarked is not recorded.</span>
                    </div>

                    <div class="att-list">
                        <?php foreach ($students as $student): ?>
                            <?php
                            $currentStatus = $student['attendance_status'] ?? 'UNMARKED';
                            $hasRemark = trim((string)$student['attendance_remarks']) !== '';
                            $sid = (int)$student['student_id'];
                            ?>
                            <div class="att-row">
                                <div class="att-student">
                                    <?php echo render_avatar($student['avatar_file'], $student['full_name'], 'avatar-sm'); ?>
                                    <div>
                                        <div class="att-name"><?php echo e($student['full_name']); ?></div>
                                        <div class="att-code"><?php echo e($student['student_code']); ?></div>
                                        <?php if ($classLevelId > 0):
                                            $bal = $creditByStudent[$sid] ?? 0; ?>
                                            <span class="att-credit <?php echo $bal <= 0 ? 'att-credit-low' : ''; ?>"
                                                  title="Credit balance for this class's level">
                                                <?php echo $bal; ?> credit<?php echo $bal === 1 ? '' : 's'; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <div class="att-options">
                                    <?php foreach ($statusList as $value => $label): ?>
                                        <label class="att-opt att-<?php echo strtolower($value); ?>">
                                            <input type="radio" name="status[<?php echo $sid; ?>]" value="<?php echo $value; ?>"
                                                <?php echo $currentStatus === $value ? 'checked' : ''; ?>>
                                            <span><?php echo e($label); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>

                                <button type="button" class="att-note-btn" onclick="attToggleNote(this)">＋ note</button>

                                <div class="att-note <?php echo $hasRemark ? 'show' : ''; ?>">
                                    <input name="remarks[<?php echo $sid; ?>]" placeholder="Remark (optional)"
                                           value="<?php echo e($student['attendance_remarks']); ?>" class="form-control">
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="att-savebar">
                        <span class="att-counts">
                            Present <b id="cnt-PRESENT">0</b> ·
                            Absent <b id="cnt-ABSENT">0</b> ·
                            Late <b id="cnt-LATE">0</b> ·
                            MC <b id="cnt-MC">0</b> ·
                            Holiday <b id="cnt-HOLIDAY">0</b> ·
                            Unmarked <b id="cnt-UNMARKED" class="warn">0</b>
                        </span>
                        <button type="submit" class="primary-btn">Save Attendance</button>
                    </div>
                </form>

                <?php if (!$isMakeup): ?>
                <form method="post" action="cancel-session.php"
                      style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border-light);"
                      onsubmit="return confirm('Mark this class as NOT held on <?php echo e($attendanceDate); ?>? Any attendance already recorded for this date will be cleared.');">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                    <input type="hidden" name="attendance_date" value="<?php echo e($attendanceDate); ?>">
                    <input type="hidden" name="action" value="cancel">
                    <label style="font-weight:600;">Class didn't run this date?</label>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
                        <select name="reason" class="filter-input">
                            <option value="CANCELLED">Class Cancelled</option>
                            <option value="HOLIDAY">Public Holiday</option>
                            <option value="OTHER">Other</option>
                        </select>
                        <button type="submit" class="btn-dark">Mark as not held</button>
                        <input name="note" placeholder="Note (optional)" maxlength="255" class="form-control" style="min-width:100px;">
                    </div>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<script>
    function attRecalc() {
        var counts = { PRESENT:0, ABSENT:0, LATE:0, MC:0, HOLIDAY:0 };
        var unmarked = 0;
        document.querySelectorAll('.att-row').forEach(function (row) {
            var sel = row.querySelector('input[type=radio]:checked');
            if (sel && counts.hasOwnProperty(sel.value)) { counts[sel.value]++; }
            else { unmarked++; }
        });
        for (var k in counts) {
            var el = document.getElementById('cnt-' + k);
            if (el) el.textContent = counts[k];
        }
        var um = document.getElementById('cnt-UNMARKED');
        if (um) { um.textContent = unmarked; um.classList.toggle('warn', unmarked > 0); }
    }

    function attMarkAllPresent() {
        document.querySelectorAll('.att-row').forEach(function (row) {
            var p = row.querySelector('input[value=PRESENT]');
            if (p) p.checked = true;
        });
        attRecalc();
    }

    function attToggleNote(btn) {
        var note = btn.closest('.att-row').querySelector('.att-note');
        if (note) note.classList.toggle('show');
    }

    // Students default to Unmarked; warn before saving if some (or all) are unrecorded.
    function attConfirmSave() {
        var counts = { PRESENT:0, ABSENT:0, LATE:0, MC:0, HOLIDAY:0 };
        var unmarked = 0, total = 0;
        document.querySelectorAll('.att-row').forEach(function (row) {
            total++;
            var sel = row.querySelector('input[type=radio]:checked');
            if (sel && counts.hasOwnProperty(sel.value)) { counts[sel.value]++; }
            else { unmarked++; }
        });
        var marked = total - unmarked;
        if (marked === 0) {
            return confirm('No students have been marked — nothing will be saved. Continue anyway?');
        }
        var summary = 'Present: ' + counts.PRESENT + ', Absent: ' + counts.ABSENT
            + ', Late: ' + counts.LATE + ', MC: ' + counts.MC + ', Holiday: ' + counts.HOLIDAY;
        var msg = 'Save attendance for ' + marked + ' of ' + total + ' students?';
        if (unmarked > 0) {
            msg += '\n(' + unmarked + ' left Unmarked — they will not be recorded.)';
        }
        return confirm(msg + '\n\n' + summary);
    }

    document.addEventListener('change', function (e) {
        if (e.target.matches('.att-row input[type=radio]')) attRecalc();
    });
    document.addEventListener('DOMContentLoaded', attRecalc);
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
