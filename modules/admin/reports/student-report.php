<?php
/**
 * Student Report — the student roster, and the intake question the roster alone
 * cannot answer: how many joined in a given period, and how that compares with
 * the months before it.
 *
 * "New student" here means students.enrollment_date falling inside the selected
 * range. That column is set when the student record is created (see
 * modules/admin/users/create.php), so it is the school's own sign-up date rather
 * than a row timestamp — which is what a client means by "new students this
 * month", including a student back-dated after a late data entry.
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
// Previously missing on this page while every other report had them — an admin
// could reach the roster with module_reports switched off.
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_student_levels_schema($pdo); // DDL — student_levels, for the current-level column

$status    = $_GET['status'] ?? '';
$branchId  = $_GET['branch_id'] ?? '';

// Branch admin: the branch filter is not theirs to widen — pin it to their own
// branch whatever the query string says, and offer only that one option below.
if (is_branch_scoped()) {
    $branchId = (string)(int)current_branch_id();
}

$classId   = $_GET['class_id'] ?? '';
// Kids / adults filter (students.learner_type).
ensure_student_learner_type_column($pdo);
$learnerType = strtoupper(trim($_GET['learner_type'] ?? ''));
if ($learnerType !== 'UNSET' && learner_type_from_input($learnerType) === null) {
    $learnerType = '';
}
// Attending = came to at least one class (present or late) in the last 30 days.
// This is separate from the account status, which stays ACTIVE until someone
// deactivates the student.
$attendWindowDays = 30;
$attendToday = app_today();
$attendSince = date('Y-m-d', strtotime($attendToday . ' -' . $attendWindowDays . ' days'));
$attending = strtolower(trim($_GET['attending'] ?? ''));
if (!in_array($attending, ['active', 'inactive'], true)) {
    $attending = '';
}
$joinedFrom = trim($_GET['joined_from'] ?? '');
$joinedTo   = trim($_GET['joined_to'] ?? '');

// "New students only" is the intake view of this page: it preselects the current
// month so the most common question ("who joined this month?") is one click away.
$newOnly = ($_GET['new_only'] ?? '') === '1';
if ($newOnly && $joinedFrom === '' && $joinedTo === '') {
    $joinedFrom = date('Y-m-01');
    $joinedTo   = date('Y-m-t');
}

$branches = selectable_branches($pdo, false);

// Branch admin: their own branch's classes only.
$classPickerParams = [];
$classPickerStmt = $pdo->prepare("
    SELECT id, class_name, class_code
    FROM classes
    WHERE 1 = 1
    " . branch_scope_sql('branch_id', $classPickerParams) . "
    ORDER BY class_name
");
$classPickerStmt->execute($classPickerParams);
$classes = $classPickerStmt->fetchAll();

// Branches and classes are aggregated with GROUP_CONCAT over LEFT JOINs, so a
// student in two branches stays one row. The filters below constrain which
// students appear, not which of their branches/classes are listed.
$sql = "
    SELECT
        s.*,
        u.full_name,
        u.email,
        u.mobile_number,
        lv.name AS level_name,
        pr.name AS programme_name,
        GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ') AS branches,
        GROUP_CONCAT(DISTINCT c.class_name  ORDER BY c.class_name  SEPARATOR ', ') AS classes,
        (SELECT MAX(a.attendance_date) FROM attendance a
          WHERE a.student_id = s.id AND a.status IN ('PRESENT', 'LATE')
            AND a.attendance_date < DATE_ADD(:attend_today, INTERVAL 1 DAY)) AS last_attended
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN student_branches sb ON s.id = sb.student_id
    LEFT JOIN branches b ON sb.branch_id = b.id
    LEFT JOIN student_classes sc ON s.id = sc.student_id
    LEFT JOIN classes c ON sc.class_id = c.id
    LEFT JOIN student_levels sl ON sl.student_id = s.id AND sl.status = 'ACTIVE'
    LEFT JOIN levels lv ON sl.level_id = lv.id
    LEFT JOIN programmes pr ON lv.programme_id = pr.id
    WHERE 1 = 1
";

$params = ['attend_today' => $attendToday];

if ($status !== '') {
    $sql .= " AND s.status = :status ";
    $params['status'] = $status;
}

if ($branchId !== '') {
    $sql .= " AND sb.branch_id = :branch_id ";
    $params['branch_id'] = $branchId;
}

if ($classId !== '') {
    $sql .= " AND sc.class_id = :class_id ";
    $params['class_id'] = $classId;
}

if ($learnerType === 'UNSET') {
    $sql .= " AND s.learner_type IS NULL ";
} elseif ($learnerType !== '') {
    $sql .= " AND s.learner_type = :learner_type ";
    $params['learner_type'] = $learnerType;
}

if ($joinedFrom !== '') {
    $sql .= " AND s.enrollment_date >= :joined_from ";
    $params['joined_from'] = $joinedFrom;
}

if ($joinedTo !== '') {
    $sql .= " AND s.enrollment_date < DATE_ADD(:joined_to, INTERVAL 1 DAY) ";
    $params['joined_to'] = $joinedTo;
}

$sql .= "
    GROUP BY s.id, u.full_name, u.email, u.mobile_number, lv.name, pr.name
    -- Newest first, whether or not a join-date filter is applied.
    ORDER BY s.enrollment_date DESC, u.full_name
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

$activeCount   = 0;
$inactiveCount = 0;
$attendingCount = 0;
$notAttendingCount = 0;
$noLevelCount  = 0;
$unclassedCount = 0;

$report = [];

foreach ($students as $st) {
    $lastAttended = $st['last_attended'] ? substr((string)$st['last_attended'], 0, 10) : null;
    $isAttending  = $lastAttended !== null && $lastAttended >= $attendSince;
    if ($attending === 'active' && !$isAttending || $attending === 'inactive' && $isAttending) {
        continue;
    }
    $isAttending ? $attendingCount++ : $notAttendingCount++;

    if ($st['status'] === 'ACTIVE') {
        $activeCount++;
    } else {
        $inactiveCount++;
    }
    if (empty($st['level_name'])) {
        $noLevelCount++;
    }
    if (empty($st['classes'])) {
        $unclassedCount++;
    }

    $level = trim(implode(' · ', array_filter([$st['programme_name'] ?? '', $st['level_name'] ?? ''])));

    $report[] = [
        'student_code'    => $st['student_code'],
        'full_name'       => $st['full_name'],
        'learner_type'    => learner_type_label($st['learner_type'] ?? null, ''),
        'email'           => $st['email'] ?: '',
        'mobile_number'   => $st['mobile_number'] ?: '',
        'branches'        => $st['branches'] ?: '',
        'classes'         => $st['classes'] ?: '',
        'level'           => $level,
        'enrollment_date' => $st['enrollment_date'] ?: null,
        'status'          => $st['status'],
        'attending'       => $isAttending ? 'Active' : 'Inactive',
        'last_attended'   => $lastAttended,
    ];
}

/* ------------------------------------------------ intake trend (12 mo) --- */

// Sign-ups per month for the last 12 months, independent of the filters above
// except branch — the point of a trend is the shape over time, and a filtered
// range would flatten it to a single bar. Answers "is intake growing?", which
// is the question behind "how many new students do we have?".
$trendSql = "
    SELECT DATE_FORMAT(s.enrollment_date, '%Y-%m') AS ym, COUNT(DISTINCT s.id) AS joined
    FROM students s
    WHERE s.enrollment_date IS NOT NULL
      AND s.enrollment_date >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 11 MONTH)
";
$trendParams = [];
if ($branchId !== '') {
    $trendSql .= " AND EXISTS (SELECT 1 FROM student_branches sb2 WHERE sb2.student_id = s.id AND sb2.branch_id = :branch_id) ";
    $trendParams['branch_id'] = $branchId;
}
$trendSql .= " GROUP BY ym ORDER BY ym ";

$trendStmt = $pdo->prepare($trendSql);
$trendStmt->execute($trendParams);

$trendRaw = [];
foreach ($trendStmt->fetchAll() as $t) {
    $trendRaw[$t['ym']] = (int)$t['joined'];
}

// Months with no sign-ups must still appear, otherwise a gap reads as "no data"
// rather than "nobody joined" — the more important of the two.
$trend = [];
for ($i = 11; $i >= 0; $i--) {
    $key = date('Y-m', strtotime("-$i month", strtotime(date('Y-m-01'))));
    $trend[] = [
        'label' => date('M y', strtotime($key . '-01')),
        'count' => $trendRaw[$key] ?? 0,
    ];
}
$trendPeak = max(1, max(array_column($trend, 'count')));

$thisMonth = $trendRaw[date('Y-m')] ?? 0;
$lastMonth = $trendRaw[date('Y-m', strtotime('-1 month'))] ?? 0;
$momChange = $lastMonth > 0 ? (($thisMonth - $lastMonth) / $lastMonth) * 100 : null;

/* ------------------------------------------------------------- export ---- */

$exportColumns = [
    ['label' => 'Student ID',   'key' => 'student_code',    'type' => 'text', 'width' => 14],
    ['label' => 'Name',         'key' => 'full_name',       'type' => 'text', 'width' => 26],
    ['label' => 'Kid / Adult',  'key' => 'learner_type',    'type' => 'text', 'width' => 12],
    ['label' => 'Enrolled On',  'key' => 'enrollment_date', 'type' => 'datetime', 'width' => 20],
    ['label' => 'Attending (last 30 days)', 'key' => 'attending', 'type' => 'text', 'width' => 14],
    ['label' => 'Last attended', 'key' => 'last_attended',  'type' => 'date', 'width' => 14],
    ['label' => 'Account status', 'key' => 'status',        'type' => 'text', 'width' => 13],
    ['label' => 'Level',        'key' => 'level',           'type' => 'text', 'width' => 24],
    ['label' => 'Branches',     'key' => 'branches',        'type' => 'text', 'width' => 22],
    ['label' => 'Classes',      'key' => 'classes',         'type' => 'text', 'width' => 30],
    ['label' => 'Email',        'key' => 'email',           'type' => 'text', 'width' => 26],
    ['label' => 'Mobile',       'key' => 'mobile_number',   'type' => 'text', 'width' => 16],
];

$branchLabel = 'All Branches';
foreach ($branches as $b) {
    if ((string)$branchId === (string)$b['id']) {
        $branchLabel = $b['branch_name'];
    }
}
$classLabel = 'All Classes';
foreach ($classes as $c) {
    if ((string)$classId === (string)$c['id']) {
        $classLabel = $c['class_name'];
    }
}

$joinedLabel = ($joinedFrom === '' && $joinedTo === '')
    ? 'All dates'
    : (($joinedFrom !== '' ? date('d M Y', strtotime($joinedFrom)) : 'Earliest')
        . ' – ' . ($joinedTo !== '' ? date('d M Y', strtotime($joinedTo)) : 'Today'));

$reportFilters = [
    'Enrolled Between' => $joinedLabel,
    'Status'           => $status !== '' ? $status : 'All',
    'Branch'           => $branchLabel,
    'Class'            => $classLabel,
    'Kids / adults'    => $learnerType === '' ? 'Both' : ($learnerType === 'UNSET' ? 'Not set' : learner_type_label($learnerType)),
    'Attending'        => $attending === '' ? 'All' : ($attending === 'active' ? 'Active (came in the last 30 days)' : 'Inactive (no class in the last 30 days)'),
    'Students'         => number_format(count($report)),
];

if (($_GET['export'] ?? '') === 'excel') {
    report_send_excel('student-report_' . date('Y-m-d'), [
        'title'   => ($joinedFrom !== '' || $joinedTo !== '') ? 'New Student Report' : 'Student Report',
        'filters' => $reportFilters,
        'columns' => $exportColumns,
        'rows'    => $report,
    ]);
}

$isIntakeView = $joinedFrom !== '' || $joinedTo !== '';

/* --------------------------------------------------------- pagination ---- */

// Only the on-screen table is sliced. The Excel export above already ran with
// the full $report (report_send_excel exits), the intake trend is computed from
// its own query, and the print copy takes everything — a PDF that stops at row
// 50 is worse than no PDF. Same shape and page size as the other three reports,
// and the shared partial reads exactly these four variables.
$isPrint     = report_is_print_mode();
$perPage     = 50;
$total       = count($report);
$totalPages  = max(1, (int)ceil($total / $perPage));
$page        = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedReport = $isPrint ? $report : array_slice($report, ($page - 1) * $perPage, $perPage);

$pageTitle = $isIntakeView ? 'New Student Report' : 'Student Report';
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
        <?php echo report_print_head($pageTitle, $reportFilters); ?>

        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3><?php echo $isIntakeView ? 'New Students' : 'Students Matched'; ?></h3>
                <div class="number"><?php echo number_format(count($report)); ?></div>
                <p class="muted-text"><?php echo $isIntakeView ? 'Enrolled in the selected range' : 'Across all selected filters'; ?></p>
            </div>

            <div class="dashboard-card">
                <h3>Attending (last 30 days)</h3>
                <div class="number"><?php echo number_format($attendingCount); ?></div>
                <p class="muted-text"><?php echo number_format($notAttendingCount); ?> haven't come since <?php echo e(date('j M', strtotime($attendSince))); ?> · accounts: <?php echo number_format($activeCount); ?> active, <?php echo number_format($inactiveCount); ?> inactive</p>
            </div>

            <div class="dashboard-card">
                <h3>Joined This Month</h3>
                <div class="number"><?php echo number_format($thisMonth); ?></div>
                <p class="muted-text">
                    <?php if ($momChange === null): ?>
                        No sign-ups last month to compare
                    <?php else: ?>
                        <?php echo $momChange >= 0 ? '▲' : '▼'; ?>
                        <?php echo number_format(abs($momChange), 0); ?>% vs last month (<?php echo number_format($lastMonth); ?>)
                    <?php endif; ?>
                </p>
            </div>

            <div class="dashboard-card<?php echo $unclassedCount > 0 ? ' rep-card-warn' : ''; ?>">
                <h3>Not In A Class</h3>
                <div class="number"><?php echo number_format($unclassedCount); ?></div>
                <p class="muted-text"><?php echo number_format($noLevelCount); ?> with no level set</p>
            </div>
        </div>

        <div class="content-card">
            <h2>Intake — Last 12 Months</h2>
            <p class="muted-text">New students by enrolment month<?php echo $branchId !== '' ? ', ' . e($branchLabel) . ' only' : ', all branches'; ?>. Not affected by the filters below.</p>

            <div class="stu-trend">
                <?php foreach ($trend as $t): ?>
                    <div class="stu-trend-col" title="<?php echo e($t['label'] . ': ' . $t['count'] . ' new'); ?>">
                        <span class="stu-trend-value"><?php echo $t['count']; ?></span>
                        <span class="stu-trend-bar" style="height:<?php echo max(3, (int)round(($t['count'] / $trendPeak) * 100)); ?>%"></span>
                        <span class="stu-trend-label"><?php echo e($t['label']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Students</h2>
                    <p class="muted-text">Set an enrolment date range to turn this into a new-student intake list.</p>
                </div>
                <?php echo report_toolbar(); ?>
            </div>

            <form method="get" class="filter-form">
                <div>
                    <label>Enrolled From</label>
                    <input type="date" name="joined_from" value="<?php echo e($joinedFrom); ?>" class="filter-input">
                </div>

                <div>
                    <label>Enrolled To</label>
                    <input type="date" name="joined_to" value="<?php echo e($joinedTo); ?>" class="filter-input">
                </div>

                <div>
                    <label>Status</label>
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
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
                    <label>Class</label>
                    <select name="class_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Classes</option>
                        <?php foreach ($classes as $class): ?>
                            <option value="<?php echo e($class['id']); ?>" <?php echo (string)$classId === (string)$class['id'] ? 'selected' : ''; ?>>
                                <?php echo e($class['class_name']); ?> (<?php echo e($class['class_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Attending</label>
                    <select name="attending" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="active" <?php echo $attending === 'active' ? 'selected' : ''; ?>>Active (last 30 days)</option>
                        <option value="inactive" <?php echo $attending === 'inactive' ? 'selected' : ''; ?>>Inactive (30+ days)</option>
                    </select>
                </div>

                <div>
                    <label>Kids / adults</label>
                    <select name="learner_type" class="filter-input" onchange="this.form.submit()">
                        <option value="">Both</option>
                        <?php foreach (learner_type_options() as $ltv => $ltl): ?>
                            <option value="<?php echo e($ltv); ?>" <?php echo $learnerType === $ltv ? 'selected' : ''; ?>><?php echo e($ltl); ?>s</option>
                        <?php endforeach; ?>
                        <option value="UNSET" <?php echo $learnerType === 'UNSET' ? 'selected' : ''; ?>>Not set</option>
                    </select>
                </div>

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>

                <div class="self-end">
                    <a class="report-export-btn" href="?new_only=1">New This Month</a>
                </div>

                <?php if ($isIntakeView || $status !== '' || $branchId !== '' || $classId !== '' || $learnerType !== '' || $attending !== ''): ?>
                <div class="self-end">
                    <a class="report-export-btn" href="?">Reset</a>
                </div>
                <?php endif; ?>
            </form>

            <p class="muted-text">
                Total students found: <strong><?php echo number_format(count($report)); ?></strong>
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student Code</th>
                        <th>Name</th>
                        <th>Kid / Adult</th>
                        <th>Enrolled On</th>
                        <th>Level</th>
                        <th>Email</th>
                        <th>Mobile</th>
                        <th>Branches</th>
                        <th>Classes</th>
                        <th>Attending</th>
                        <th>Account</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($report)): ?>
                        <tr>
                            <td data-label="" colspan="11">No students found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($pagedReport as $r): ?>
                        <tr>
                            <td data-label="Student Code"><?php echo e($r['student_code']); ?></td>
                            <td data-label="Name"><?php echo e($r['full_name']); ?></td>
                            <td data-label="Kid / Adult"><?php echo $r['learner_type'] !== '' ? e($r['learner_type']) : '—'; ?></td>
                            <td data-label="Enrolled On" style="white-space:nowrap;"><?php echo $r['enrollment_date'] ? e(format_datetime_smart($r['enrollment_date'])) : '—'; ?></td>
                            <td data-label="Level"><?php echo $r['level'] !== '' ? e($r['level']) : '—'; ?></td>
                            <td data-label="Email"><?php echo $r['email'] !== '' ? e($r['email']) : '—'; ?></td>
                            <td data-label="Mobile"><?php echo $r['mobile_number'] !== '' ? e($r['mobile_number']) : '—'; ?></td>
                            <td data-label="Branches"><?php echo $r['branches'] !== '' ? e($r['branches']) : '—'; ?></td>
                            <td data-label="Classes"><?php echo $r['classes'] !== '' ? e($r['classes']) : '—'; ?></td>
                            <td data-label="Attending" style="white-space:nowrap;">
                                <span class="badge <?php echo $r['attending'] === 'Active' ? 'badge-active' : 'badge-inactive'; ?>"><?php echo e($r['attending']); ?></span>
                                <div class="muted-text" style="font-size:11.5px;margin-top:2px;"><?php echo $r['last_attended'] ? 'Last ' . e(date('j M Y', strtotime($r['last_attended']))) : 'Never attended'; ?></div>
                            </td>
                            <td data-label="Account">
                                <span class="badge <?php echo $r['status'] === 'ACTIVE' ? 'badge-active' : 'badge-inactive'; ?>">
                                    <?php echo e($r['status']); ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<style>
.stu-trend {
    display: flex;
    align-items: flex-end;
    gap: 6px;
    height: 160px;
    margin-top: 16px;
    padding-bottom: 4px;
}
.stu-trend-col {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-end;
    height: 100%;
    min-width: 0;
}
.stu-trend-value { font-size: 12px; font-weight: 700; color: var(--text-body); margin-bottom: 4px; }
.stu-trend-bar {
    display: block;
    width: 100%;
    max-width: 46px;
    background: linear-gradient(180deg, var(--primary-light) 0%, var(--primary) 100%);
    border-radius: 4px 4px 0 0;
    min-height: 3px;
}
.stu-trend-label {
    font-size: 11px;
    color: var(--text-muted);
    margin-top: 6px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 100%;
}
</style>

<?php echo report_print_script(); ?>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
