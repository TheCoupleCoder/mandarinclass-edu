<?php
$pageTitle = 'Teacher Dashboard';

require_once __DIR__ . '/../../includes/header.php';

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');

require_once __DIR__ . '/../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_class_session_teacher_assignments_table($pdo);

$today = date('Y-m-d');
$todayDay = strtoupper(date('l'));

$teacherStmt = $pdo->prepare("
    SELECT 
        t.id AS teacher_id,
        t.employee_code,
        t.specialization,
        u.full_name,
        u.email
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.user_id = :user_id
    LIMIT 1
");

$teacherStmt->execute([
    'user_id' => $_SESSION['user_id']
]);

$teacher = $teacherStmt->fetch();

if (!$teacher) {
    render_error_page('Teacher profile not found.', 404);
}

$teacherId = $teacher['teacher_id'];

$totalClassesStmt = $pdo->prepare("
    SELECT COUNT(*) AS total
    FROM classes c
    WHERE c.status = 'ACTIVE'
      AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
");

$totalClassesStmt->execute(['teacher_id' => $teacherId]);

$totalClasses = $totalClassesStmt->fetch()['total'] ?? 0;

$totalStudentsStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT sc.student_id) AS total
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    WHERE c.status = 'ACTIVE'
      AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
");

$totalStudentsStmt->execute(['teacher_id' => $teacherId]);

$totalStudents = $totalStudentsStmt->fetch()['total'] ?? 0;

$todaySessionsStmt = $pdo->prepare("
    SELECT 
        cs.id AS class_session_id,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        b.branch_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE cs.day_of_week = :today_day
      AND c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
    GROUP BY
        cs.id,
        cs.start_time,
        cs.end_time,
        c.id,
        c.class_name,
        c.class_code,
        b.branch_name
    ORDER BY cs.start_time ASC
");

$todaySessionsStmt->execute([
    'today_day' => $todayDay
]);

$todaySessions = $todaySessionsStmt->fetchAll();

$showAttendance = is_feature_enabled('module_attendance');

$pendingAttendance = 0;
if ($showAttendance) {
    $pendingAttendanceStmt = $pdo->prepare("
        SELECT COUNT(*) AS total
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.day_of_week = :today_day
          AND c.status = 'ACTIVE'
          AND cs.status = 'ACTIVE'
          AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
          AND NOT EXISTS (
              SELECT 1
              FROM attendance a
              WHERE a.class_session_id = cs.id
                AND a.attendance_date = :today
          )
    ");

    $pendingAttendanceStmt->execute([
        'today_day'   => $todayDay,
        'today'       => $today,
        'teacher_id'  => $teacherId,
    ]);

    $pendingAttendance = $pendingAttendanceStmt->fetch()['total'] ?? 0;
}

$upcomingSessionsStmt = $pdo->prepare("
    SELECT
        cs.id AS class_session_id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id AS class_id,
        c.class_name,
        c.class_code,
        c.branch_id,
        b.branch_name,
        COUNT(sc.student_id) AS student_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN student_classes sc ON c.id = sc.class_id
    WHERE c.status = 'ACTIVE'
      AND cs.status = 'ACTIVE'
    GROUP BY
        cs.id,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        c.id,
        c.class_name,
        c.class_code,
        c.branch_id,
        b.branch_name
    ORDER BY
        FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
        cs.start_time
");

$upcomingSessionsStmt->execute();

$upcomingSessions = $upcomingSessionsStmt->fetchAll();

// Grouped by branch first, then by weekday within each branch — same layout
// as the admin dashboard's "This Week's Classes" board.
$weekDays = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
$weekByBranch = [];
foreach ($upcomingSessions as $s) {
    if ($s['day_of_week'] === $todayDay) {
        continue; // today is already surfaced in the "Today's Sessions" table above
    }
    $bid = (int)$s['branch_id'];
    if (!isset($weekByBranch[$bid])) {
        $weekByBranch[$bid] = [
            'branch_name' => $s['branch_name'],
            'days'        => array_fill_keys($weekDays, []),
            'count'       => 0,
        ];
    }
    if (isset($weekByBranch[$bid]['days'][$s['day_of_week']])) {
        $weekByBranch[$bid]['days'][$s['day_of_week']][] = $s;
        $weekByBranch[$bid]['count']++;
    }
}
uasort($weekByBranch, fn($a, $b) => strcasecmp($a['branch_name'], $b['branch_name']));

// Default the branch-tab board to a branch the teacher is actually assigned to,
// instead of whichever branch sorts first alphabetically.
$teacherBranchIdsStmt = $pdo->prepare("SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id");
$teacherBranchIdsStmt->execute(['teacher_id' => $teacherId]);
$teacherBranchIds = array_map('intval', array_column($teacherBranchIdsStmt->fetchAll(), 'branch_id'));

$defaultBranchId = null;
foreach ($weekByBranch as $bid => $branchData) {
    if (in_array($bid, $teacherBranchIds, true)) {
        $defaultBranchId = $bid;
        break;
    }
}
if ($defaultBranchId === null && !empty($weekByBranch)) {
    $defaultBranchId = array_key_first($weekByBranch);
}

// Who's currently assigned to teach each occurrence this week — batched into one
// query rather than per-row, keyed "class_session_id|date" (see set-teacher.php /
// release-teacher.php, the "Take Over" / "Release" endpoints these buttons call).
$weekStart = getSessionDateForSelectedWeek($today, 'MONDAY');
$weekEnd   = date('Y-m-d', strtotime($weekStart . ' +6 days'));
$sessionIdsThisWeek = array_unique(array_merge(
    array_column($todaySessions, 'class_session_id'),
    array_column($upcomingSessions, 'class_session_id')
));
$sessionTeachers = get_session_teachers_for_range($pdo, $sessionIdsThisWeek, $weekStart, $weekEnd);

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<style>
    /* "Take Over" needs to stand out from the plain Take Attendance / View / Release
       text links next to it — it's the action a teacher is most likely scanning for
       on an unassigned session, so it gets its own button, styled like .primary-btn
       (soft vertical gradient + colored shadow) but in green instead of brand brown. */
    .take-over-btn {
        display:inline-flex; align-items:center; gap:6px;
        background:linear-gradient(180deg, #37a373 0%, #1f7a52 100%);
        color:#fff; border:none;
        padding:10px 20px; border-radius:10px; font-weight:700; font-size:13px;
        letter-spacing:.2px; cursor:pointer; white-space:nowrap;
        box-shadow:0 3px 10px rgba(31,122,82,.32);
        transition:all .18s ease;
    }
    .take-over-btn:hover {
        background:linear-gradient(180deg, #2c8b63 0%, #14563a 100%);
        transform:translateY(-1px);
        box-shadow:0 5px 14px rgba(20,86,58,.4);
    }
    .take-over-btn:active { transform:translateY(0); box-shadow:0 2px 6px rgba(20,86,58,.35); }
    .take-over-btn:disabled { opacity:.6; cursor:default; transform:none; box-shadow:none; }
    .unassigned-flag {
        display:inline-block; font-size:11px; font-weight:700; color:#9a6700;
        background:#fdf0d8; padding:2px 8px; border-radius:999px; margin-bottom:6px;
        text-transform:uppercase; letter-spacing:.3px;
    }

    /* Branch tabs for "My Weekly Sessions" — segmented pill control, one board shown at a time. */
    .branch-tabs {
        display: flex; gap: 4px; flex-wrap: wrap;
        background: var(--card-bg, #fffaf5);
        border: 1px solid var(--border-light, #e8ddd3);
        border-radius: 14px;
        padding: 5px;
        margin-bottom: 18px;
    }
    .branch-tab {
        display: inline-flex; align-items: center; gap: 8px;
        background: transparent; border: none; border-radius: 10px;
        padding: 9px 16px; cursor: pointer; white-space: nowrap;
        font-family: 'Inter', Arial, sans-serif; font-size: 13.5px; font-weight: 600;
        color: var(--text-muted, #6d584a);
        transition: background .18s ease, color .18s ease, box-shadow .18s ease;
    }
    .branch-tab:hover { background: rgba(139, 69, 30, .08); color: var(--primary-dark, #6e3415); }
    .branch-tab.active {
        background: linear-gradient(180deg, #9c5226 0%, var(--primary-dark) 100%);
        color: #fff;
        box-shadow: 0 3px 10px rgba(139, 69, 30, .3);
    }
    .branch-tab-count {
        font-family: 'Inter', Arial, sans-serif;
        font-size: 11px; font-weight: 700; min-width: 20px; text-align: center;
        background: rgba(139, 69, 30, .12); color: var(--primary-dark, #6e3415);
        padding: 2px 8px; border-radius: 999px;
    }
    .branch-tab.active .branch-tab-count { background: rgba(255, 255, 255, .25); color: #fff; }
    .branch-tab-panel { display: none; }
    .branch-tab-panel.active { display: block; animation: branchTabFade .18s ease; }
    @keyframes branchTabFade {
        from { opacity: 0; transform: translateY(3px); }
        to   { opacity: 1; transform: none; }
    }

    /* Pending Attendance card doubles as a link now — give it a persistent
       (not just hover) accent bar when there's actually something pending. */
    .dashboard-card-alert::after {
        opacity: 1;
        background: linear-gradient(90deg, #d9534f 0%, #a83229 100%);
    }

    /* "Now" / "Next" badges on the Today's Sessions table, so a teacher can spot
       the current or upcoming class without reading every start time. */
    .pill-live, .pill-next {
        display: inline-flex; align-items: center; gap: 4px;
        font-size: 10px; font-weight: 800; text-transform: uppercase;
        letter-spacing: .4px; padding: 2px 8px; border-radius: 999px;
        margin-left: 8px; vertical-align: middle;
    }
    .pill-live { background: #fdeaea; color: #c0392b; }
    .pill-live::before {
        content: ''; width: 6px; height: 6px; border-radius: 50%; background: #c0392b;
        animation: pillLivePulse 1.4s ease-in-out infinite;
    }
    @keyframes pillLivePulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
    .pill-next { background: var(--border-light); color: var(--text-muted); }
    tr.session-row-live { background: rgba(192, 57, 43, .06); }
    tr.session-row-next { background: rgba(109, 88, 74, .05); }

    /* Slim welcome line instead of a full content-card — the greeting itself
       carries little day-to-day value, so it shouldn't push the actionable
       cards further down the page. */
    .teacher-welcome-bar {
        display: flex; align-items: baseline; flex-wrap: wrap; gap: 8px;
        margin-bottom: 18px;
    }
    .teacher-welcome-name {
        font-family: 'Playfair Display', serif; font-size: 19px; font-weight: 700;
        color: var(--text-main);
    }
    .teacher-welcome-meta { font-size: 13px; color: var(--text-muted); }

    /* Offset for the sticky topbar when the "Today's Sessions" stat card
       jumps down to this section via #today-sessions. */
    #today-sessions { scroll-margin-top: 90px; }

    /* Take Attendance / View, greyed out until the teacher has taken over an
       unassigned (or someone else's) session — nudges "claim it first". */
    .disabled-link {
        color: var(--text-muted); opacity: .55; cursor: not-allowed;
        text-decoration: none;
    }
</style>

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Dashboard</h1>
    </div>

    <div class="page-content">
        <div class="teacher-welcome-bar">
            <span class="teacher-welcome-name">Welcome, <?php echo e($teacher['full_name']); ?></span>
            <span class="teacher-welcome-meta">
                <?php echo e($teacher['employee_code']); ?>
                <?php if (!empty($teacher['specialization'])): ?>
                    &middot; <?php echo e($teacher['specialization']); ?>
                <?php endif; ?>
            </span>
        </div>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Branch Classes</h3>
                <div class="number"><?php echo e($totalClasses); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>My Students</h3>
                <div class="number"><?php echo e($totalStudents); ?></div>
            </div>

            <a href="#today-sessions" class="dashboard-card">
                <h3>Today’s Sessions</h3>
                <div class="number"><?php echo count($todaySessions); ?></div>
            </a>

            <?php if ($showAttendance): ?>
            <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" class="dashboard-card<?php echo $pendingAttendance > 0 ? ' dashboard-card-alert' : ''; ?>">
                <h3>Pending Attendance</h3>
                <div class="number"><?php echo e($pendingAttendance); ?></div>
            </a>
            <?php endif; ?>
        </div>

        <div class="content-card" id="today-sessions">
            <div class="page-title-row">
                <div>
                    <h2><?php echo e($today); ?> <span class="muted-text" style="font-weight:400;">(<?php echo e($todayDay); ?>)</span></h2>
                </div>

                <?php if ($showAttendance): ?>
                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/index.php" class="primary-btn">
                    Attendance Board
                </a>
                <?php endif; ?>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Time</th>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Students</th>
                        <th>Attendance</th>
                        <th>Teacher</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($todaySessions)): ?>
                        <tr>
                            <td data-label="" colspan="6">No sessions scheduled today.</td>
                        </tr>
                    <?php endif; ?>

                    <?php $nowTime = date('H:i:s'); $nextMarked = false; ?>
                    <?php foreach ($todaySessions as $session):
                        $occTeacher = $sessionTeachers[$session['class_session_id'] . '|' . $today] ?? null;
                        $isMine     = $occTeacher && $occTeacher['teacher_id'] === (int)$teacherId;
                        $isLive     = $nowTime >= $session['start_time'] && $nowTime < $session['end_time'];
                        $isNext     = !$isLive && !$nextMarked && $session['start_time'] > $nowTime;
                        if ($isNext) { $nextMarked = true; }
                    ?>
                        <tr class="<?php echo $isLive ? 'session-row-live' : ($isNext ? 'session-row-next' : ''); ?>">
                            <td data-label="Time">
                                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($session['end_time'], 0, 5)); ?>
                                <?php if ($isLive): ?>
                                    <span class="pill pill-live">Now</span>
                                <?php elseif ($isNext): ?>
                                    <span class="pill pill-next">Next</span>
                                <?php endif; ?>
                            </td>

                            <td data-label="Class">
                                <?php echo e($session['class_name']); ?><br>
                                <small><?php echo e($session['class_code']); ?></small>
                            </td>

                            <td data-label="Branch"><?php echo e($session['branch_name']); ?></td>

                            <td data-label="Students"><?php echo e($session['student_count']); ?></td>

                            <td data-label="Attendance">
                                <?php if ($showAttendance && $isMine): ?>
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/take.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    Take Attendance
                                </a>
                                <br>
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    View
                                </a>
                                <?php elseif ($showAttendance): ?>
                                <span class="disabled-link" title="Take over this session to manage its attendance">Take Attendance</span>
                                <br>
                                <span class="disabled-link" title="Take over this session to manage its attendance">View</span>
                                <?php else: ?>
                                <span class="muted-text">&mdash;</span>
                                <?php endif; ?>
                            </td>

                            <td data-label="Teacher">
                                <span class="session-teacher-control" data-session="<?php echo (int)$session['class_session_id']; ?>" data-date="<?php echo e($today); ?>">
                                    <?php if ($isMine): ?>
                                        <span class="pill pill-success">You're teaching</span>
                                        <button type="button" class="btn-link action-danger sessReleaseBtn">Release</button>
                                    <?php elseif ($occTeacher): ?>
                                        <small class="muted-text">Taken over by <?php echo e($occTeacher['full_name']); ?></small>
                                    <?php else: ?>
                                        <span class="unassigned-flag" style="display:block;width:fit-content;">Unassigned</span>
                                        <button type="button" class="take-over-btn sessTakeOverBtn">Take Over</button>
                                    <?php endif; ?>
                                    <small class="control-status muted-text"></small>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>My Weekly Sessions</h2>
                    <p class="muted-text">All active weekly sessions across every branch — any teacher can take over any session.</p>
                </div>
                <a href="<?php echo BASE_URL; ?>/modules/teacher/classes/index.php" class="primary-btn">Manage My Classes</a>
            </div>

            <?php if (empty($upcomingSessions)): ?>
                <div class="kanban-empty">No active sessions assigned.</div>
            <?php else: ?>
                <?php $cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415']; ?>

                <div class="branch-tabs" role="tablist">
                    <?php $branchTabIndex = 0; ?>
                    <?php foreach ($weekByBranch as $bid => $branchData): ?>
                    <button type="button" role="tab" class="branch-tab<?php echo $bid === $defaultBranchId ? ' active' : ''; ?>" data-branch-tab="<?php echo $branchTabIndex; ?>">
                        <?php echo e($branchData['branch_name']); ?>
                        <span class="branch-tab-count"><?php echo $branchData['count']; ?></span>
                    </button>
                    <?php $branchTabIndex++; ?>
                    <?php endforeach; ?>
                </div>

                <div class="branch-tab-panels">
                    <?php $branchTabIndex = 0; ?>
                    <?php foreach ($weekByBranch as $bid => $branchData): ?>
                    <div class="branch-tab-panel<?php echo $bid === $defaultBranchId ? ' active' : ''; ?>" data-branch-panel="<?php echo $branchTabIndex; ?>">
                        <?php $activeDays = array_filter($branchData['days'], fn($s) => !empty($s)); ?>
                        <div class="kanban-board">
                            <?php foreach ($activeDays as $day => $sessions): ?>
                            <div class="kanban-col">
                                <div class="kanban-col-header">
                                    <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                                    <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                                </div>

                                <?php foreach ($sessions as $s):
                                    $accentColor = $cardColors[$s['class_id'] % count($cardColors)];
                                    $occDate     = getSessionDateForSelectedWeek($today, $day);
                                    $occTeacher  = $sessionTeachers[$s['class_session_id'] . '|' . $occDate] ?? null;
                                    $isMine      = $occTeacher && $occTeacher['teacher_id'] === (int)$teacherId;
                                ?>
                                <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                                    <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                                    <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                                    <div class="kanban-card-footer">
                                        <span class="kanban-card-time">
                                            <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                        </span>
                                        <span class="kanban-card-students">
                                            <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                                        </span>
                                    </div>
                                    <div class="kanban-card-footer" style="border-top:1px dashed var(--border-light);margin-top:8px;padding-top:8px;">
                                        <span class="session-teacher-control" data-session="<?php echo (int)$s['class_session_id']; ?>" data-date="<?php echo e($occDate); ?>">
                                            <?php if ($isMine): ?>
                                                <span class="pill pill-success">You're teaching <?php echo e(date('j M', strtotime($occDate))); ?></span>
                                                <button type="button" class="btn-link action-danger sessReleaseBtn">Release</button>
                                            <?php elseif ($occTeacher): ?>
                                                <small class="muted-text">Taken over by <?php echo e($occTeacher['full_name']); ?> (<?php echo e(date('j M', strtotime($occDate))); ?>)</small>
                                            <?php else: ?>
                                                <span class="unassigned-flag" style="display:block;width:fit-content;">Unassigned</span>
                                                <button type="button" class="take-over-btn sessTakeOverBtn">Take Over <?php echo e(date('j M', strtotime($occDate))); ?></button>
                                            <?php endif; ?>
                                            <small class="control-status muted-text"></small>
                                        </span>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php $branchTabIndex++; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

<script>
(function () {
    var tabs = document.querySelectorAll('.branch-tabs .branch-tab');
    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('active'); });
            document.querySelectorAll('.branch-tab-panels .branch-tab-panel').forEach(function (p) { p.classList.remove('active'); });
            tab.classList.add('active');
            var panel = document.querySelector('.branch-tab-panels .branch-tab-panel[data-branch-panel="' + tab.getAttribute('data-branch-tab') + '"]');
            if (panel) { panel.classList.add('active'); }
        });
    });
})();
</script>

<script>
(function () {
    var CSRF       = '<?php echo e(csrf_token()); ?>';
    var TEACHER_ID = '<?php echo (int)$teacherId; ?>';
    var TAKE_URL   = '<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php';
    var RELEASE_URL = '<?php echo BASE_URL; ?>/modules/admin/attendance/release-teacher.php';

    document.addEventListener('click', function (e) {
        var takeBtn    = e.target.closest('.sessTakeOverBtn');
        var releaseBtn = e.target.closest('.sessReleaseBtn');
        var btn        = takeBtn || releaseBtn;
        if (!btn) { return; }

        var confirmMsg = takeBtn
            ? 'Take over this session? You will be marked as the teacher for this occurrence.'
            : 'Release this session? It will become unassigned again.';
        if (!confirm(confirmMsg)) { return; }

        var wrap   = btn.closest('.session-teacher-control');
        var status = wrap.querySelector('.control-status');
        var body   = new FormData();
        body.append('csrf_token', CSRF);
        body.append('class_session_id', wrap.getAttribute('data-session'));
        body.append('date', wrap.getAttribute('data-date'));
        if (takeBtn) { body.append('teacher_id', TEACHER_ID); }

        btn.disabled = true;
        fetch(takeBtn ? TAKE_URL : RELEASE_URL, {
            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
        })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }); })
            .then(function (d) {
                if (d && d.ok) {
                    window.location.reload();
                } else {
                    btn.disabled = false;
                    if (status) { status.textContent = (d && d.error) ? d.error : 'Could not update.'; }
                }
            })
            .catch(function () {
                btn.disabled = false;
                if (status) { status.textContent = 'Network error.'; }
            });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>