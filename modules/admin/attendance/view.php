<?php
$pageTitle = 'Attendance';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role() && current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('module_attendance');
require_permission('view', 'module_attendance');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_credits_schema($pdo); // credit_ledger used when marking from the matrix
ensure_student_levels_schema($pdo);
ensure_packages_schema($pdo); // packages.price_per_class, for the promote-level credit conversion popup
ensure_class_session_teacher_assignments_table($pdo);
ensure_attendance_flex_columns($pdo);

$classSessionId = (int)($_GET['class_session_id'] ?? 0);

// Date range presets:
//   recent (default) — today's session centred, 2 sessions either side (incl. upcoming)
//   month            — current month up to today
//   custom           — explicit From / To
// A single ?date= / ?makeup_date= (legacy take.php links) recentres "recent".
$seed       = $_GET['makeup_date'] ?? ($_GET['date'] ?? '');
$rangeParam = $_GET['range'] ?? '';
$hasCustom  = isset($_GET['start_date']) || isset($_GET['end_date']);

if ($rangeParam === 'custom' || $hasCustom) {
    $range     = 'custom';
    $startDate = $_GET['start_date'] ?? date('Y-m-01');
    $endDate   = $_GET['end_date']   ?? date('Y-m-d');
} elseif ($rangeParam === 'month') {
    $range     = 'month';
    $startDate = date('Y-m-01');
    $endDate   = date('Y-m-d');
} else {
    $range = 'recent'; // dates computed after the session (weekday) is known
}

$isTeacher = current_user_role() === ROLE_TEACHER;
$teacher   = null;

if ($isTeacher) {
    $teacherStmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :user_id LIMIT 1");
    $teacherStmt->execute(['user_id' => $_SESSION['user_id']]);
    $teacher = $teacherStmt->fetch();

    if (!$teacher) {
        render_error_page('Teacher profile not found.', 404);
    }
}

$sessionStmt = $pdo->prepare("
    SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
           c.id AS class_id, c.class_name, c.class_code, c.status AS class_status,
           c.branch_id, b.branch_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE cs.id = :class_session_id
    LIMIT 1
");
$sessionStmt->execute(['class_session_id' => $classSessionId]);
$session = $sessionStmt->fetch();

if (!$session) {
    redirect('modules/admin/attendance/index.php');
}

// Classes no longer have one fixed teacher — any teacher assigned to the class's
// branch (teacher_branches) may view/take attendance for it.
// Branch admin: this occurrence belongs to a class at another branch.
require_branch_access($session['branch_id']);

if ($isTeacher && !teacher_can_teach_branch($pdo, (int)$teacher['id'], (int)$session['branch_id'])) {
    render_error_page('You are not assigned to this class\'s branch.', 403);
}

if ($range === 'recent') {
    $centerSeed = ($seed !== '' && strtotime($seed) !== false) ? $seed : app_today();
    $centerOcc  = getSessionDateForSelectedWeek($centerSeed, $session['day_of_week']);
    $startDate  = date('Y-m-d', strtotime($centerOcc . ' -14 days'));
    $endDate    = date('Y-m-d', strtotime($centerOcc . ' +14 days'));
}
if ($endDate < $startDate) {
    $endDate = $startDate;
}

$classActive       = (($session['class_status'] ?? '') === 'ACTIVE');
$canTakeAttendance = can('create', 'module_attendance');

// Detailed (chronological) records for the list below the matrix.
$recordsStmt = $pdo->prepare("
    SELECT
        a.id          AS attendance_id,
        a.attendance_date,
        a.status,
        a.remarks,
        a.updated_at,
        s.student_code,
        u.full_name,
        s.status      AS student_status
    FROM attendance a
    INNER JOIN students s ON a.student_id = s.id
    INNER JOIN users   u ON s.user_id    = u.id
    WHERE a.class_session_id = :class_session_id
      AND a.attendance_date  BETWEEN :start_date AND :end_date
    ORDER BY a.attendance_date DESC, u.full_name ASC
");
$recordsStmt->execute([
    'class_session_id' => $classSessionId,
    'start_date'       => $startDate,
    'end_date'         => $endDate,
]);
$records = $recordsStmt->fetchAll();

// The editable matrix. capToday=false / boundToPeriod=false so the register shows
// upcoming sessions and dates outside the nominal class period (attendance may be
// taken there). Cells stay gated by enrolment and "not held".
$register = get_class_session_register($pdo, $classSessionId, $startDate, $endDate, false, false);

// Level + credit balance per student, shown in the register next to each name.
// Both are global now — level is directly assigned per student (see
// student_current_level()) and credits carry across every branch — so this
// is shown for every student who has a level assigned, not scoped to this
// session's branch.
$creditByStudent  = [];
$studentLevelId   = [];
$studentLevelName = [];
foreach ($register['students'] as $st) {
    $sid = (int)$st['id'];
    $lvl = student_current_level($pdo, $sid);
    if ($lvl !== null) {
        $studentLevelId[$sid]   = (int)$lvl['level_id'];
        $studentLevelName[$sid] = $lvl['level_name'];
        $creditByStudent[$sid]  = credit_balance($pdo, $sid, (int)$lvl['level_id']);
    }
}

// Every ACTIVE level (grouped by programme), for the register's level-assign picker.
$levelOptions = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE'
    ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

// Who may convert a student's credit balance when promoting them (see
// promote-level.php) — admins, and a teacher who may promote a level here.
// Both price tiers are needed since a level can have several active packages
// at different price_per_class — the promote popup lets the user pick which
// one governs the conversion.
$canConvertCredits = can_convert_credits_on_promotion();
$levelPricesLow     = $canConvertCredits ? level_prices_map($pdo, 'MIN') : [];
$levelPricesHigh    = $canConvertCredits ? level_prices_map($pdo, 'MAX') : [];

$regCell = [
    'PRESENT' => ['P',  'reg-present'],
    'ABSENT'  => ['A',  'reg-absent'],
    'LATE'    => ['L',  'reg-late'],
    'MC'      => ['MC', 'reg-mc'],
    'HOLIDAY' => ['H',  'reg-holiday'],
];
$regOptions = [
    'UNMARKED' => '·', 'PRESENT' => 'P', 'ABSENT' => 'A',
    'LATE' => 'L', 'MC' => 'MC', 'HOLIDAY' => 'H',
];

// "Not held" occurrences in range, each with any scheduled replacement (manager below).
$cancelledCols = [];
foreach ($register['dates'] as $col) {
    // Every "not held" date needs its management row (undo + remove/schedule replacement),
    // including one whose makeup falls on the same day — that column also carries the
    // is_replacement flag, so gating on !is_replacement would wrongly hide it.
    if ($col['is_cancelled']) {
        $col['replacement'] = get_session_replacement($pdo, $classSessionId, $col['date']);
        $cancelledCols[] = $col;
    }
}

// The register column to highlight: the occurrence the user opened. The exact ?date= /
// ?makeup_date= wins when it's a real column (covers makeup dates and exact occurrences);
// otherwise fall back to that week's regular weekday occurrence (board links pass the
// board's selected day, which may differ from the class's weekday). Null = glow nothing.
$regSelectedDate = null;
$regColDates     = array_column($register['dates'], 'date');
$regSeedExact    = ($seed !== '' && strtotime($seed) !== false) ? date('Y-m-d', strtotime($seed)) : '';
$regSeedOcc      = getSessionDateForSelectedWeek($regSeedExact !== '' ? $regSeedExact : app_today(), $session['day_of_week']);
if ($regSeedExact !== '' && in_array($regSeedExact, $regColDates, true)) {
    $regSelectedDate = $regSeedExact;
} elseif (in_array($regSeedOcc, $regColDates, true)) {
    $regSelectedDate = $regSeedOcc;
}

// When the opened occurrence is itself a replacement (makeup) class, the "mark as not
// held" control is hidden — a replacement can't be cancelled or replaced again. To undo
// it, mark the original date as held (which removes the makeup) from that date's row below.
$viewingReplacement = false;
if ($regSelectedDate !== null) {
    foreach ($register['dates'] as $rc) {
        if ($rc['date'] === $regSelectedDate && !empty($rc['is_replacement'])) {
            $viewingReplacement = true;
            break;
        }
    }
}

// Who taught (or is scheduled to teach) the currently opened occurrence, plus the
// pool of teachers eligible to be picked (any teacher assigned to this branch).
$occTeacher      = $regSelectedDate !== null ? get_session_teacher($pdo, $classSessionId, $regSelectedDate) : null;
$branchTeachers  = teachers_for_branch($pdo, (int)$session['branch_id']);

$statusColors = [
    'PRESENT' => '#166534',
    'ABSENT'  => '#991b1b',
    'LATE'    => '#92400e',
    'MC'      => '#1e40af',
    'HOLIDAY' => '#4b5563',
];


$presetUrl = static function (string $r) use ($classSessionId): string {
    return BASE_URL . '/modules/admin/attendance/view.php?class_session_id=' . (int)$classSessionId . '&range=' . $r;
};

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<style>
    .att-presets { display:flex; gap:8px; flex-wrap:wrap; align-items:flex-end; margin-bottom:18px; }
    .att-presets .pchip { padding:9px 15px; border:1px solid var(--border); border-radius:8px;
                          background:var(--card-bg); color:var(--text-body); font-weight:600; font-size:14px; }
    .att-presets .pchip.active { background:var(--primary); color:#fff; border-color:var(--primary); }
    .att-presets form { display:flex; gap:8px; align-items:flex-end; flex-wrap:wrap; }

    @media (max-width:768px) {
        /* Recent / This month stay side by side; the custom From–To form goes full width. */
        .att-presets .pchip { flex:1 1 auto; text-align:center; }
        .att-presets form { flex:1 1 100%; }
        .att-presets form > div { flex:1 1 0; min-width:0; }
        .att-presets form .filter-input { width:100%; }
        .att-presets form .self-end { flex:1 1 100%; }
        .att-presets form .self-end .pchip { width:100%; }
    }
</style>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Attendance', 'href' => BASE_URL . '/modules/admin/attendance/index.php'],
                ['label' => $session['class_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Attendance</h1>
        </div>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <div class="content-card">
            <h2><?php echo e($session['class_name']); ?></h2>
            <p class="muted-text">
                <?php echo e($session['class_code']); ?> &nbsp;·&nbsp;
                <?php echo e($session['branch_name']); ?> &nbsp;·&nbsp;
                <?php echo e(ucfirst(strtolower($session['day_of_week']))); ?>
                <?php echo e(substr($session['start_time'], 0, 5)); ?>–<?php echo e(substr($session['end_time'], 0, 5)); ?>
            </p>

            <?php if (!$classActive): ?>
                <div class="alert-error">
                    This class is <strong>inactive</strong>. Re-activate it from
                    <a href="<?php echo BASE_URL; ?>/modules/admin/classes/index.php">Classes</a> to take attendance.
                </div>
            <?php endif; ?>

            <div class="att-presets">
                <a class="pchip <?php echo $range === 'recent' ? 'active' : ''; ?>" href="<?php echo $presetUrl('recent'); ?>">Recent</a>
                <a class="pchip <?php echo $range === 'month' ? 'active' : ''; ?>" href="<?php echo $presetUrl('month'); ?>">This month</a>
                <form method="get">
                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                    <input type="hidden" name="range" value="custom">
                    <div>
                        <label>From</label>
                        <input type="date" name="start_date" value="<?php echo e($startDate); ?>" class="filter-input">
                    </div>
                    <div>
                        <label>To</label>
                        <input type="date" name="end_date" value="<?php echo e($endDate); ?>" class="filter-input">
                    </div>
                    <div class="self-end">
                        <button type="submit" class="pchip <?php echo $range === 'custom' ? 'active' : ''; ?>">Custom range</button>
                    </div>
                </form>
            </div>

            <?php if ($canTakeAttendance && $classActive && $regSelectedDate !== null): ?>
                <div class="att-walkin" style="margin:0 0 18px;padding:14px 16px;border:1px solid var(--border-light);border-radius:12px;background:var(--page-bg);">
                    <label style="font-weight:700;font-size:14.5px;">Add a student for <?php echo e(date('D, j M Y', strtotime($regSelectedDate))); ?></label>
                    <p class="muted-text" style="margin:2px 0 8px;">
                        Students aren't locked into a fixed weekly roster — search a name or code, then tap it to book them into this class session.
                    </p>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                        <div style="position:relative;min-width:240px;flex:1 1 320px;max-width:420px;">
                            <input type="text" id="walkInSearch" class="filter-input" style="width:100%;"
                                   placeholder="Search by name or code..." autocomplete="off">
                            <div id="walkInResults" style="display:none;position:absolute;z-index:20;top:100%;left:0;right:0;
                                 background:var(--card-bg);border:1px solid var(--border);border-radius:8px;margin-top:4px;
                                 max-height:260px;overflow-y:auto;box-shadow:0 6px 18px rgba(0,0,0,.12);"></div>
                        </div>
                        <span id="walkInStatus" class="muted-text"></span>
                    </div>
                </div>
                <script>
                (function () {
                    var searchInput = document.getElementById('walkInSearch');
                    var results     = document.getElementById('walkInResults');
                    var status      = document.getElementById('walkInStatus');
                    if (!searchInput || !results) { return; }

                    var debounceTimer = null;
                    var currentQuery  = 0;
                    var currentItems  = [];
                    var activeIndex   = -1;
                    var busy          = false;

                    function hideResults() {
                        results.style.display = 'none';
                        results.innerHTML = '';
                        currentItems = [];
                        activeIndex = -1;
                    }

                    function highlight() {
                        Array.prototype.forEach.call(results.children, function (row, i) {
                            row.style.background = (i === activeIndex) ? 'var(--page-bg)' : '';
                        });
                    }

                    function addStudent(s) {
                        if (busy) { return; }
                        busy = true;
                        searchInput.disabled = true;
                        status.textContent = 'Adding ' + s.full_name + '...';
                        hideResults();

                        var body = new FormData();
                        body.append('csrf_token', '<?php echo e(csrf_token()); ?>');
                        body.append('class_session_id', '<?php echo e($classSessionId); ?>');
                        body.append('date', '<?php echo e($regSelectedDate); ?>');
                        body.append('student_code', s.student_code);

                        fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/book-student.php', {
                            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                            .then(function (d) {
                                if (d && d.ok) {
                                    status.textContent = 'Added ' + d.student_name + ' — reloading...';
                                    setTimeout(function () { window.location.reload(); }, 500);
                                } else {
                                    busy = false;
                                    searchInput.disabled = false;
                                    searchInput.value = '';
                                    searchInput.focus();
                                    status.textContent = (d && d.error) || 'Could not add student.';
                                }
                            })
                            .catch(function () {
                                busy = false;
                                searchInput.disabled = false;
                                status.textContent = 'Network error — student not added.';
                            });
                    }

                    function renderResults(items) {
                        currentItems = items;
                        activeIndex = -1;
                        results.innerHTML = '';
                        if (!items.length) {
                            results.style.display = 'none';
                            return;
                        }
                        items.forEach(function (s, i) {
                            var row  = document.createElement('div');
                            row.style.cssText = 'padding:10px 12px;cursor:pointer;';
                            var name = document.createElement('span');
                            name.textContent = s.full_name;
                            name.style.fontWeight = '700';
                            var code = document.createElement('span');
                            code.textContent = ' ' + s.student_code;
                            code.style.cssText = 'color:var(--text-muted);font-size:12px;';
                            row.appendChild(name);
                            row.appendChild(code);
                            row.addEventListener('mouseenter', function () { activeIndex = i; highlight(); });
                            row.addEventListener('click', function () { addStudent(s); });
                            results.appendChild(row);
                        });
                        results.style.display = 'block';
                    }

                    searchInput.addEventListener('input', function () {
                        status.textContent = '';
                        var q = searchInput.value.trim();
                        clearTimeout(debounceTimer);
                        if (q.length < 2) { hideResults(); return; }
                        debounceTimer = setTimeout(function () {
                            var myQuery = ++currentQuery;
                            fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/search-students.php?q=' + encodeURIComponent(q), {
                                headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                            })
                                .then(function (r) { return r.json().catch(function () { return []; }); })
                                .then(function (items) {
                                    if (myQuery !== currentQuery) { return; } // a newer keystroke already superseded this
                                    renderResults(items);
                                })
                                .catch(function () { hideResults(); });
                        }, 250);
                    });

                    // Arrow keys move through results, Enter books the highlighted one (or the
                    // only match) — lets a teacher add a student without touching the mouse.
                    searchInput.addEventListener('keydown', function (e) {
                        if (!currentItems.length) { return; }
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            activeIndex = Math.min(activeIndex + 1, currentItems.length - 1);
                            highlight();
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            activeIndex = Math.max(activeIndex - 1, 0);
                            highlight();
                        } else if (e.key === 'Enter') {
                            e.preventDefault();
                            var pick = activeIndex >= 0 ? currentItems[activeIndex]
                                     : (currentItems.length === 1 ? currentItems[0] : null);
                            if (pick) { addStudent(pick); }
                        } else if (e.key === 'Escape') {
                            hideResults();
                        }
                    });

                    document.addEventListener('click', function (e) {
                        if (e.target !== searchInput && !results.contains(e.target)) { hideResults(); }
                    });
                })();
                </script>
            <?php endif; ?>

            <h3 style="margin:4px 0 8px;">Register</h3>
            <?php require __DIR__ . '/../../../includes/partials/attendance_register.php'; ?>

            <?php if ($canTakeAttendance && $classActive && $regSelectedDate !== null): ?>
                <details class="att-more" style="margin:0 0 12px;">
                    <summary style="cursor:pointer;font-weight:600;font-size:14px;color:var(--text-body);padding:8px 0;">
                        Set teacher for <?php echo e(date('D, j M Y', strtotime($regSelectedDate))); ?>
                    </summary>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;padding-bottom:4px;">
                        <select id="occTeacherSel" class="filter-input">
                            <option value="">— Not set —</option>
                            <?php foreach ($branchTeachers as $bt): ?>
                                <option value="<?php echo (int)$bt['id']; ?>" <?php echo (!empty($occTeacher) && (int)$occTeacher['teacher_id'] === (int)$bt['id']) ? 'selected' : ''; ?>>
                                    <?php echo e($bt['full_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span id="occTeacherStatus" class="muted-text"></span>
                    </div>
                </details>
                <script>
                (function () {
                    var sel = document.getElementById('occTeacherSel');
                    if (!sel) { return; }
                    sel.addEventListener('change', function () {
                        var status = document.getElementById('occTeacherStatus');
                        if (!sel.value) { return; }
                        var body = new FormData();
                        body.append('csrf_token', '<?php echo e(csrf_token()); ?>');
                        body.append('class_session_id', '<?php echo e($classSessionId); ?>');
                        body.append('date', '<?php echo e($regSelectedDate); ?>');
                        body.append('teacher_id', sel.value);
                        sel.disabled = true;
                        fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php', {
                            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                            .then(function (d) {
                                sel.disabled = false;
                                status.textContent = (d && d.ok) ? 'Saved.' : ((d && d.error) || 'Could not save.');
                            })
                            .catch(function () {
                                sel.disabled = false;
                                status.textContent = 'Network error.';
                            });
                    });
                })();
                </script>
            <?php endif; ?>

            <?php if ($canTakeAttendance): ?>
                <details class="att-more" style="margin-top:6px;padding-top:16px;border-top:1px solid var(--border-light);"<?php echo !empty($cancelledCols) ? ' open' : ''; ?>>
                    <summary style="cursor:pointer;font-weight:600;font-size:14px;color:var(--text-body);padding:2px 0 8px;">Sessions not held / replacements</summary>
                    <p class="muted-text" style="margin:0 0 12px;">Mark a date the class didn't run, then optionally schedule a makeup.</p>

                    <?php if (!$classActive): ?>
                        <p class="muted-text">Class is inactive — session management is disabled.</p>
                    <?php else: ?>
                        <?php if ($viewingReplacement): ?>
                            <p class="muted-text" style="margin:0 0 4px;">
                                This is a <strong>replacement class</strong> — it can't be marked as not held.
                                To undo it, mark the original date as held (removing the makeup) from its row below.
                            </p>
                        <?php else: ?>
                        <form method="post" action="cancel-session.php"
                              onsubmit="return confirm('Mark this class as NOT held on the chosen date? Any attendance recorded for that date will be cleared.');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                            <input type="hidden" name="action" value="cancel">
                            <label style="font-weight:600;">Class didn't run on a date?</label>
                            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
                                <input type="date" name="attendance_date" required class="filter-input" value="<?php echo e($regSelectedDate ?: $endDate); ?>">
                                <select name="reason" class="filter-input">
                                    <option value="CANCELLED">Class Cancelled</option>
                                    <option value="HOLIDAY">Public Holiday</option>
                                    <option value="OTHER">Other</option>
                                </select>
                                <input name="note" placeholder="Note (optional)" maxlength="255" class="form-control" style="min-width:120px;">
                                <button type="submit" class="btn-dark">Mark as not held</button>
                            </div>
                        </form>
                        <?php endif; ?>

                        <?php if (!empty($cancelledCols)): ?>
                            <div style="margin-top:18px;">
                                <label style="font-weight:600;">Marked “not held” in this range</label>
                                <?php foreach ($cancelledCols as $col): $repl = $col['replacement']; ?>
                                    <div style="border:1px solid var(--border-light);border-radius:10px;padding:12px;margin-top:10px;">
                                        <div>
                                            <strong><?php echo e(date('D, j M Y', strtotime($col['date']))); ?></strong>
                                            — <?php echo e(session_cancellation_label($col['cancel_reason'])); ?>
                                            <form method="post" action="cancel-session.php" style="display:inline;margin-left:8px;"
                                                  onsubmit="return confirm('Mark this class as held again on <?php echo e($col['date']); ?>?<?php echo $repl ? ' This will also remove the scheduled replacement and clear any attendance recorded for it.' : ''; ?>');">
                                                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                                <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                                <input type="hidden" name="attendance_date" value="<?php echo e($col['date']); ?>">
                                                <input type="hidden" name="action" value="uncancel">
                                                <button type="submit" class="btn-link">Mark as held / undo</button>
                                            </form>
                                        </div>

                                        <div style="margin-top:10px;padding-top:10px;border-top:1px dashed var(--border-light);">
                                            <?php if ($repl): ?>
                                                Replacement: <strong><?php echo e($repl['replacement_date']); ?></strong>
                                                (<?php echo e(substr($repl['start_time'], 0, 5)); ?>–<?php echo e(substr($repl['end_time'], 0, 5)); ?>)<?php if ($repl['note'] !== ''): ?> — <?php echo e($repl['note']); ?><?php endif; ?>
                                                <form method="post" action="replacement.php" style="display:inline;margin-left:8px;"
                                                      onsubmit="return confirm('Remove the scheduled replacement class? Any attendance recorded for the replacement date will be cleared.');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                                    <input type="hidden" name="original_date" value="<?php echo e($col['date']); ?>">
                                                    <input type="hidden" name="action" value="remove">
                                                    <button type="submit" class="btn-link action-danger">Remove replacement</button>
                                                </form>
                                            <?php else: ?>
                                                <form method="post" action="replacement.php">
                                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                                    <input type="hidden" name="original_date" value="<?php echo e($col['date']); ?>">
                                                    <input type="hidden" name="action" value="schedule">
                                                    <label style="font-weight:600;">Schedule a replacement</label>
                                                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:6px;">
                                                        <input type="date" name="replacement_date" required class="filter-input">
                                                        <input type="time" name="start_time" value="<?php echo e(substr($session['start_time'], 0, 5)); ?>" required class="filter-input">
                                                        <input type="time" name="end_time" value="<?php echo e(substr($session['end_time'], 0, 5)); ?>" required class="filter-input">
                                                        <input name="note" placeholder="Note (optional)" maxlength="255" class="form-control" style="min-width:120px;">
                                                        <button type="submit" class="btn-dark">Schedule</button>
                                                    </div>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </details>
            <?php endif; ?>

            <details class="att-more" style="margin-top:18px;">
                <summary style="cursor:pointer;font-weight:600;font-size:14px;color:var(--text-body);padding:2px 0 8px;">
                    Detailed records (<?php echo count($records); ?>)
                </summary>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Status</th>
                        <th>Remarks</th>
                        <th>Updated At</th>
                        <?php if (can('delete', 'module_attendance')): ?>
                        <th>Action</th>
                        <?php endif; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td data-label="" colspan="<?php echo can('delete', 'module_attendance') ? 6 : 5; ?>">
                                No attendance records found for this period.
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <?php $color = $statusColors[$record['status']] ?? '#4b5563'; ?>
                        <tr>
                            <td data-label="Date"><?php echo e($record['attendance_date']); ?></td>
                            <td data-label="Student">
                                <?php echo e($record['full_name']); ?>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
                            <td data-label="Status">
                                <span style="color:<?php echo $color; ?>;font-weight:700;">
                                    <?php echo e($record['status']); ?>
                                </span>
                            </td>
                            <td data-label="Remarks"><?php echo e($record['remarks']); ?></td>
                            <td data-label="Updated At"><?php echo e($record['updated_at'] ? substr($record['updated_at'], 0, 16) : '—'); ?></td>
                            <?php if (can('delete', 'module_attendance')): ?>
                            <td data-label="">
                                <form method="post" action="delete.php" onsubmit="return confirm('Delete this attendance record?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="attendance_id"   value="<?php echo e($record['attendance_id']); ?>">
                                    <input type="hidden" name="class_session_id" value="<?php echo e($classSessionId); ?>">
                                    <input type="hidden" name="start_date"      value="<?php echo e($startDate); ?>">
                                    <input type="hidden" name="end_date"        value="<?php echo e($endDate); ?>">
                                    <button type="submit" class="btn-link action-danger">Delete</button>
                                </form>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <p class="muted-text" style="margin-top:14px;">
                Showing <?php echo count($records); ?> record<?php echo count($records) !== 1 ? 's' : ''; ?>
                from <?php echo e($startDate); ?> to <?php echo e($endDate); ?>.
            </p>
            </details>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
