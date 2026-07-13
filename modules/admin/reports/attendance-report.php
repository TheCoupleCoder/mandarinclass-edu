<?php
$pageTitle = 'Attendance Report';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_class_session_bookings_table($pdo);
ensure_attendance_flex_columns($pdo);

$startDate   = $_GET['start_date'] ?? date('Y-m-01');
$endDate     = $_GET['end_date'] ?? date('Y-m-t');
$status      = $_GET['status'] ?? '';
$branchId    = $_GET['branch_id'] ?? '';
$onlyFlagged = isset($_GET['only_flagged']) && $_GET['only_flagged'] === '1';

$branches = $pdo->query("
    SELECT id, branch_name, branch_code
    FROM branches
    ORDER BY branch_name
")->fetchAll();

$sql = "
    SELECT 
        a.*,
        s.student_code,
        s.status AS student_status,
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

$sql .= " ORDER BY a.attendance_date DESC, b.branch_name, c.class_name, u.full_name ";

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

foreach ($records as $record) {
    if (isset($counts[$record['status']])) {
        $counts[$record['status']]++;
    }
    if ((int)$record['enrolled_on_date'] === 0) {
        $flaggedCount++;
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Attendance Report</h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Present</h3>
                <div class="number"><?php echo $counts['PRESENT']; ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Absent</h3>
                <div class="number"><?php echo $counts['ABSENT']; ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Late</h3>
                <div class="number"><?php echo $counts['LATE']; ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Records</h3>
                <div class="number"><?php echo count($records); ?></div>
            </div>

            <div class="dashboard-card" style="<?php echo $flaggedCount > 0 ? 'border-color:#fbbf24;background:#fffbeb;' : ''; ?>">
                <h3>No Booking Found</h3>
                <div class="number" style="<?php echo $flaggedCount > 0 ? 'color:#92400e;' : ''; ?>"><?php echo $flaggedCount; ?></div>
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

        <div class="content-card">
            <h2>Attendance Records</h2>

            <form method="get" class="filter-form">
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
                        <option value="">All Branches</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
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

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Student</th>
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
                            <td data-label="" colspan="10">No attendance records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <?php $outside = (int)$record['enrolled_on_date'] === 0; ?>
                        <tr <?php echo $outside ? 'style="background:#fffbeb;"' : ''; ?>>
                            <td data-label="Date"><?php echo e($record['attendance_date']); ?></td>
                            <td data-label="Student">
                                <?php echo e($record['student_name']); ?><br>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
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
        </div>

        <div class="content-card" id="missing-attendance">
            <h2>Unmarked / Missing Attendance</h2>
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
                        <?php foreach ($missingAttendance as $m): ?>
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
                <p class="muted-text" style="margin-top:14px;">
                    <?php echo $missingCount; ?> missing record<?php echo $missingCount !== 1 ? 's' : ''; ?>.
                </p>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>