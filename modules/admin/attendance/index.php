<?php
$pageTitle = 'Attendance Board';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('module_attendance');
require_permission('view', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_class_session_cancellations_table($pdo);
ensure_class_session_replacements_table($pdo);
ensure_class_session_teacher_assignments_table($pdo);

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacherId = null;

$selectedDate = $_GET['date'] ?? app_today();

function classColor($classId)
{
    $colors = [
        ['bg' => '#FFF4DF', 'border' => '#FFA726'],
        ['bg' => '#E3F2FD', 'border' => '#42A5F5'],
        ['bg' => '#E8F5E9', 'border' => '#66BB6A'],
        ['bg' => '#F3E5F5', 'border' => '#AB47BC'],
        ['bg' => '#DDF6F9', 'border' => '#25CBD6'],
        ['bg' => '#FCE4EC', 'border' => '#EC407A'],
        ['bg' => '#F1F8E9', 'border' => '#9CCC65'],
        ['bg' => '#E0F7FA', 'border' => '#26C6DA'],
        ['bg' => '#FFFDE7', 'border' => '#FFCA28'],
        ['bg' => '#EDE7F6', 'border' => '#7E57C2']
    ];

    return $colors[$classId % count($colors)];
}

// getSessionDateForSelectedWeek() lives in includes/functions.php (shared by the attendance screens).

/** Attendance status badge for a session on its date. */
function attendanceBadge(array $session, array $attCounts): array
{
    $marked = $attCounts[$session['class_session_id'] . '|' . $session['session_date']] ?? 0;
    $total  = (int)$session['student_count'];

    if ($total === 0)      return ['label' => 'No students',                 'class' => 'att-badge-none'];
    if ($marked === 0)     return ['label' => 'Not marked yet',              'class' => 'att-badge-no'];
    if ($marked < $total)  return ['label' => "Partial · {$marked}/{$total}", 'class' => 'att-badge-partial'];
    return ['label' => "✓ Marked · {$marked}/{$total}", 'class' => 'att-badge-yes'];
}

/** Renders one class card (shared by the today panel and the week accordion). */
function renderClassCard(array $session, string $selectedDate, array $attCounts, bool $isSelectedToday, int $nowTs, array $cancelled = [], array $occTeachers = []): void
{
    $color = classColor((int)$session['class_id']);
    $badge = attendanceBadge($session, $attCounts);
    $cancelReason = $cancelled[$session['class_session_id'] . '|' . $session['session_date']] ?? null;
    // Who's actually confirmed to teach THIS occurrence (a takeover), if anyone —
    // falls back to the class's default teacher, clearly marked as unconfirmed,
    // since a takeover can differ from it per date.
    $occTeacherName = $occTeachers[$session['class_session_id'] . '|' . $session['session_date']]['full_name'] ?? null;

    $isNow = false;
    if ($isSelectedToday && $session['session_date'] === app_today()) {
        $st = strtotime($session['session_date'] . ' ' . $session['start_time']);
        $en = strtotime($session['session_date'] . ' ' . $session['end_time']);
        $isNow = ($nowTs >= $st && $nowTs <= $en);
    }

    $viewUrl = BASE_URL . '/modules/admin/attendance/view.php?class_session_id=' . (int)$session['class_session_id'] . '&date=' . rawurlencode($selectedDate);
    ?>
    <div class="class-card" style="border-color:<?php echo $color['border']; ?>;">
        <div class="class-card-title">
            <?php echo e($session['class_name']); ?>
            <?php if ($isNow): ?><span class="now-tag">● Now</span><?php endif; ?>
        </div>
        <div class="class-card-code"><?php echo e($session['class_code']); ?></div>

        <div class="class-detail">
            <span class="class-detail-label">Time</span>
            <span><?php echo e(substr($session['start_time'], 0, 5)); ?> – <?php echo e(substr($session['end_time'], 0, 5)); ?></span>
        </div>
        <div class="class-detail">
            <span class="class-detail-label">Date</span>
            <span><?php echo e(date('D, j M', strtotime($session['session_date']))); ?></span>
        </div>
        <div class="class-detail">
            <span class="class-detail-label">Teacher</span>
            <span>
                <?php if ($occTeacherName): ?>
                    <?php echo e($occTeacherName); ?>
                <?php elseif (!empty($session['teacher_name'])): ?>
                    <?php echo e($session['teacher_name']); ?>
                    <small class="muted-text">(default, not confirmed for this date)</small>
                <?php else: ?>
                    <span class="muted-text">Unassigned</span>
                <?php endif; ?>
            </span>
        </div>

        <div class="class-card-footer">
            <span class="student-pill"><?php echo (int)$session['student_count']; ?> students</span>
            <?php if ($cancelReason): ?>
                <span class="att-badge att-badge-none">Not held · <?php echo e(session_cancellation_label($cancelReason)); ?></span>
            <?php else: ?>
                <span class="att-badge <?php echo $badge['class']; ?>"><?php echo e($badge['label']); ?></span>
            <?php endif; ?>
        </div>

        <div class="card-actions">
            <?php // Take & view are one screen now — a single button, gated only by label.
                  // Editing outside the class period is allowed, so no more period lock-out. ?>
            <a href="<?php echo $viewUrl; ?>" class="att-take-btn">
                <?php echo can('create', 'module_attendance') ? 'Take Attendance' : 'View Attendance'; ?>
            </a>
        </div>
    </div>
    <?php
}

if ($isTeacher) {
    $stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $stmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $stmt->fetch();

    if (!$teacher) {
        render_error_page('Teacher profile not found.', 404);
    }
    $teacherId = $teacher['id'];

    // Classes no longer have one fixed teacher — a teacher's board shows every
    // branch they're assigned to (teacher_branches) that has active classes,
    // not just classes.teacher_id.
    $branchStmt = $pdo->prepare("
        SELECT DISTINCT b.id, b.branch_name, b.branch_code
        FROM branches b
        INNER JOIN classes c ON b.id = c.branch_id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE b.id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
          AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
        ORDER BY b.branch_name
    ");
    $branchStmt->execute(['teacher_id' => $teacherId]);
} else {
    // Branch admin: the picker holds their own branch only, so every board,
    // roster and mark below is confined to it — $selectedBranch has to come
    // from this list, and a ?branch_id= for anywhere else simply finds nothing.
    $branchParams = [];
    $branchSql = "
        SELECT DISTINCT b.id, b.branch_name, b.branch_code
        FROM branches b
        INNER JOIN classes c ON b.id = c.branch_id
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
    " . branch_scope_sql('b.id', $branchParams) . "
        ORDER BY b.branch_name
    ";
    $branchStmt = $pdo->prepare($branchSql);
    $branchStmt->execute($branchParams);
}

$branches = $branchStmt->fetchAll();

$selectedBranchId = (int)($_GET['branch_id'] ?? 0);
// Branch admin: ignore a ?branch_id= for anywhere else rather than showing an
// empty board — theirs is the only branch this page can ever mean.
if (is_branch_scoped()) {
    $selectedBranchId = (int)current_branch_id();
}
if ($selectedBranchId === 0 && !empty($branches)) {
    $selectedBranchId = (int)$branches[0]['id'];
}

$selectedBranch = null;
foreach ($branches as $branch) {
    if ((int)$branch['id'] === $selectedBranchId) {
        $selectedBranch = $branch;
        break;
    }
}

$sessions = [];

if ($selectedBranch) {
    if ($isTeacher) {
        $stmt = $pdo->prepare("
            SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_code, c.class_name, c.start_date, c.end_date, b.branch_name, b.branch_code,
                   u.full_name AS teacher_name
            FROM class_sessions cs
            INNER JOIN classes c ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            WHERE c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
              AND c.branch_id = :branch_id AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $stmt->execute(['teacher_id' => $teacherId, 'branch_id' => $selectedBranchId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_code, c.class_name, c.start_date, c.end_date, b.branch_name, b.branch_code,
                   u.full_name AS teacher_name
            FROM class_sessions cs
            INNER JOIN classes c ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT JOIN teachers t ON c.teacher_id = t.id
            LEFT JOIN users u ON t.user_id = u.id
            WHERE c.branch_id = :branch_id AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $stmt->execute(['branch_id' => $selectedBranchId]);
    }

    $sessions = $stmt->fetchAll();
}

$days = [
    'MONDAY' => 'Monday', 'TUESDAY' => 'Tuesday', 'WEDNESDAY' => 'Wednesday',
    'THURSDAY' => 'Thursday', 'FRIDAY' => 'Friday', 'SATURDAY' => 'Saturday', 'SUNDAY' => 'Sunday'
];

$sessionsByDay = [];
foreach ($days as $dayKey => $dayLabel) {
    $sessionsByDay[$dayKey] = [];
}

// Attach each session's real date for the selected week.
foreach ($sessions as &$session) {
    $session['session_date'] = getSessionDateForSelectedWeek($selectedDate, $session['day_of_week']);
}
unset($session);

// Per-date "actually coming" counts (roster adjusted by that date's booking
// overrides) rather than a static count of everyone ever enrolled in the class.
$dateStudentCounts = get_session_date_student_counts($pdo, array_map(fn($s) => [
    'class_session_id' => (int)$s['class_session_id'],
    'class_id'          => (int)$s['class_id'],
    'date'              => $s['session_date'],
], $sessions));

$allSessionIds = [];
$allDates = [];
foreach ($sessions as $session) {
    $session['student_count'] = $dateStudentCounts[$session['class_session_id'] . '|' . $session['session_date']] ?? 0;
    $sessionsByDay[$session['day_of_week']][] = $session;
    $allSessionIds[] = (int)$session['class_session_id'];
    $allDates[$session['session_date']] = true;
}

// Batched count of already-recorded attendance per (session, date).
$attCounts = [];
$cancelled = [];
if (!empty($allSessionIds)) {
    $idPh   = implode(',', array_fill(0, count($allSessionIds), '?'));
    $datePh = implode(',', array_fill(0, count($allDates), '?'));
    $countStmt = $pdo->prepare("
        SELECT class_session_id, attendance_date, COUNT(*) AS cnt
        FROM attendance
        WHERE class_session_id IN ($idPh) AND attendance_date IN ($datePh)
        GROUP BY class_session_id, attendance_date
    ");
    $countStmt->execute(array_merge($allSessionIds, array_keys($allDates)));
    foreach ($countStmt->fetchAll() as $r) {
        $attCounts[$r['class_session_id'] . '|' . $r['attendance_date']] = (int)$r['cnt'];
    }

    // Sessions marked "not held" (cancelled / public holiday) for the shown dates.
    $cancelStmt = $pdo->prepare("
        SELECT class_session_id, session_date, reason
        FROM class_session_cancellations
        WHERE class_session_id IN ($idPh) AND session_date IN ($datePh)
    ");
    $cancelStmt->execute(array_merge($allSessionIds, array_keys($allDates)));
    foreach ($cancelStmt->fetchAll() as $r) {
        $cancelled[$r['class_session_id'] . '|' . $r['session_date']] = $r['reason'];
    }
}

// Who's actually confirmed to teach each occurrence shown (a takeover may differ
// from the class's default teacher) — batched over the whole set of dates shown.
$occTeachers = [];
if (!empty($allSessionIds)) {
    $occTeachers = get_session_teachers_for_range($pdo, $allSessionIds, min(array_keys($allDates)), max(array_keys($allDates)));
}

// Replacement / makeup classes scheduled within the selected week.
$weekStart = getSessionDateForSelectedWeek($selectedDate, 'MONDAY');
$weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));

$replParams = ['ws' => $weekStart, 'we' => $weekEnd, 'bid' => $selectedBranchId];
$replSql = "
    SELECT r.replacement_date, r.start_time, r.end_time, r.note,
           r.original_class_session_id, r.original_date,
           c.id AS class_id, c.class_code, c.class_name
    FROM class_session_replacements r
    INNER JOIN classes c ON r.class_id = c.id
    WHERE r.replacement_date BETWEEN :ws AND :we
      AND c.branch_id = :bid
";
if ($isTeacher) {
    $replSql .= " AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :tid) ";
    $replParams['tid'] = $teacherId;
}
$replSql .= " ORDER BY r.replacement_date, r.start_time";
$replStmt = $pdo->prepare($replSql);
$replStmt->execute($replParams);
$replacements = $replStmt->fetchAll();

$selectedDayKey   = strtoupper(date('l', strtotime($selectedDate)));
$panelSessions    = $sessionsByDay[$selectedDayKey] ?? [];
$selectedDateLabel = date('l, j M Y', strtotime($selectedDate));
$isSelectedToday  = ($selectedDate === app_today());
$nowTs            = app_now();

// Other days (everything except the selected day) for the catch-up accordion.
$otherDays = [];
foreach ($days as $dayKey => $dayLabel) {
    if ($dayKey !== $selectedDayKey && !empty($sessionsByDay[$dayKey])) {
        $otherDays[$dayKey] = $dayLabel;
    }
}

$todayStr     = app_today();
$yesterdayStr = date('Y-m-d', strtotime('-1 day', app_now()));

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<style>
    .branch-filter { display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:18px; }
    .branch-filter select, .branch-filter input[type="date"] {
        padding:10px 14px; border:1px solid var(--border); border-radius:8px; min-width:200px;
        background:var(--input-bg); font-family:'Inter',Arial,sans-serif; color:var(--text-main);
    }
    .branch-filter button { padding:10px 20px; border:none; background:#2c160d; color:#f5eee4; border-radius:8px; cursor:pointer; font-weight:600; }
    .date-quick { display:flex; gap:8px; }
    .date-quick a { padding:8px 14px; border:1px solid var(--border); border-radius:8px; background:var(--card-bg); color:var(--text-body); font-weight:600; font-size:13px; }
    .date-quick a.active { background:var(--primary); color:#fff; border-color:var(--primary); }

    .att-section-title { font-size:18px; font-weight:700; color:var(--text-main); margin:6px 0 4px; }
    .att-section-sub { color:var(--text-muted); margin:0 0 16px; }

    .class-list { display:grid; grid-template-columns:repeat(auto-fill, minmax(290px, 1fr)); gap:14px; }
    .class-card { background:var(--card-bg); border-left:6px solid #8b451e; border-radius:14px; padding:16px; box-shadow:0 4px 14px rgba(44,22,13,0.08); }
    .class-card-title { font-size:16px; font-weight:700; color:var(--text-main); margin-bottom:4px; display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
    .class-card-code { font-size:11px; color:var(--text-muted); font-weight:700; margin-bottom:12px; letter-spacing:.5px; text-transform:uppercase; }
    .class-detail { display:flex; gap:8px; font-size:14px; color:var(--text-body); margin-bottom:6px; }
    .class-detail-label { font-weight:700; color:var(--text-main); min-width:56px; font-size:12px; text-transform:uppercase; letter-spacing:.3px; }

    .class-card-footer { margin-top:12px; display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; padding-top:12px; border-top:1px solid var(--border-light); }
    .student-pill { background:rgba(139,69,30,0.08); border:1px solid rgba(139,69,30,0.15); color:#6e3415; font-size:12px; font-weight:700; padding:5px 10px; border-radius:999px; }

    .att-badge { font-size:12px; font-weight:700; padding:5px 10px; border-radius:999px; }
    .att-badge-yes     { background:#e3f3ea; color:#1b5e3f; }
    .att-badge-partial { background:#fdf0d8; color:#9a6700; }
    .att-badge-no      { background:#fbe3e1; color:#a3271b; }
    .att-badge-none    { background:#eee; color:#666; }

    .card-actions { margin-top:14px; display:flex; align-items:center; gap:14px; }
    .att-take-btn { flex:1; text-align:center; background:var(--primary); color:#fff; padding:11px 16px; border-radius:8px; font-weight:700; font-size:15px; }
    .att-take-btn:hover { background:var(--primary-dark); color:#fff; text-decoration:none; }
    .att-view-link { color:var(--primary); font-weight:700; font-size:14px; }

    .now-tag { font-size:12px; font-weight:700; color:#fff; background:#2d6a4f; padding:3px 9px; border-radius:999px; }

    .today-panel { border:2px solid var(--primary); border-radius:16px; padding:20px; margin-bottom:24px; background:var(--card-bg); }

    .attendance-accordion { display:flex; flex-direction:column; gap:14px; }
    .day-section { background:var(--card-bg); border:1px solid var(--border-light); border-radius:16px; overflow:hidden; }
    .day-toggle { width:100%; border:none; background:var(--page-bg); padding:16px 20px; display:flex; justify-content:space-between; align-items:center; cursor:pointer; text-align:left; }
    .day-title { font-size:16px; font-weight:700; color:var(--text-main); }
    .chevron { transition:transform .2s ease; color:var(--text-muted); margin-right:10px; }
    .day-section.open .chevron { transform:rotate(90deg); }
    .class-count { font-size:11px; background:rgba(139,69,30,0.12); color:#6e3415; border-radius:999px; padding:5px 12px; font-weight:700; }
    .day-content { display:none; padding:16px; }
    .day-section.open .day-content { display:block; }
    .empty-calendar-message { padding:20px; color:var(--text-muted); background:var(--page-bg); border-radius:12px; font-style:italic; }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Board</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if (empty($branches)): ?>
                <p class="empty-calendar-message">No branch with active classes available.</p>
            <?php else: ?>
                <form method="get" class="branch-filter">
                    <?php if (count($branches) > 1): ?>
                        <label><strong>Branch:</strong></label>
                        <select name="branch_id" onchange="this.form.submit()">
                            <?php foreach ($branches as $branch): ?>
                                <option value="<?php echo e($branch['id']); ?>" <?php echo (int)$branch['id'] === $selectedBranchId ? 'selected' : ''; ?>>
                                    <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="hidden" name="branch_id" value="<?php echo e($selectedBranchId); ?>">
                    <?php endif; ?>

                    <label><strong>Date:</strong></label>
                    <input type="date" name="date" value="<?php echo e($selectedDate); ?>">
                    <button type="submit">View</button>

                    <span class="date-quick">
                        <a class="<?php echo $selectedDate === $todayStr ? 'active' : ''; ?>"
                           href="?branch_id=<?php echo e($selectedBranchId); ?>&date=<?php echo e($todayStr); ?>">Today</a>
                        <a class="<?php echo $selectedDate === $yesterdayStr ? 'active' : ''; ?>"
                           href="?branch_id=<?php echo e($selectedBranchId); ?>&date=<?php echo e($yesterdayStr); ?>">Yesterday</a>
                    </span>
                </form>

                <?php if (empty($sessions)): ?>
                    <p class="empty-calendar-message">No active class sessions found for this branch.</p>
                <?php else: ?>

                    <!-- Selected-day panel: the day you're marking -->
                    <div class="today-panel">
                        <div class="att-section-title">
                            <?php echo $isSelectedToday ? 'Today' : 'Classes'; ?> — <?php echo e($selectedDateLabel); ?>
                        </div>
                        <p class="att-section-sub">
                            <?php echo e($selectedBranch['branch_name']); ?> · tap <strong>Take Attendance</strong> to mark a class.
                        </p>

                        <?php if (empty($panelSessions)): ?>
                            <p class="empty-calendar-message">No classes scheduled on <?php echo e($selectedDateLabel); ?>.</p>
                        <?php else: ?>
                            <div class="class-list">
                                <?php foreach ($panelSessions as $session): ?>
                                    <?php renderClassCard($session, $selectedDate, $attCounts, $isSelectedToday, $nowTs, $cancelled, $occTeachers); ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Other days of the week -->
                    <?php if (!empty($otherDays)): ?>
                        <div class="att-section-title">Other days this week</div>
                        <p class="att-section-sub">Catch up on a class from another day.</p>

                        <div class="attendance-accordion">
                            <?php foreach ($otherDays as $dayKey => $dayLabel): ?>
                                <?php $daySessions = $sessionsByDay[$dayKey]; ?>
                                <div class="day-section" data-day-section>
                                    <button type="button" class="day-toggle" onclick="toggleDay(this)">
                                        <span><span class="chevron">▶</span><span class="day-title"><?php echo e($dayLabel); ?></span></span>
                                        <span class="class-count"><?php echo count($daySessions); ?> sessions</span>
                                    </button>
                                    <div class="day-content">
                                        <div class="class-list">
                                            <?php foreach ($daySessions as $session): ?>
                                                <?php renderClassCard($session, $selectedDate, $attCounts, $isSelectedToday, $nowTs, $cancelled, $occTeachers); ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($replacements)): ?>
                        <div class="att-section-title">Replacement classes this week</div>
                        <p class="att-section-sub">One-off makeup sessions for <?php echo e(date('j M', strtotime($weekStart))); ?>–<?php echo e(date('j M', strtotime($weekEnd))); ?>.</p>
                        <div class="class-list">
                            <?php foreach ($replacements as $r): ?>
                                <?php $rc = classColor((int)$r['class_id']); ?>
                                <div class="class-card" style="border-color:<?php echo $rc['border']; ?>;">
                                    <div class="class-card-title">
                                        <?php echo e($r['class_name']); ?>
                                        <span class="now-tag" style="background:#7c3aed;">Replacement</span>
                                    </div>
                                    <div class="class-card-code"><?php echo e($r['class_code']); ?></div>
                                    <div class="class-detail"><span class="class-detail-label">Date</span><span><?php echo e(date('D, j M', strtotime($r['replacement_date']))); ?></span></div>
                                    <div class="class-detail"><span class="class-detail-label">Time</span><span><?php echo e(substr($r['start_time'], 0, 5)); ?> – <?php echo e(substr($r['end_time'], 0, 5)); ?></span></div>
                                    <div class="class-detail"><span class="class-detail-label">Teacher</span><span>
                                        <?php $rTeacherName = $occTeachers[$r['original_class_session_id'] . '|' . $r['replacement_date']]['full_name'] ?? null; ?>
                                        <?php echo $rTeacherName ? e($rTeacherName) : '<span class="muted-text">Unassigned</span>'; ?>
                                    </span></div>
                                    <div class="class-detail"><span class="class-detail-label">Makeup of</span><span><?php echo e(date('j M', strtotime($r['original_date']))); ?></span></div>
                                    <?php if ($r['note'] !== ''): ?>
                                    <div class="class-detail"><span class="class-detail-label">Note</span><span><?php echo e($r['note']); ?></span></div>
                                    <?php endif; ?>
                                    <div class="card-actions">
                                        <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo (int)$r['original_class_session_id']; ?>&date=<?php echo e($r['replacement_date']); ?>" class="att-take-btn">
                                            <?php echo can('create', 'module_attendance') ? 'Take Attendance' : 'View Attendance'; ?>
                                        </a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

<script>
    function toggleDay(button) {
        button.closest('[data-day-section]').classList.toggle('open');
    }
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
