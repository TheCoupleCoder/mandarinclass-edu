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
    FROM classes
    WHERE status = 'ACTIVE'
");

$totalClassesStmt->execute();

$totalClasses = $totalClassesStmt->fetch()['total'] ?? 0;

$totalStudentsStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT sc.student_id) AS total
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    WHERE c.status = 'ACTIVE'
");

$totalStudentsStmt->execute();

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
          AND NOT EXISTS (
              SELECT 1
              FROM attendance a
              WHERE a.class_session_id = cs.id
                AND a.attendance_date = :today
          )
    ");

    $pendingAttendanceStmt->execute([
        'today_day'  => $todayDay,
        'today'      => $today,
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
        b.branch_name
    ORDER BY
        FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
        cs.start_time
");

$upcomingSessionsStmt->execute();

$upcomingSessions = $upcomingSessionsStmt->fetchAll();

$weekDays = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
$sessionsByDay = array_fill_keys($weekDays, []);
foreach ($upcomingSessions as $s) {
    $sessionsByDay[$s['day_of_week']][] = $s;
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

<main class="main-content">
    <div class="topbar">
        <h1>Teacher Dashboard</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Welcome, <?php echo e($teacher['full_name']); ?></h2>
            <p class="muted-text">
                Employee Code: <strong><?php echo e($teacher['employee_code']); ?></strong>
                <?php if (!empty($teacher['specialization'])): ?>
                    | Specialization: <strong><?php echo e($teacher['specialization']); ?></strong>
                <?php endif; ?>
            </p>
        </div>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Classes</h3>
                <div class="number"><?php echo e($totalClasses); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Students</h3>
                <div class="number"><?php echo e($totalStudents); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Today’s Sessions</h3>
                <div class="number"><?php echo count($todaySessions); ?></div>
            </div>

            <?php if ($showAttendance): ?>
            <div class="dashboard-card">
                <h3>Pending Attendance</h3>
                <div class="number"><?php echo e($pendingAttendance); ?></div>
            </div>
            <?php endif; ?>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Today’s Sessions</h2>
                    <p class="muted-text">
                        <?php echo e($today); ?>, <?php echo e($todayDay); ?>
                    </p>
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
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($todaySessions)): ?>
                        <tr>
                            <td data-label="" colspan="5">No sessions scheduled today.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($todaySessions as $session):
                        $occTeacher = $sessionTeachers[$session['class_session_id'] . '|' . $today] ?? null;
                        $isMine     = $occTeacher && $occTeacher['teacher_id'] === (int)$teacherId;
                    ?>
                        <tr>
                            <td data-label="Time">
                                <?php echo e(substr($session['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($session['end_time'], 0, 5)); ?>
                            </td>

                            <td data-label="Class">
                                <?php echo e($session['class_name']); ?><br>
                                <small><?php echo e($session['class_code']); ?></small>
                            </td>

                            <td data-label="Branch"><?php echo e($session['branch_name']); ?></td>

                            <td data-label="Students"><?php echo e($session['student_count']); ?></td>

                            <td data-label="">
                                <?php if ($showAttendance): ?>
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/take.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    Take Attendance
                                </a>
                                |
                                <a href="<?php echo BASE_URL; ?>/modules/admin/attendance/view.php?class_session_id=<?php echo e($session['class_session_id']); ?>&date=<?php echo e($today); ?>">
                                    View
                                </a>
                                <br>
                                <?php endif; ?>
                                <span class="session-teacher-control" data-session="<?php echo (int)$session['class_session_id']; ?>" data-date="<?php echo e($today); ?>">
                                    <?php if ($isMine): ?>
                                        <span class="pill pill-success">You're teaching</span>
                                        <button type="button" class="btn-link action-danger sessReleaseBtn">Release</button>
                                    <?php elseif ($occTeacher): ?>
                                        <small class="muted-text">Taken over by <?php echo e($occTeacher['full_name']); ?></small>
                                    <?php else: ?>
                                        <button type="button" class="btn-link sessTakeOverBtn">Take Over</button>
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
                <?php
                $cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];
                $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s));
                ?>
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
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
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
                                        <button type="button" class="btn-link sessTakeOverBtn">Take Over <?php echo e(date('j M', strtotime($occDate))); ?></button>
                                    <?php endif; ?>
                                    <small class="control-status muted-text"></small>
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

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