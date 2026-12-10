<?php
/**
 * Attendance Report — marked attendance in a date range, from three angles:
 *   - per mark   (the records table)
 *   - per teacher (the "By Teacher" summary, folded in from what used to be a
 *     separate teacher-utilization report — same attendance rows, grouped
 *     differently, so keeping two pages meant maintaining two versions of the
 *     same date/branch filtering)
 *   - the two integrity checks that make the numbers trustworthy: marks with no
 *     matching booking, and past sessions never marked at all.
 *
 * Loaded before includes/header.php so the Excel export can send its own headers
 * — see includes/report_export.php.
 */

require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/report_export.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_class_session_bookings_table($pdo);
ensure_attendance_flex_columns($pdo);                // DDL — teacher_id/level_id on attendance
ensure_class_session_teacher_assignments_table($pdo); // DDL — take-over claims, may predate any attendance

$startDate   = $_GET['start_date'] ?? date('Y-m-01');
$endDate     = $_GET['end_date'] ?? date('Y-m-t');
$status      = $_GET['status'] ?? '';
$branchId    = $_GET['branch_id'] ?? '';

// Branch admin: the branch filter is not theirs to widen — pin it to their own
// branch whatever the query string says, and offer only that one option below.
if (is_branch_scoped()) {
    // One of their branches (they pick it in the Branch box); the first by default.
    $mine = current_branch_ids();
    $branchId = (string)(in_array((int)$branchId, $mine, true) ? (int)$branchId : (int)($mine[0] ?? 0));
}

$teacherId   = $_GET['teacher_id'] ?? '';
$onlyFlagged = isset($_GET['only_flagged']) && $_GET['only_flagged'] === '1';
// Free-text search on the student's name or code, used by the Attendance
// Records table below. A plain text box rather than a picker: the dropdown had
// to list every student who has ever been marked, which is most of the school.
$studentQ = trim($_GET['student_q'] ?? '');

// Two reports share this page and its filters:
//   view=students (default) - Student attendance: the marks, split into
//                             new enrolments, kids and adults.
//   view=teachers           - Teacher attendance: classes taught per teacher
//                             (the "By Teacher" section), alongside the
//                             check-in / hours report in teacher-hours.php.
$view = ($_GET['view'] ?? '') === 'teachers' ? 'teachers' : 'students';

// Student group = kids / adults / not yet categorised (students.learner_type).
// New enrolments have their own report (student-report.php).
$groupLabels = ['kids' => 'Kids', 'adults' => 'Adults', 'unset' => 'Type not set'];
$stuGroup = strtolower(trim($_GET['group'] ?? ''));
if (!isset($groupLabels[$stuGroup])) {
    $stuGroup = '';
}

// Attending = came to at least one class (present or late) in the last 30 days,
// counted back from today whatever date range the report shows.
$attendWindowDays = 30;
$attendToday = app_today();
$attendSince = date('Y-m-d', strtotime($attendToday . ' -' . $attendWindowDays . ' days'));
$attendFilter = strtolower(trim($_GET['attending'] ?? ''));
if (!in_array($attendFilter, ['active', 'inactive'], true)) {
    $attendFilter = '';
}
$attendingIds = [];
$attStmt = $pdo->prepare("
    SELECT DISTINCT student_id FROM attendance
    WHERE status IN ('PRESENT', 'LATE')
      AND attendance_date >= :since AND attendance_date < DATE_ADD(:today, INTERVAL 1 DAY)
");
$attStmt->execute(['since' => $attendSince, 'today' => $attendToday]);
foreach ($attStmt->fetchAll(PDO::FETCH_COLUMN) as $sid) {
    $attendingIds[(int)$sid] = true;
}

$branches = selectable_branches($pdo, false);

// Branch admin: teachers assigned to their own branch only.
$teacherPickerParams = [];
$teacherPickerSql = is_branch_scoped()
    ? " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE 1 = 1"
        . branch_scope_sql('branch_id', $teacherPickerParams) . ") "
    : '';
$teacherPickerStmt = $pdo->prepare("
    SELECT t.id, u.full_name
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.status = 'ACTIVE'
    $teacherPickerSql
    ORDER BY u.full_name
");
$teacherPickerStmt->execute($teacherPickerParams);
$teacherOptions = $teacherPickerStmt->fetchAll();

$sql = "
    SELECT 
        a.*,
        s.student_code,
        s.status AS student_status,
        s.learner_type AS student_learner_type,
        s.enrollment_date AS student_enrolled,
        u.full_name AS student_name,
        c.class_code,
        c.class_name,
        b.branch_name,
        cs.day_of_week,
        cs.start_time,
        cs.end_time,
        tu.full_name AS teacher_name,
        lv.name AS level_name,
        EXISTS (
            SELECT 1 FROM class_session_bookings cb
            WHERE cb.student_id = a.student_id
              AND cb.class_session_id = a.class_session_id
              AND cb.session_date = a.attendance_date
              AND cb.status = 'BOOKED'
        ) AS enrolled_on_date
    FROM attendance a
    INNER JOIN students s ON a.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON a.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON a.class_session_id = cs.id
    LEFT JOIN teachers t2 ON a.teacher_id = t2.id
    LEFT JOIN users tu ON t2.user_id = tu.id
    LEFT JOIN levels lv ON a.level_id = lv.id
    WHERE a.attendance_date BETWEEN :start_date AND :end_date
";

$params = [
    'start_date' => $startDate,
    'end_date' => $endDate
];

if ($status !== '') {
    $sql .= " AND a.status = :status ";
    $params['status'] = $status;
}

if ($branchId !== '') {
    $sql .= " AND b.id = :branch_id ";
    $params['branch_id'] = $branchId;
}

if ($teacherId !== '') {
    $sql .= " AND a.teacher_id = :teacher_id ";
    $params['teacher_id'] = $teacherId;
}

if ($studentQ !== '') {
    // Distinct placeholders — a named one can't repeat with EMULATE_PREPARES=false.
    $sql .= " AND (u.full_name LIKE :sq1 OR s.student_code LIKE :sq2) ";
    $params['sq1'] = '%' . $studentQ . '%';
    $params['sq2'] = '%' . $studentQ . '%';
}

if ($onlyFlagged) {
    $sql .= "
        AND NOT EXISTS (
            SELECT 1 FROM class_session_bookings cb2
            WHERE cb2.student_id = a.student_id
              AND cb2.class_session_id = a.class_session_id
              AND cb2.session_date = a.attendance_date
              AND cb2.status = 'BOOKED'
        )
    ";
}

// attendance_date is the session DAY and is always midnight (see the
// reporting_datetimes migration — the unique key depends on it). The moment
// the mark was actually recorded is created_at, so that breaks the ties and
// gives the listing a genuine newest-first order within a day.
$sql .= " ORDER BY a.attendance_date DESC, a.created_at DESC, b.branch_name, c.class_name, u.full_name ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

// Enrolled students with NO attendance row for an already-occurred session in this
// window — the record-keeping gaps the attendance table can't show on its own
// (unmarked = no row). Honours the Branch + date filters; the Status filter does
// not apply (a gap has no status).
$missingAttendance = get_missing_attendance(
    $pdo,
    $startDate,
    $endDate,
    $branchId !== '' ? (int)$branchId : null
);
$missingCount = count($missingAttendance);

$counts = [
    'PRESENT' => 0,
    'ABSENT' => 0,
    'LATE' => 0,
    'MC' => 0,
    'HOLIDAY' => 0
];

$flaggedCount = 0;

$report = [];

$keptRecords = [];

foreach ($records as $record) {
    $ltype = $record['student_learner_type'] ?? '';
    $gk = $ltype === 'KID' ? 'kids' : ($ltype === 'ADULT' ? 'adults' : 'unset');
    if ($stuGroup !== '' && $gk !== $stuGroup) {
        continue;
    }
    $isAttending = isset($attendingIds[(int)$record['student_id']]);
    if ($attendFilter === 'active' && !$isAttending || $attendFilter === 'inactive' && $isAttending) {
        continue;
    }
    $record['student_group'] = $groupLabels[$gk];
    $record['attending'] = $isAttending ? 'Active' : 'Inactive';
    $keptRecords[] = $record;

    if (isset($counts[$record['status']])) {
        $counts[$record['status']]++;
    }

    $outside = (int)$record['enrolled_on_date'] === 0;
    if ($outside) {
        $flaggedCount++;
    }

    $report[] = [
        'attendance_date' => $record['attendance_date'],
        'student_name'    => $record['student_name'],
        'student_code'    => $record['student_code'],
        'class_name'      => $record['class_name'],
        'class_code'      => $record['class_code'],
        'branch_name'     => $record['branch_name'],
        'session'         => trim(($record['day_of_week'] ?? '') . ' '
            . substr((string)$record['start_time'], 0, 5) . '-' . substr((string)$record['end_time'], 0, 5)),
        'teacher_name'    => $record['teacher_name'] ?: '',
        'level_name'      => $record['level_name'] ?: '',
        'status'          => $record['status'],
        'booking'         => $outside ? 'No booking' : 'Booked',
        'remarks'         => $record['remarks'] ?: '',
        'student_group'   => $groupLabels[$gk],
        'attending'       => $record['attending'],
    ];
}
$records = $keptRecords;

/* ------------------------------------------- not attending (30+ days) ---- */

// Students who are in a class but haven't come (present or late) for 30+ days,
// or never — the list to call. Active accounts only; follows the branch,
// group and student-search filters (not the date range or status: it is
// always "as of today").
//
// The list has its own filters too (na_* in the query string, so they don't
// touch the marks above): class, the class's teacher, and how long away —
// 14+ / 30+ (default) / 45+ / 60+ / 90+ days (each including never came), or
// only those who never came.
$naAwayLabels = ['14' => '14+ days', '30' => '30+ days', '45' => '45+ days', '60' => '60+ days', '90' => '90+ days', 'never' => 'Never came'];
$naClass   = (int)($_GET['na_class'] ?? 0);
$naTeacher = (int)($_GET['na_teacher'] ?? 0);
$naAway    = (string)($_GET['na_away'] ?? '30');
if (!isset($naAwayLabels[$naAway])) {
    $naAway = '30';
}
$naDays  = $naAway === 'never' ? $attendWindowDays : (int)$naAway;
$naSince = date('Y-m-d', strtotime($attendToday . ' -' . $naDays . ' days'));
$naTitle = $naAway === 'never' ? 'Never Came' : $naDays . '+ Days';
$naClassParams = [];
$naClassSql = "SELECT c.id, c.class_name, b.branch_name FROM classes c LEFT JOIN branches b ON b.id = c.branch_id WHERE c.status = 'ACTIVE'";
if ($branchId !== '') {
    $naClassSql .= " AND c.branch_id = :b";
    $naClassParams['b'] = $branchId;
}
$naClassStmt = $pdo->prepare($naClassSql . " ORDER BY c.class_name");
$naClassStmt->execute($naClassParams);
$naClassOptions = $naClassStmt->fetchAll();

$naParams = ['na_since' => $naSince, 'na_today' => $attendToday];
$naSql = "
    SELECT s.id, s.student_code, s.learner_type, u.full_name, u.mobile_number,
           GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ') AS branches,
           GROUP_CONCAT(DISTINCT c.class_name ORDER BY c.class_name SEPARATOR ', ') AS classes,
           (SELECT MAX(a2.attendance_date) FROM attendance a2
             WHERE a2.student_id = s.id AND a2.status IN ('PRESENT', 'LATE')
               AND a2.attendance_date < DATE_ADD(:na_today, INTERVAL 1 DAY)) AS last_attended
    FROM students s
    INNER JOIN users u ON u.id = s.user_id
    INNER JOIN student_classes sc ON sc.student_id = s.id
    INNER JOIN classes c ON c.id = sc.class_id AND c.status = 'ACTIVE'
    LEFT JOIN student_branches sb ON sb.student_id = s.id
    LEFT JOIN branches b ON b.id = sb.branch_id
    WHERE s.status = 'ACTIVE'
";
if ($branchId !== '') {
    $naSql .= " AND s.id IN (SELECT student_id FROM student_branches WHERE branch_id = :na_branch) ";
    $naParams['na_branch'] = $branchId;
}
if ($stuGroup === 'kids') {
    $naSql .= " AND s.learner_type = 'KID' ";
} elseif ($stuGroup === 'adults') {
    $naSql .= " AND s.learner_type = 'ADULT' ";
} elseif ($stuGroup === 'unset') {
    $naSql .= " AND s.learner_type IS NULL ";
}
if ($studentQ !== '') {
    $naSql .= " AND (u.full_name LIKE :na_q1 OR s.student_code LIKE :na_q2) ";
    $naParams['na_q1'] = '%' . $studentQ . '%';
    $naParams['na_q2'] = '%' . $studentQ . '%';
}
if ($naClass) {
    $naSql .= " AND s.id IN (SELECT student_id FROM student_classes WHERE class_id = :na_class) ";
    $naParams['na_class'] = $naClass;
}
if ($naTeacher) {
    $naSql .= " AND s.id IN (SELECT sc3.student_id FROM student_classes sc3 INNER JOIN classes c3 ON c3.id = sc3.class_id
                             WHERE c3.status = 'ACTIVE' AND c3.teacher_id = :na_teacher) ";
    $naParams['na_teacher'] = $naTeacher;
}
$naSql .= " GROUP BY s.id, s.student_code, s.learner_type, u.full_name, u.mobile_number
            HAVING last_attended IS NULL OR last_attended < :na_since
            ORDER BY last_attended IS NULL, last_attended ASC, u.full_name";
$naStmt = $pdo->prepare($naSql);
$naStmt->execute($naParams);
$notAttending = [];
foreach ($naStmt->fetchAll() as $n) {
    $last = $n['last_attended'] ? substr((string)$n['last_attended'], 0, 10) : null;
    $notAttending[] = [
        'student_name'  => $n['full_name'],
        'student_code'  => $n['student_code'],
        'student_group' => $groupLabels[$n['learner_type'] === 'KID' ? 'kids' : ($n['learner_type'] === 'ADULT' ? 'adults' : 'unset')],
        'branches'      => $n['branches'] ?: '',
        'classes'       => $n['classes'] ?: '',
        'mobile'        => $n['mobile_number'] ?: '',
        'last_attended' => $last,
        'days_since'    => $last ? (int)((strtotime($attendToday) - strtotime($last)) / 86400) : null,
        'student_id'    => (int)$n['id'],
    ];
}
if ($naAway === 'never') {
    $notAttending = array_values(array_filter($notAttending, fn($n) => $n['last_attended'] === null));
}
$notAttendingCount = count($notAttending);

// The single number a school owner reads first. HOLIDAY marks are excluded from
// the denominator — a class that did not run is not an attendance opportunity,
// and leaving it in would quietly drag every rate down. LATE counts as attended:
// the student was in the room.
$attendanceOpportunities = $counts['PRESENT'] + $counts['ABSENT'] + $counts['LATE'] + $counts['MC'];
$attendanceRate = $attendanceOpportunities > 0
    ? (($counts['PRESENT'] + $counts['LATE']) / $attendanceOpportunities) * 100
    : 0.0;
$absenceRate = $attendanceOpportunities > 0
    ? (($counts['ABSENT'] + $counts['MC']) / $attendanceOpportunities) * 100
    : 0.0;

/* ------------------------------------------------------ per teacher ------ */

// Roster-first: every ACTIVE teacher appears even with zero sessions in range —
// an idle teacher is exactly the kind of thing this section exists to surface,
// and an aggregate-only query would silently omit them.
//
// Two separate signals, deliberately not merged into one number:
//   - "Sessions Taught" = attendance actually marked (real, completed work).
//   - "Assigned"        = class_session_teacher_assignments claims in range,
//     regardless of whether attendance has been marked yet. A take-over shows
//     up here the moment it's claimed — attendance.teacher_id only gets
//     re-stamped retroactively on rows that already exist, so a same-day or
//     future take-over with nothing marked yet would otherwise be invisible.
$teacherSql = "
    SELECT
        t.id AS teacher_id,
        u.full_name AS teacher_name,
        t.employee_code,
        COALESCE(agg.sessions_taught, 0)   AS sessions_taught,
        COALESCE(agg.classes_taught, 0)    AS classes_taught,
        COALESCE(agg.unique_students, 0)   AS unique_students,
        COALESCE(agg.total_marks, 0)       AS total_marks,
        COALESCE(agg.present_count, 0)     AS present_count,
        COALESCE(agg.absent_count, 0)      AS absent_count,
        COALESCE(agg.late_count, 0)        AS late_count,
        COALESCE(agg.mc_count, 0)          AS mc_count,
        COALESCE(assign_agg.assigned_sessions, 0) AS assigned_sessions
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    " . ($branchId !== '' ? "INNER JOIN teacher_branches tb ON tb.teacher_id = t.id AND tb.branch_id = :roster_branch_id" : "") . "
    LEFT JOIN (
        SELECT
            a.teacher_id,
            COUNT(DISTINCT CONCAT(a.class_id, '_', a.attendance_date)) AS sessions_taught,
            COUNT(DISTINCT a.class_id)   AS classes_taught,
            COUNT(DISTINCT a.student_id) AS unique_students,
            COUNT(*)                     AS total_marks,
            SUM(a.status = 'PRESENT')    AS present_count,
            SUM(a.status = 'ABSENT')     AS absent_count,
            SUM(a.status = 'LATE')       AS late_count,
            SUM(a.status = 'MC')         AS mc_count
        FROM attendance a
        INNER JOIN classes c ON a.class_id = c.id
        WHERE a.attendance_date BETWEEN :start_date AND :end_date
        " . ($branchId !== '' ? "AND c.branch_id = :agg_branch_id" : "") . "
        GROUP BY a.teacher_id
    ) agg ON agg.teacher_id = t.id
    LEFT JOIN (
        SELECT
            csta.teacher_id,
            COUNT(DISTINCT CONCAT(csta.class_session_id, '_', csta.session_date)) AS assigned_sessions
        FROM class_session_teacher_assignments csta
        LEFT JOIN class_sessions cs ON csta.class_session_id = cs.id
        LEFT JOIN classes ac ON cs.class_id = ac.id
        WHERE csta.session_date BETWEEN :assign_start_date AND :assign_end_date
        " . ($branchId !== '' ? "AND ac.branch_id = :assign_branch_id" : "") . "
        GROUP BY csta.teacher_id
    ) assign_agg ON assign_agg.teacher_id = t.id
    WHERE t.status = 'ACTIVE'
";

$teacherParams = [
    'start_date' => $startDate,
    'end_date' => $endDate,
    'assign_start_date' => $startDate,
    'assign_end_date' => $endDate,
];

if ($branchId !== '') {
    $teacherParams['roster_branch_id'] = $branchId;
    $teacherParams['agg_branch_id'] = $branchId;
    $teacherParams['assign_branch_id'] = $branchId;
}

if ($teacherId !== '') {
    $teacherSql .= " AND t.id = :teacher_id ";
    $teacherParams['teacher_id'] = $teacherId;
}

$teacherSql .= " ORDER BY sessions_taught DESC, teacher_name ASC ";

$teacherStmt = $pdo->prepare($teacherSql);
$teacherStmt->execute($teacherParams);

$teacherRows = [];
$idleCount = 0;

foreach ($teacherStmt->fetchAll() as $t) {
    $sessions = (int)$t['sessions_taught'];
    $assigned = (int)$t['assigned_sessions'];
    $denom    = (int)$t['present_count'] + (int)$t['late_count'] + (int)$t['absent_count'];
    $isIdle   = $sessions === 0 && $assigned === 0;

    if ($isIdle) {
        $idleCount++;
    }

    $teacherRows[] = [
        'teacher_id'      => (int)$t['teacher_id'],
        'teacher_name'    => $t['teacher_name'],
        'employee_code'   => $t['employee_code'] ?: '',
        'classes_taught'  => (int)$t['classes_taught'],
        'sessions_taught' => $sessions,
        'assigned'        => $assigned,
        'unique_students' => (int)$t['unique_students'],
        'avg_class_size'  => $sessions > 0 ? round((int)$t['total_marks'] / $sessions, 1) : null,
        'present'         => (int)$t['present_count'],
        'absent'          => (int)$t['absent_count'],
        'late'            => (int)$t['late_count'],
        'mc'              => (int)$t['mc_count'],
        'rate'            => $denom > 0
            ? round(((int)$t['present_count'] + (int)$t['late_count']) / $denom * 100, 1)
            : null,
        'flag'            => $isIdle ? 'Idle this period' : '',
    ];
}

/* ------------------------------------------------ teacher × month -------- */

// "How did each teacher do in each month" — the same marks again, but pivoted
// so a month reads down a column and a teacher across a row. The whole-range
// summary above answers "who carries the load"; this answers "when", and makes
// a teacher who quietly stopped teaching in March obvious at a glance.
//
// One metric is shown at a time (?metric=), because five numbers per cell over
// twenty months is unreadable. All of them are computed here, so switching is
// one page load and the Excel export always matches what is on screen.
$metrics = [
    'sessions' => 'Sessions taught',
    'classes'  => 'Distinct classes',
    'students' => 'Students taught',
    'marks'    => 'Marks recorded',
    'rate'     => 'Attendance rate',
];
$metric = $_GET['metric'] ?? 'sessions';
if (!isset($metrics[$metric])) {
    $metric = 'sessions';
}

// Which face of the By Teacher section is showing: one row per teacher for the
// whole range, or that range broken out per month. Summary stays the default —
// it is the quicker read, and the month view is what you open when a number in
// it looks wrong.
$teacherView = ($_GET['tview'] ?? 'summary') === 'monthly' ? 'monthly' : 'summary';

$monthlySql = "
    SELECT
        a.teacher_id,
        DATE_FORMAT(a.attendance_date, '%Y-%m') AS ym,
        COUNT(DISTINCT CONCAT(a.class_id, '_', a.attendance_date)) AS sessions,
        COUNT(DISTINCT a.class_id)   AS classes,
        COUNT(DISTINCT a.student_id) AS students,
        COUNT(*)                     AS marks,
        SUM(a.status = 'PRESENT')    AS present_count,
        SUM(a.status = 'LATE')       AS late_count,
        SUM(a.status = 'ABSENT')     AS absent_count
    FROM attendance a
    INNER JOIN classes c ON a.class_id = c.id
    WHERE a.attendance_date BETWEEN :start_date AND :end_date
      AND a.teacher_id IS NOT NULL
";
$monthlyParams = ['start_date' => $startDate, 'end_date' => $endDate];

if ($branchId !== '') {
    $monthlySql .= " AND c.branch_id = :branch_id ";
    $monthlyParams['branch_id'] = $branchId;
}
if ($teacherId !== '') {
    $monthlySql .= " AND a.teacher_id = :teacher_id ";
    $monthlyParams['teacher_id'] = $teacherId;
}

$monthlySql .= " GROUP BY a.teacher_id, ym ";

$monthlyStmt = $pdo->prepare($monthlySql);
$monthlyStmt->execute($monthlyParams);

$monthlyByTeacher = [];
foreach ($monthlyStmt->fetchAll() as $m) {
    $denom = (int)$m['present_count'] + (int)$m['late_count'] + (int)$m['absent_count'];
    $monthlyByTeacher[(int)$m['teacher_id']][$m['ym']] = [
        'sessions' => (int)$m['sessions'],
        'classes'  => (int)$m['classes'],
        'students' => (int)$m['students'],
        'marks'    => (int)$m['marks'],
        // Null, not zero: a month with no marks has no rate to report, and a
        // 0% cell would read as "everybody was absent".
        'rate'     => $denom > 0
            ? round(((int)$m['present_count'] + (int)$m['late_count']) / $denom * 100, 1)
            : null,
    ];
}

// Every month in the filtered range, including ones nobody taught — a gap in
// the sequence would hide exactly the quiet month worth asking about. Capped so
// an accidental ten-year range cannot render 120 columns.
$monthColumns = [];
$mCursor = (new DateTimeImmutable($startDate))->modify('first day of this month');
$mEnd    = (new DateTimeImmutable($endDate))->modify('first day of this month');
while ($mCursor <= $mEnd && count($monthColumns) < 36) {
    $monthColumns[$mCursor->format('Y-m')] = $mCursor->format('M y');
    $mCursor = $mCursor->modify('+1 month');
}

/** One teacher/month cell, or null when that teacher taught nothing that month. */
function monthly_cell(array $monthly, int $teacherId, string $ym, string $metric)
{
    return $monthly[$teacherId][$ym][$metric] ?? null;
}

/**
 * A teacher's figure for the whole range. Counts add up; a rate cannot be
 * averaged from monthly rates without weighting them, so it is taken from the
 * teacher's own range totals computed in the summary above.
 */
function monthly_row_total(array $monthly, array $teacherRow, string $metric)
{
    if ($metric === 'rate') {
        return $teacherRow['rate'];
    }
    $sum = 0;
    foreach ($monthly[$teacherRow['teacher_id']] ?? [] as $cell) {
        $sum += $cell[$metric] ?? 0;
    }
    return $sum;
}

/* ------------------------------------------------------------- export ---- */

$exportColumns = [
    ['label' => 'Date',       'key' => 'attendance_date', 'type' => 'date', 'width' => 13],
    ['label' => 'Student',    'key' => 'student_name',    'type' => 'text', 'width' => 26],
    ['label' => 'Student ID', 'key' => 'student_code',    'type' => 'text', 'width' => 14],
    ['label' => 'Group',      'key' => 'student_group',   'type' => 'text', 'width' => 16],
    ['label' => 'Class',      'key' => 'class_name',      'type' => 'text', 'width' => 26],
    ['label' => 'Class Code', 'key' => 'class_code',      'type' => 'text', 'width' => 14],
    ['label' => 'Branch',     'key' => 'branch_name',     'type' => 'text', 'width' => 18],
    ['label' => 'Session',    'key' => 'session',         'type' => 'text', 'width' => 20],
    ['label' => 'Teacher',    'key' => 'teacher_name',    'type' => 'text', 'width' => 22],
    ['label' => 'Level',      'key' => 'level_name',      'type' => 'text', 'width' => 18],
    ['label' => 'Status',     'key' => 'status',          'type' => 'text', 'width' => 12],
    ['label' => 'Attending (last 30 days)', 'key' => 'attending', 'type' => 'text', 'width' => 14],
    ['label' => 'Booking',    'key' => 'booking',         'type' => 'text', 'width' => 13],
    ['label' => 'Remarks',    'key' => 'remarks',         'type' => 'text', 'width' => 30],
];

// Per-teacher summary export. Separate column spec (and its own button) rather
// than one sheet mixing per-mark and per-teacher rows, which could not be
// pivoted or summed.
$teacherExportColumns = [
    ['label' => 'Teacher',         'key' => 'teacher_name',    'type' => 'text',    'width' => 26],
    ['label' => 'Employee Code',   'key' => 'employee_code',   'type' => 'text',    'width' => 15],
    ['label' => 'Classes Taught',  'key' => 'classes_taught',  'type' => 'int',     'width' => 14],
    ['label' => 'Sessions Taught', 'key' => 'sessions_taught', 'type' => 'int',     'width' => 15],
    ['label' => 'Assigned',        'key' => 'assigned',        'type' => 'int',     'width' => 11],
    ['label' => 'Unique Students', 'key' => 'unique_students', 'type' => 'int',     'width' => 15],
    ['label' => 'Avg Class Size',  'key' => 'avg_class_size',  'type' => 'number',  'width' => 14],
    ['label' => 'Present',         'key' => 'present',         'type' => 'int',     'width' => 10],
    ['label' => 'Absent',          'key' => 'absent',          'type' => 'int',     'width' => 10],
    ['label' => 'Late',            'key' => 'late',            'type' => 'int',     'width' => 10],
    ['label' => 'MC',              'key' => 'mc',              'type' => 'int',     'width' => 10],
    ['label' => 'Attendance Rate', 'key' => 'rate',            'type' => 'percent', 'width' => 15],
    ['label' => 'Flag',            'key' => 'flag',            'type' => 'text',    'width' => 18],
];

$branchLabel = 'All Branches';
foreach ($branches as $b) {
    if ((string)$branchId === (string)$b['id']) {
        $branchLabel = $b['branch_name'];
    }
}
$teacherLabel = 'All Teachers';
foreach ($teacherOptions as $t) {
    if ((string)$teacherId === (string)$t['id']) {
        $teacherLabel = $t['full_name'];
    }
}
$studentLabel = $studentQ !== '' ? 'Matching "' . $studentQ . '"' : 'All Students';
$naClassLabel = '';
foreach ($naClassOptions as $c) {
    if ($naClass === (int)$c['id']) {
        $naClassLabel = $c['class_name'];
    }
}
$naTeacherLabel = '';
foreach ($teacherOptions as $t) {
    if ($naTeacher === (int)$t['id']) {
        $naTeacherLabel = $t['full_name'];
    }
}

$reportFilters = [
    'Date Range'      => date('d M Y', strtotime($startDate)) . ' – ' . date('d M Y', strtotime($endDate)),
    'Group'           => $stuGroup !== '' ? $groupLabels[$stuGroup] : 'All students',
    'Attending'       => $attendFilter === '' ? 'All' : ($attendFilter === 'active' ? 'Came in the last 30 days' : 'No class in the last 30 days'),
    'Status'          => $status !== '' ? $status : 'All',
    'Branch'          => $branchLabel,
    'Teacher'         => $teacherLabel,
    'Student'         => $studentLabel,
    'Attendance Rate' => number_format($attendanceRate, 1) . '% of ' . number_format($attendanceOpportunities) . ' marks',
];
if ($onlyFlagged) {
    $reportFilters['Filtered To'] = 'Records with no booking on file';
}

if (($_GET['export'] ?? '') === 'excel') {
    // Teacher × month pivot. Columns are built from the month list, so the
    // sheet has the same shape as the table on screen and can be pivoted or
    // charted directly in Excel.
    if (($_GET['dataset'] ?? '') === 'monthly') {
        $pivotColumns = [
            ['label' => 'Teacher',       'key' => 'teacher_name',  'type' => 'text', 'width' => 26],
            ['label' => 'Employee Code', 'key' => 'employee_code', 'type' => 'text', 'width' => 15],
        ];
        foreach ($monthColumns as $ym => $label) {
            $pivotColumns[] = [
                'label' => $label,
                'key'   => 'm_' . $ym,
                'type'  => $metric === 'rate' ? 'percent' : 'int',
                'width' => 11,
            ];
        }
        $pivotColumns[] = [
            'label' => $metric === 'rate' ? 'Overall rate' : 'Total',
            'key'   => 'row_total',
            'type'  => $metric === 'rate' ? 'percent' : 'int',
            'width' => 13,
        ];

        $pivotRows = [];
        foreach ($teacherRows as $t) {
            $row = ['teacher_name' => $t['teacher_name'], 'employee_code' => $t['employee_code']];
            foreach (array_keys($monthColumns) as $ym) {
                $row['m_' . $ym] = monthly_cell($monthlyByTeacher, $t['teacher_id'], $ym, $metric);
            }
            $row['row_total'] = monthly_row_total($monthlyByTeacher, $t, $metric);
            $pivotRows[] = $row;
        }

        report_send_excel('teacher-monthly-' . $metric . '_' . $startDate . '_to_' . $endDate, [
            'title'   => 'Teacher Performance by Month — ' . $metrics[$metric],
            'filters' => $reportFilters + ['Metric' => $metrics[$metric]],
            'columns' => $pivotColumns,
            'rows'    => $pivotRows,
        ]);
    }

    if (($_GET['dataset'] ?? '') === 'teachers') {
        report_send_excel('attendance-by-teacher_' . $startDate . '_to_' . $endDate, [
            'title'   => 'Attendance by Teacher',
            'filters' => $reportFilters + ['Idle Teachers' => (string)$idleCount],
            'columns' => $teacherExportColumns,
            'rows'    => $teacherRows,
            'totals'  => [
                'classes_taught'  => array_sum(array_column($teacherRows, 'classes_taught')),
                'sessions_taught' => array_sum(array_column($teacherRows, 'sessions_taught')),
                'assigned'        => array_sum(array_column($teacherRows, 'assigned')),
                'present'         => array_sum(array_column($teacherRows, 'present')),
                'absent'          => array_sum(array_column($teacherRows, 'absent')),
                'late'            => array_sum(array_column($teacherRows, 'late')),
                'mc'              => array_sum(array_column($teacherRows, 'mc')),
            ],
        ]);
    }

    if (($_GET['dataset'] ?? '') === 'absent') {
        report_send_excel('not-attending-' . ($naAway === 'never' ? 'never-came' : $naDays . '-days') . '_' . $attendToday, [
            'title'   => 'Students Not Attending (' . $naTitle . ')',
            'filters' => array_intersect_key($reportFilters, array_flip(['Group', 'Branch', 'Student'])) + array_filter([
                'Class'    => $naClass ? $naClassLabel : '',
                'Teacher'  => $naTeacher ? $naTeacherLabel : '',
            ]) + ['Away for' => $naAwayLabels[$naAway], 'As of' => date('d M Y', strtotime($attendToday))],
            'columns' => [
                ['label' => 'Student',         'key' => 'student_name',  'type' => 'text', 'width' => 26],
                ['label' => 'Student ID',      'key' => 'student_code',  'type' => 'text', 'width' => 14],
                ['label' => 'Group',           'key' => 'student_group', 'type' => 'text', 'width' => 14],
                ['label' => 'Branch',          'key' => 'branches',      'type' => 'text', 'width' => 22],
                ['label' => 'Classes',         'key' => 'classes',       'type' => 'text', 'width' => 30],
                ['label' => 'Mobile',          'key' => 'mobile',        'type' => 'text', 'width' => 16],
                ['label' => 'Last attended',   'key' => 'last_attended', 'type' => 'date', 'width' => 14],
                ['label' => 'Days since',      'key' => 'days_since',    'type' => 'int',  'width' => 11],
            ],
            'rows'    => $notAttending,
        ]);
    }

    report_send_excel('student-attendance_' . $startDate . '_to_' . $endDate, [
        'title'   => 'Student Attendance Report',
        'filters' => $reportFilters,
        'columns' => $exportColumns,
        'rows'    => $report,
    ]);
}

// The records table pages like the other reports. A busy centre generates tens
// of thousands of marks in a year, and rendering them all produced a page of
// well over 10 MB that the browser struggled to lay out. Totals, the KPI cards,
// the per-teacher summary and both exports all still read the full $report /
// $records — only the on-screen table is sliced. The printed copy takes
// everything, since a PDF that stops at row 50 is worse than no PDF.
$isPrint      = report_is_print_mode();

// The missing list pages too — an unattended centre can accumulate hundreds of
// unmarked occurrences, and the whole point of the table is to work through it.
$missPerPage    = 50;
$missTotalPages = max(1, (int)ceil($missingCount / $missPerPage));
$missPage       = max(1, min($missTotalPages, (int)($_GET['mpage'] ?? 1)));
$pagedMissing   = $isPrint
    ? $missingAttendance
    : array_slice($missingAttendance, ($missPage - 1) * $missPerPage, $missPerPage);

$perPage      = 50;
$total        = count($records);
$totalPages   = max(1, (int)ceil($total / $perPage));
$page         = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedRecords = $isPrint ? $records : array_slice($records, ($page - 1) * $perPage, $perPage);

$pageTitle = $view === 'teachers' ? 'Teacher Attendance Report' : 'Student Attendance Report';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1><?php echo e($pageTitle); ?></h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <?php echo report_print_head($pageTitle, $view === 'teachers' ? array_diff_key($reportFilters, ['Group' => 1, 'Student' => 1, 'Attendance Rate' => 1]) : $reportFilters); ?>

        <?php if ($view === 'teachers'): ?>
            <?php $reportTab = 'classes'; require __DIR__ . '/../../../includes/partials/teacher_report_tabs.php'; ?>
        <?php endif; ?>

        <?php if ($view === 'students'): ?>
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Attendance Rate</h3>
                <div class="number"><?php echo number_format($attendanceRate, 1); ?>%</div>
                <p class="muted-text">Present + late, of <?php echo number_format($attendanceOpportunities); ?> marks</p>
            </div>

            <div class="dashboard-card">
                <h3>Present</h3>
                <div class="number"><?php echo $counts['PRESENT']; ?></div>
                <p class="muted-text"><?php echo $counts['LATE']; ?> late arrival<?php echo $counts['LATE'] === 1 ? '' : 's'; ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Absent</h3>
                <div class="number"><?php echo $counts['ABSENT'] + $counts['MC']; ?></div>
                <p class="muted-text"><?php echo number_format($absenceRate, 1); ?>% — <?php echo $counts['MC']; ?> on MC</p>
            </div>

            <div class="dashboard-card">
                <h3>Total Records</h3>
                <div class="number"><?php echo count($records); ?></div>
                <p class="muted-text"><?php echo $counts['HOLIDAY']; ?> holiday mark<?php echo $counts['HOLIDAY'] === 1 ? '' : 's'; ?> excluded from rates</p>
            </div>

            <div class="dashboard-card" style="<?php echo $flaggedCount > 0 ? 'border-color:#fbbf24;background:#fffbeb;' : ''; ?>">
                <h3>No Booking Found</h3>
                <div class="number" style="<?php echo $flaggedCount > 0 ? 'color:#92400e;' : ''; ?>"><?php echo $flaggedCount; ?></div>
            </div>

            <div class="dashboard-card<?php echo $notAttendingCount > 0 ? ' rep-card-warn' : ''; ?>">
                <h3><a href="#not-attending" style="color:inherit;text-decoration:none;">Not Attending <?php echo e($naTitle); ?></a></h3>
                <div class="number"><?php echo number_format($notAttendingCount); ?></div>
                <p class="muted-text"><?php echo $naAway === 'never' ? 'In a class, never came' : 'In a class, no visit since ' . e(date('j M', strtotime($naSince))); ?></p>
            </div>

            <div class="dashboard-card" style="<?php echo $missingCount > 0 ? 'border-color:#f87171;background:#fef2f2;' : ''; ?>">
                <h3><a href="#missing-attendance" style="color:inherit;text-decoration:none;">Unmarked / Missing</a></h3>
                <div class="number" style="<?php echo $missingCount > 0 ? 'color:#991b1b;' : ''; ?>"><?php echo $missingCount; ?></div>
            </div>
        </div>

        <?php if ($flaggedCount > 0): ?>
        <div class="alert-warning" style="margin-top:20px;">
            <strong><?php echo $flaggedCount; ?></strong> attendance record<?php echo $flaggedCount !== 1 ? 's' : ''; ?>
            have no matching booking for that student on that date — i.e. attendance was marked without a drop-in booking on record.
            These should usually be excluded from absence calculations.
        </div>
        <?php endif; ?>
        <?php else: ?>
        <div class="dashboard-grid">
            <div class="dashboard-card<?php echo $idleCount > 0 ? ' rep-card-warn' : ''; ?>">
                <h3>Idle Teachers</h3>
                <div class="number"><?php echo $idleCount; ?></div>
                <p class="muted-text">0 sessions and 0 take-overs this period</p>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($view === 'teachers'): ?>
        <div class="content-card" id="filters">
            <h2>Filters</h2>
            <p class="muted-text">Applies to every section on this page — set a date range to look back over previous months.</p>

            <form method="get" class="filter-form">
                <input type="hidden" name="view" value="<?php echo e($view); ?>">
                <input type="hidden" name="group" value="<?php echo e($stuGroup); ?>">
                <input type="hidden" name="tview" value="<?php echo e($teacherView); ?>">
                <input type="hidden" name="metric" value="<?php echo e($metric); ?>">
                <div>
                    <label>Start Date</label>
                    <input type="date" name="start_date" value="<?php echo e($startDate); ?>" class="filter-input">
                </div>

                <div>
                    <label>End Date</label>
                    <input type="date" name="end_date" value="<?php echo e($endDate); ?>" class="filter-input">
                </div>

                <div>
                    <label>Status</label>
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <?php foreach (['PRESENT', 'ABSENT', 'LATE', 'MC', 'HOLIDAY'] as $option): ?>
                            <option value="<?php echo $option; ?>" <?php echo $status === $option ? 'selected' : ''; ?>>
                                <?php echo $option; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Branch</label>
                    <select name="branch_id" class="filter-input" onchange="this.form.submit()">
                        <?php if (!is_branch_scoped()): ?>
                        <option value="">All Branches</option>
                        <?php endif; ?>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Teacher</label>
                    <select name="teacher_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Teachers</option>
                        <?php foreach ($teacherOptions as $t): ?>
                            <option value="<?php echo e($t['id']); ?>" <?php echo (string)$teacherId === (string)$t['id'] ? 'selected' : ''; ?>>
                                <?php echo e($t['full_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="self-end" style="display:flex;align-items:center;gap:8px;height:44px;">
                    <label style="display:flex;align-items:center;gap:7px;margin:0;text-transform:none;letter-spacing:normal;font-size:14px;color:var(--text-body);cursor:pointer;">
                        <input type="checkbox" name="only_flagged" value="1" <?php echo $onlyFlagged ? 'checked' : ''; ?> style="width:16px;height:16px;">
                        Only outside-enrollment
                    </label>
                </div>

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <?php if ($view === 'teachers'): ?>
        <div class="content-card" id="by-teacher">
            <div class="page-title-row">
                <div>
                    <h2>By Teacher</h2>
                    <p class="muted-text">The same attendance marks, grouped per teacher, for the range set above.</p>
                </div>
                <?php // The export follows whichever view is on screen. ?>
                <?php echo report_toolbar($teacherView === 'monthly' ? 'monthly' : 'teachers', false); ?>
            </div>

            <?php
            // Summary totals the whole range into one row per teacher; month
            // view breaks the same range out per month. Plain links, so each
            // view has a shareable URL and works without JS.
            $viewBase = $_GET;
            unset($viewBase['page'], $viewBase['export'], $viewBase['print'], $viewBase['dataset']);
            ?>
            <div class="tm-metric-switch" role="group" aria-label="How to group the teacher figures">
                <a class="tm-metric-btn<?php echo $teacherView === 'summary' ? ' is-active' : ''; ?>"
                   href="?<?php echo e(http_build_query(array_merge($viewBase, ['tview' => 'summary']))); ?>#by-teacher">Summary</a>
                <a class="tm-metric-btn<?php echo $teacherView === 'monthly' ? ' is-active' : ''; ?>"
                   href="?<?php echo e(http_build_query(array_merge($viewBase, ['tview' => 'monthly']))); ?>#by-teacher">Month by month</a>
            </div>

            <?php if ($teacherView === 'summary'): ?>
            <p class="muted-text">
                Attendance-rate = (Present + Late) ÷ (Present + Late + Absent) — Medical Certificate and Holiday
                marks are excluded from that ratio since neither is a no-show. <strong>Sessions Taught</strong> counts distinct
                class/date occurrences that teacher has attendance marked for.
                <strong>Assigned</strong> counts take-over claims (via "Set teacher") in the same range —
                including ones where attendance hasn't been marked yet, which is why this can be higher than
                Sessions Taught for a teacher who just took something over.
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Teacher</th>
                        <th>Classes</th>
                        <th>Sessions Taught</th>
                        <th>Assigned</th>
                        <th>Unique Students</th>
                        <th>Avg Class Size</th>
                        <th>Present</th>
                        <th>Absent</th>
                        <th>Late</th>
                        <th>MC</th>
                        <th>Attendance Rate</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($teacherRows)): ?>
                        <tr>
                            <td data-label="" colspan="11">No active teachers match this filter.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($teacherRows as $t): ?>
                        <?php
                            $isIdle = $t['flag'] !== '';
                            $isLowAttendance = $t['rate'] !== null && $t['rate'] < 70.0;
                        ?>
                        <tr>
                            <td data-label="Teacher">
                                <?php echo e($t['teacher_name']); ?><br>
                                <small class="muted-text"><?php echo e($t['employee_code']); ?></small>
                            </td>
                            <td data-label="Classes"><?php echo $t['classes_taught']; ?></td>
                            <td data-label="Sessions Taught">
                                <?php echo $t['sessions_taught']; ?>
                                <?php if ($isIdle): ?>
                                    <br><small style="color:var(--danger);font-weight:600;">⚠ Idle this period</small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Assigned"><?php echo $t['assigned']; ?></td>
                            <td data-label="Unique Students"><?php echo $t['unique_students']; ?></td>
                            <td data-label="Avg Class Size"><?php echo $t['avg_class_size'] !== null ? $t['avg_class_size'] : '—'; ?></td>
                            <td data-label="Present"><?php echo $t['present']; ?></td>
                            <td data-label="Absent"><?php echo $t['absent']; ?></td>
                            <td data-label="Late"><?php echo $t['late']; ?></td>
                            <td data-label="MC"><?php echo $t['mc']; ?></td>
                            <td data-label="Attendance Rate">
                                <?php if ($t['rate'] !== null): ?>
                                    <?php echo $t['rate']; ?>%
                                    <?php if ($isLowAttendance): ?>
                                        <br><small style="color:var(--danger);font-weight:600;">⚠ Below 70%</small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <?php
            // Metric switch as plain links so it survives without JS, keeps the
            // page's filters, and gives each view a shareable URL.
            $metricBase = $_GET;
            unset($metricBase['page'], $metricBase['export'], $metricBase['print'], $metricBase['dataset']);
            $metricBase['tview'] = 'monthly'; // stay on this view when switching metric
            ?>
            <div class="tm-metric-switch" role="group" aria-label="Metric shown in the table">
                <?php foreach ($metrics as $key => $label): ?>
                    <a class="tm-metric-btn<?php echo $metric === $key ? ' is-active' : ''; ?>"
                       href="?<?php echo e(http_build_query(array_merge($metricBase, ['metric' => $key]))); ?>#by-teacher">
                        <?php echo e($label); ?>
                    </a>
                <?php endforeach; ?>
            </div>

            <div class="table-scroll" id="teacher-monthly">
                <table class="tm-pivot">
                    <thead>
                    <tr>
                        <th class="tm-sticky">Teacher</th>
                        <?php foreach ($monthColumns as $ym => $label): ?>
                            <th class="tm-num"><?php echo e($label); ?></th>
                        <?php endforeach; ?>
                        <th class="tm-num"><?php echo $metric === 'rate' ? 'Overall' : 'Total'; ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($teacherRows)): ?>
                        <tr><td data-label="" colspan="<?php echo count($monthColumns) + 2; ?>">No active teachers match this filter.</td></tr>
                    <?php endif; ?>

                    <?php foreach ($teacherRows as $t): ?>
                        <tr>
                            <td class="tm-sticky" data-label="Teacher">
                                <?php echo e($t['teacher_name']); ?>
                                <?php if ($t['employee_code'] !== ''): ?>
                                    <br><small class="muted-text"><?php echo e($t['employee_code']); ?></small>
                                <?php endif; ?>
                            </td>

                            <?php foreach (array_keys($monthColumns) as $ym): ?>
                                <?php
                                    $value = monthly_cell($monthlyByTeacher, $t['teacher_id'], $ym, $metric);
                                    // Below the same 70% line the summary flags.
                                    $low = $metric === 'rate' && $value !== null && $value < 70.0;
                                ?>
                                <td class="tm-num<?php echo $low ? ' tm-low' : ''; ?>" data-label="<?php echo e($monthColumns[$ym]); ?>">
                                    <?php
                                    if ($value === null) {
                                        echo '<span class="tm-zero">—</span>';
                                    } elseif ($metric === 'rate') {
                                        echo number_format((float)$value, 1) . '%';
                                    } else {
                                        echo number_format((int)$value);
                                    }
                                    ?>
                                </td>
                            <?php endforeach; ?>

                            <?php $rowTotal = monthly_row_total($monthlyByTeacher, $t, $metric); ?>
                            <td class="tm-num tm-total" data-label="Total">
                                <?php
                                if ($rowTotal === null) {
                                    echo '—';
                                } elseif ($metric === 'rate') {
                                    echo number_format((float)$rowTotal, 1) . '%';
                                } else {
                                    echo number_format((int)$rowTotal);
                                }
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>

                    <?php if (!empty($teacherRows) && $metric !== 'rate'): ?>
                    <tfoot>
                        <tr>
                            <td class="tm-sticky"><strong>All teachers</strong></td>
                            <?php
                            $grand = 0;
                            foreach (array_keys($monthColumns) as $ym):
                                $colTotal = 0;
                                foreach ($teacherRows as $t) {
                                    $colTotal += (int)monthly_cell($monthlyByTeacher, $t['teacher_id'], $ym, $metric);
                                }
                                $grand += $colTotal;
                            ?>
                                <td class="tm-num"><strong><?php echo number_format($colTotal); ?></strong></td>
                            <?php endforeach; ?>
                            <td class="tm-num tm-total"><strong><?php echo number_format($grand); ?></strong></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>

            <p class="muted-text" style="margin-top:12px;">
                <?php if ($metric === 'rate'): ?>
                    Attendance rate = (present + late) ÷ (present + late + absent) for the marks that teacher recorded that month.
                    “Overall” is the whole-range rate, not an average of the monthly ones — averaging would weight a month with three marks
                    the same as a month with three hundred. Months with no marks show “—”, never 0%.
                <?php else: ?>
                    “—” means the teacher recorded nothing that month. Sessions count distinct class/date occurrences, so two classes on the
                    same day count twice and a class taught weekly counts once per week.
                <?php endif; ?>
            </p>
            <?php endif; ?>
        </div>

        <?php endif; ?>

        <?php if ($view === 'students'): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Attendance Records</h2>
                    <p class="muted-text">
                        <?php if ($studentQ !== ''): ?>
                            Marks for students matching <strong><?php echo e($studentQ); ?></strong>
                        <?php else: ?>
                            Every attendance mark
                        <?php endif; ?>
                        &middot; <?php echo e(date('d M Y', strtotime($startDate))); ?>
                        &ndash; <?php echo e(date('d M Y', strtotime($endDate))); ?>
                    </p>
                </div>
                <?php echo report_toolbar(); ?>
            </div>

            <?php if (!$isPrint): ?>
            <form method="get" class="filter-form" id="filters" style="margin-bottom:14px;">
                <div>
                    <label>From</label>
                    <input type="date" name="start_date" value="<?php echo e($startDate); ?>" class="filter-input">
                </div>
                <div>
                    <label>To</label>
                    <input type="date" name="end_date" value="<?php echo e($endDate); ?>" class="filter-input">
                </div>
                <div>
                    <label>Student</label>
                    <input type="text" name="student_q" value="<?php echo e($studentQ); ?>" class="filter-input" placeholder="Name or code">
                </div>
                <div>
                    <label>Attending</label>
                    <select name="attending" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="active" <?php echo $attendFilter === 'active' ? 'selected' : ''; ?>>Active (last 30 days)</option>
                        <option value="inactive" <?php echo $attendFilter === 'inactive' ? 'selected' : ''; ?>>Inactive (30+ days)</option>
                    </select>
                </div>
                <div>
                    <label>Group</label>
                    <select name="group" class="filter-input" onchange="this.form.submit()">
                        <option value="">Kids &amp; adults</option>
                        <?php foreach ($groupLabels as $gk => $gl): ?>
                            <option value="<?php echo e($gk); ?>" <?php echo $stuGroup === $gk ? 'selected' : ''; ?>><?php echo e($gl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Branch</label>
                    <select name="branch_id" class="filter-input" onchange="this.form.submit()">
                        <?php if (!is_branch_scoped()): ?>
                        <option value="">All Branches</option>
                        <?php endif; ?>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>><?php echo e($branch['branch_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Teacher</label>
                    <select name="teacher_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Teachers</option>
                        <?php foreach ($teacherOptions as $t): ?>
                            <option value="<?php echo e($t['id']); ?>" <?php echo (string)$teacherId === (string)$t['id'] ? 'selected' : ''; ?>><?php echo e($t['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Status</label>
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <?php foreach (['PRESENT', 'ABSENT', 'LATE', 'MC', 'HOLIDAY'] as $option): ?>
                            <option value="<?php echo $option; ?>" <?php echo $status === $option ? 'selected' : ''; ?>><?php echo ucfirst(strtolower($option === 'MC' ? 'MC' : $option)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="self-end" style="display:flex;align-items:center;gap:8px;height:44px;">
                    <label style="display:flex;align-items:center;gap:7px;margin:0;text-transform:none;letter-spacing:normal;font-size:14px;color:var(--text-body);cursor:pointer;">
                        <input type="checkbox" name="only_flagged" value="1" <?php echo $onlyFlagged ? 'checked' : ''; ?> style="width:16px;height:16px;">
                        No booking only
                    </label>
                </div>
                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>
                <?php if ($studentQ !== '' || $attendFilter !== '' || $stuGroup !== '' || ($branchId !== '' && !is_branch_scoped()) || $teacherId !== '' || $status !== '' || $onlyFlagged): ?>
                <div class="self-end">
                    <a class="report-export-btn" href="?<?php echo e(http_build_query(['start_date' => $startDate, 'end_date' => $endDate])); ?>">Reset</a>
                </div>
                <?php endif; ?>
            </form>
            <?php endif; ?>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
                        <th>Group</th>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Session</th>
                        <th>Teacher</th>
                        <th>Level</th>
                        <th>Status</th>
                        <th>Booking</th>
                        <th>Remarks</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td data-label="" colspan="11">No attendance records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($pagedRecords as $record): ?>
                        <?php $outside = (int)$record['enrolled_on_date'] === 0; ?>
                        <tr <?php echo $outside ? 'style="background:#fffbeb;"' : ''; ?>>
                            <td data-label="Date" style="white-space:nowrap;"><?php echo e(date('j M Y', strtotime($record['attendance_date']))); ?></td>
                            <td data-label="Student">
                                <?php echo e($record['student_name']); ?><br>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
                            <td data-label="Group"><?php echo e($record['student_group']); ?></td>
                            <td data-label="Class">
                                <?php echo e($record['class_name']); ?><br>
                                <small><?php echo e($record['class_code']); ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($record['branch_name']); ?></td>
                            <td data-label="Session">
                                <?php echo e($record['day_of_week']); ?>
                                <?php echo e(substr($record['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($record['end_time'], 0, 5)); ?>
                            </td>
                            <td data-label="Teacher"><?php echo $record['teacher_name'] ? e($record['teacher_name']) : '<span class="muted-text">—</span>'; ?></td>
                            <td data-label="Level"><?php echo $record['level_name'] ? e($record['level_name']) : '<span class="muted-text">—</span>'; ?></td>
                            <td data-label="Status"><?php echo e($record['status']); ?></td>
                            <td data-label="Booking">
                                <?php if ($outside): ?>
                                    <span class="pill pill-warning">⚠ No booking</span>
                                <?php else: ?>
                                    <span class="pill pill-success">Booked</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Remarks"><?php echo e($record['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if (!$isPrint): ?>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
            <?php endif; ?>
        </div>

        <div class="content-card" id="not-attending">
            <?php
            $naPerPage = 25;
            $naPages = max(1, (int)ceil($notAttendingCount / $naPerPage));
            $naPage = max(1, min($naPages, (int)($_GET['apage'] ?? 1)));
            $naRows = $isPrint ? $notAttending : array_slice($notAttending, ($naPage - 1) * $naPerPage, $naPerPage);
            $naQ = $_GET; unset($naQ['export'], $naQ['print'], $naQ['dataset']);
            $naKeep = $naQ; unset($naKeep['na_class'], $naKeep['na_teacher'], $naKeep['na_away'], $naKeep['apage']);
            $naFiltered = $naClass || $naTeacher || $naAway !== '30';
            ?>
            <div class="page-title-row">
                <div>
                    <h2>Not Attending (<?php echo e($naTitle); ?>)</h2>
                    <p class="muted-text"><?php if ($naAway === 'never'): ?>Students in a class who have never come.<?php else: ?>Students in a class who haven't come since <?php echo e(date('j M Y', strtotime($naSince))); ?> (or never), longest away first.<?php endif; ?> As of today; follows the student, group and branch filters above.</p>
                </div>
                <?php echo report_toolbar('absent', false); ?>
            </div>
            <?php if (!$isPrint): ?>
            <form method="get" action="#not-attending" class="filter-form no-print" style="margin-bottom:14px;">
                <?php foreach ($naKeep as $k => $v): if (is_array($v)) { continue; } ?>
                    <input type="hidden" name="<?php echo e($k); ?>" value="<?php echo e($v); ?>">
                <?php endforeach; ?>
                <div>
                    <label>Away for</label>
                    <select name="na_away" class="filter-input" onchange="this.form.submit()">
                        <?php foreach ($naAwayLabels as $k => $l): ?>
                            <option value="<?php echo e($k); ?>" <?php echo $naAway === (string)$k ? 'selected' : ''; ?>><?php echo e($l); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Class</label>
                    <select name="na_class" class="filter-input" onchange="this.form.submit()">
                        <option value="">All classes</option>
                        <?php foreach ($naClassOptions as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo $naClass === (int)$c['id'] ? 'selected' : ''; ?>><?php echo e($c['class_name']); ?><?php echo $branchId === '' && $c['branch_name'] ? ' — ' . e($c['branch_name']) : ''; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Teacher</label>
                    <select name="na_teacher" class="filter-input" onchange="this.form.submit()">
                        <option value="">All teachers</option>
                        <?php foreach ($teacherOptions as $t): ?>
                            <option value="<?php echo (int)$t['id']; ?>" <?php echo $naTeacher === (int)$t['id'] ? 'selected' : ''; ?>><?php echo e($t['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($naFiltered): ?>
                <div style="align-self:flex-end;"><a href="?<?php echo e(http_build_query($naKeep)); ?>#not-attending">Clear</a></div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr><th>Student</th><th>Group</th><th>Branch</th><th>Classes</th><th>Mobile</th><th>Last attended</th><th>Days away</th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$notAttending): ?>
                        <tr><td colspan="7"><?php echo $naFiltered ? 'No students match these filters.' : 'Everyone in a class has come in the last 30 days.'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ($naRows as $n): ?>
                        <tr>
                            <td data-label="Student"><a href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$n['student_id']; ?>"><?php echo e($n['student_name']); ?></a><br><small><?php echo e($n['student_code']); ?></small></td>
                            <td data-label="Group"><?php echo e($n['student_group']); ?></td>
                            <td data-label="Branch"><?php echo e($n['branches'] ?: '—'); ?></td>
                            <td data-label="Classes"><?php echo e($n['classes'] ?: '—'); ?></td>
                            <td data-label="Mobile"><?php echo e($n['mobile'] ?: '—'); ?></td>
                            <td data-label="Last attended" style="white-space:nowrap;"><?php echo $n['last_attended'] ? e(date('j M Y', strtotime($n['last_attended']))) : 'Never'; ?></td>
                            <td data-label="Days away"><?php echo $n['days_since'] === null ? '—' : (int)$n['days_since']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$isPrint && $naPages > 1): ?>
                <div class="pagination no-print" style="display:flex;gap:10px;align-items:center;margin-top:10px;">
                    <?php if ($naPage > 1): ?><a href="?<?php echo e(http_build_query(array_merge($naQ, ['apage' => $naPage - 1]))); ?>#not-attending">&larr; Prev</a><?php endif; ?>
                    <span class="muted-text">Page <?php echo $naPage; ?> of <?php echo $naPages; ?> &middot; <?php echo number_format($notAttendingCount); ?> students</span>
                    <?php if ($naPage < $naPages): ?><a href="?<?php echo e(http_build_query(array_merge($naQ, ['apage' => $naPage + 1]))); ?>#not-attending">Next &rarr;</a><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="content-card" id="missing-attendance">
            <?php
            // Folded away by default: it is a to-do list, not part of reading the
            // report, and it can run to hundreds of rows. Opened automatically
            // when you are already working in it (a page was requested) or when
            // you arrived from the KPI card's #missing-attendance link, and
            // always for the printed copy.
            $missingOpen = $isPrint || isset($_GET['mpage']);
            ?>
            <details class="report-section"<?php echo $missingOpen ? ' open' : ''; ?>>
                <summary>
                    <h2>Unmarked / Missing Attendance</h2>
                    <?php if ($missingCount > 0): ?>
                        <span class="pill pill-warning"><?php echo $missingCount; ?></span>
                    <?php endif; ?>
                </summary>

            <p class="muted-text">
                Students who <strong>booked a seat</strong> but have no attendance record, for a session
                occurrence that has already taken place (on or before today), within the date range above.
                Booking is per exact date (drop-in, not a standing weekly roster), and skips sessions
                marked "not held".
                <?php if ($status !== ''): ?><br><em>Note: this list ignores the Status filter — unmarked sessions have no status.</em><?php endif; ?>
            </p>

            <?php if ($missingCount === 0): ?>
                <div class="alert-success" style="margin-top:12px;">
                    Nothing missing — every enrolled student has a record for past sessions in this range.
                </div>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Date</th>
                            <th>Student</th>
                            <th>Class</th>
                            <th>Branch</th>
                            <th>Session</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pagedMissing as $m): ?>
                            <tr style="background:#fef2f2;">
                                <td data-label="Date"><?php echo e($m['session_date']); ?></td>
                                <td data-label="Student">
                                    <?php echo e($m['full_name']); ?><br>
                                    <small><?php echo e($m['student_code']); ?></small>
                                </td>
                                <td data-label="Class">
                                    <?php echo e($m['class_name']); ?><br>
                                    <small><?php echo e($m['class_code']); ?></small>
                                </td>
                                <td data-label="Branch"><?php echo e($m['branch_name']); ?></td>
                                <td data-label="Session">
                                    <?php echo e(ucfirst(strtolower($m['day_of_week']))); ?>
                                    <?php echo e(substr($m['start_time'], 0, 5)); ?>-<?php echo e(substr($m['end_time'], 0, 5)); ?>
                                    <?php if (!empty($m['is_replacement'])): ?>
                                        <span class="pill pill-warning" title="One-off replacement / makeup class">Replacement</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="">
                                    <?php // Replacements re-enter take.php in makeup mode (makeup_date), not the normal weekly date. ?>
                                    <a class="btn-link" href="<?php echo BASE_URL; ?>/modules/admin/attendance/take.php?class_session_id=<?php echo e($m['class_session_id']); ?>&<?php echo !empty($m['is_replacement']) ? 'makeup_date' : 'date'; ?>=<?php echo e($m['session_date']); ?>">
                                        Mark now
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (!$isPrint): ?>
                    <?php
                    // The shared control, driven off mpage so it is independent of
                    // the Attendance Records pager above.
                    $pagParam   = 'mpage';
                    $pagHash    = '#missing-attendance';
                    $page       = $missPage;
                    $perPage    = $missPerPage;
                    $total      = $missingCount;
                    $totalPages = $missTotalPages;
                    require __DIR__ . '/../../../includes/partials/pagination.php';
                    ?>
                <?php else: ?>
                    <p class="muted-text" style="margin-top:14px;">
                        <?php echo $missingCount; ?> missing record<?php echo $missingCount !== 1 ? 's' : ''; ?>.
                    </p>
                <?php endif; ?>
            <?php endif; ?>
            </details>
        </div>
        <?php endif; ?>
    </div>

    <script>
    // The KPI card links to #missing-attendance; unfold the section so the jump
    // doesn't land on a closed summary. Covers both a fresh load with the hash
    // and clicking the link while already on the page.
    (function () {
        var card = document.getElementById('missing-attendance');
        if (!card) return;
        var panel = card.querySelector('details.report-section');
        if (!panel) return;

        function openIfTargeted() {
            if (window.location.hash === '#missing-attendance') {
                panel.open = true;
                card.scrollIntoView({ block: 'start' });
            }
        }
        window.addEventListener('hashchange', openIfTargeted);
        openIfTargeted();

        // Ctrl+P on the normal page: a collapsed <details> prints nothing, and
        // CSS can't force one open. The Download PDF button takes the ?print=1
        // route instead, which is already expanded server-side.
        window.addEventListener('beforeprint', function () { panel.open = true; });
    })();
    </script>

<?php echo report_print_script(); ?>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>