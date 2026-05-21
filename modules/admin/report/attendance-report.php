<?php
$pageTitle = 'Attendance Report';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-t');
$status = $_GET['status'] ?? '';
$branchId = $_GET['branch_id'] ?? '';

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
        cs.end_time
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

foreach ($records as $record) {
    if (isset($counts[$record['status']])) {
        $counts[$record['status']]++;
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
        </div>

        <div class="content-card">
            <h2>Attendance Records</h2>

            <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:20px;">
                <div>
                    <label>Start Date</label>
                    <input type="date" name="start_date" value="<?php echo e($startDate); ?>" style="padding:10px;">
                </div>

                <div>
                    <label>End Date</label>
                    <input type="date" name="end_date" value="<?php echo e($endDate); ?>" style="padding:10px;">
                </div>

                <div>
                    <label>Status</label>
                    <select name="status" style="padding:10px;">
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
                    <select name="branch_id" style="padding:10px;">
                        <option value="">All Branches</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="align-self:end;">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr>
                        <th style="padding:12px;text-align:left;">Date</th>
                        <th style="padding:12px;text-align:left;">Student</th>
                        <th style="padding:12px;text-align:left;">Class</th>
                        <th style="padding:12px;text-align:left;">Branch</th>
                        <th style="padding:12px;text-align:left;">Session</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Remarks</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="7" style="padding:14px;">No attendance records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($record['attendance_date']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($record['student_name']); ?><br>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
                            <td style="padding:12px;">
                                <?php echo e($record['class_name']); ?><br>
                                <small><?php echo e($record['class_code']); ?></small>
                            </td>
                            <td style="padding:12px;"><?php echo e($record['branch_name']); ?></td>
                            <td style="padding:12px;">
                                <?php echo e($record['day_of_week']); ?>
                                <?php echo e(substr($record['start_time'], 0, 5)); ?>
                                -
                                <?php echo e(substr($record['end_time'], 0, 5)); ?>
                            </td>
                            <td style="padding:12px;"><?php echo e($record['status']); ?></td>
                            <td style="padding:12px;"><?php echo e($record['remarks']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>