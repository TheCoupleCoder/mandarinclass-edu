<?php
$pageTitle = 'Billing Report';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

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
        scp.*,
        s.student_code,
        u.full_name AS student_name,
        c.class_code,
        c.class_name,
        b.branch_name
    FROM student_class_payments scp
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    INNER JOIN classes c ON scp.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE scp.billing_period_start <= :end_date
      AND scp.billing_period_end >= :start_date
";

$params = [
    'start_date' => $startDate,
    'end_date' => $endDate
];

if ($status !== '') {
    $sql .= " AND scp.payment_status = :status ";
    $params['status'] = $status;
}

if ($branchId !== '') {
    $sql .= " AND b.id = :branch_id ";
    $params['branch_id'] = $branchId;
}

$sql .= " ORDER BY scp.billing_period_start DESC, b.branch_name, u.full_name ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

$totalDue = 0;
$totalPaid = 0;

foreach ($records as $record) {
    $totalDue += (float)$record['amount_due'];
    $totalPaid += (float)$record['amount_paid'];
}

$totalBalance = $totalDue - $totalPaid;

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Billing Report</h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Due</h3>
                <div class="number">RM<?php echo number_format($totalDue, 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Paid</h3>
                <div class="number">RM<?php echo number_format($totalPaid, 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Balance</h3>
                <div class="number">RM<?php echo number_format($totalBalance, 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Records</h3>
                <div class="number"><?php echo count($records); ?></div>
            </div>
        </div>

        <div class="content-card">
            <h2>Billing Records</h2>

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
                        <?php foreach (['UNPAID', 'PARTIAL', 'PAID', 'WAIVED'] as $option): ?>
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

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Class</th>
                        <th>Branch</th>
                        <th>Period</th>
                        <th>Due</th>
                        <th>Paid</th>
                        <th>Balance</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($records)): ?>
                        <tr>
                            <td data-label="" colspan="8">No billing records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($records as $record): ?>
                        <?php $balance = (float)$record['amount_due'] - (float)$record['amount_paid']; ?>
                        <tr>
                            <td data-label="Student">
                                <?php echo e($record['student_name']); ?><br>
                                <small><?php echo e($record['student_code']); ?></small>
                            </td>
                            <td data-label="Class">
                                <?php echo e($record['class_name']); ?><br>
                                <small><?php echo e($record['class_code']); ?></small>
                            </td>
                            <td data-label="Branch"><?php echo e($record['branch_name']); ?></td>
                            <td data-label="Period">
                                <?php echo e($record['billing_period_start']); ?>
                                to
                                <?php echo e($record['billing_period_end']); ?>
                            </td>
                            <td data-label="Due">RM<?php echo number_format((float)$record['amount_due'], 2); ?></td>
                            <td data-label="Paid">RM<?php echo number_format((float)$record['amount_paid'], 2); ?></td>
                            <td data-label="Balance">RM<?php echo number_format($balance, 2); ?></td>
                            <td data-label="Status"><?php echo e($record['payment_status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>