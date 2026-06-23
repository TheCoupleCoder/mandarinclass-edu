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

ensure_enrollment_history_table($pdo);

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
        EXISTS (
            SELECT 1 FROM student_enrollment_history h
            WHERE h.student_id = a.student_id
              AND h.class_id   = a.class_id
              AND a.attendance_date >= h.start_date
              AND (h.end_date IS NULL OR a.attendance_date <= h.end_date)
        ) AS enrolled_on_date
    FROM attendance a
    INNER JOIN students s ON a.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON a.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON a.class_session_id = cs.id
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
            SELECT 1 FROM student_enrollment_history h2
            WHERE h2.student_id = a.student_id
              AND h2.class_id   = a.class_id
              AND a.attendance_date >= h2.start_date
              AND (h2.end_date IS NULL OR a.attendance_date <= h2.end_date)
        )
    ";
}

$sql .= " ORDER BY a.attendance_date DESC, b.branch_name, c.class_name, u.full_name ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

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
                <h3>Outside Enrollment</h3>
                <div class="number" style="<?php echo $flaggedCount > 0 ? 'color:#92400e;' : ''; ?>"><?php echo $flaggedCount; ?></div>
            </div>
        </div>

        <?php if ($flaggedCount > 0): ?>
        <div class="alert-warning" style="margin-top:20px;">
            <strong><?php echo $flaggedCount; ?></strong> attendance record<?php echo $flaggedCount !== 1 ? 's' : ''; ?>
            fall outside the student's enrolled period for that class — i.e. attendance was taken when the student was not actually enrolled.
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
                    <select name="status" class="filter-input">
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
                    <select name="branch_id" class="filter-input">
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
                        <th>Status</th>
                        <th>Enrollment</th>
                        <th>Remarks</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td data-label="" colspan="8">No attendance records found.</td>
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
                            <td data-label="Status"><?php echo e($record['status']); ?></td>
                            <td data-label="Enrollment">
                                <?php if ($outside): ?>
                                    <span class="pill pill-warning">⚠ Outside</span>
                                <?php else: ?>
                                    <span class="pill pill-success">In period</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Remarks"><?php echo e($record['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>