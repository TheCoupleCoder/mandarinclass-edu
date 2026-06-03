<?php
$pageTitle = 'Billing Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? '';

$summaryStmt = $pdo->query("
    SELECT
        COUNT(*) AS total_records,
        COALESCE(SUM(amount_due), 0) AS total_due,
        COALESCE(SUM(amount_paid), 0) AS total_paid,
        COALESCE(SUM(amount_due - amount_paid), 0) AS total_balance
    FROM student_class_payments
");

$summary = $summaryStmt->fetch();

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
    WHERE 1 = 1
";

$params = [];

if ($search !== '') {
    $sql .= "
        AND (
            u.full_name LIKE :search
            OR s.student_code LIKE :search
            OR c.class_name LIKE :search
            OR c.class_code LIKE :search
            OR b.branch_name LIKE :search
        )
    ";
    $params['search'] = '%' . $search . '%';
}

if ($status !== '') {
    $sql .= " AND scp.payment_status = :status ";
    $params['status'] = $status;
}

$sql .= " ORDER BY scp.billing_period_start DESC, u.full_name ASC ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payments = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Billing Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Records</h3>
                <div class="number"><?php echo e($summary['total_records']); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Due</h3>
                <div class="number">RM<?php echo number_format((float)$summary['total_due'], 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Paid</h3>
                <div class="number">RM<?php echo number_format((float)$summary['total_paid'], 2); ?></div>
            </div>

            <div class="dashboard-card">
                <h3>Total Balance</h3>
                <div class="number">RM<?php echo number_format((float)$summary['total_balance'], 2); ?></div>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Class Payments</h2>
                    <p class="muted-text">Generate, edit, waive, and track student class payment records.</p>
                </div>

                <div>
                    <a href="generate.php" class="primary-btn">+ Generate Billing</a>
                    <a href="transactions.php" class="action-btn ml-8" style="background:var(--sidebar-bg);">Transactions</a>
                </div>
            </div>

            <form method="get" class="filter-form">
                <input
                    type="text"
                    name="search"
                    placeholder="Search student, class, branch..."
                    value="<?php echo e($search); ?>"
                    class="filter-input" style="width:300px;"
                >

                <select name="status" class="filter-input">
                    <option value="">All Status</option>
                    <?php foreach (['UNPAID', 'PARTIAL', 'PAID', 'WAIVED'] as $option): ?>
                        <option value="<?php echo $option; ?>" <?php echo $status === $option ? 'selected' : ''; ?>>
                            <?php echo $option; ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <button type="submit" class="btn-dark">
                    Filter
                </button>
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
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($payments)): ?>
                        <tr>
                            <td colspan="9">No billing records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($payments as $payment): ?>
                        <?php
                        $balance = (float)$payment['amount_due'] - (float)$payment['amount_paid'];
                        ?>
                        <tr>
                            <td>
                                <?php echo e($payment['student_name']); ?><br>
                                <small><?php echo e($payment['student_code']); ?></small>
                            </td>
                            <td>
                                <?php echo e($payment['class_name']); ?><br>
                                <small><?php echo e($payment['class_code']); ?></small>
                            </td>
                            <td><?php echo e($payment['branch_name']); ?></td>
                            <td>
                                <?php echo e($payment['billing_period_start']); ?>
                                to
                                <?php echo e($payment['billing_period_end']); ?>
                                <br>
                                <small><?php echo e($payment['fee_type']); ?></small>
                            </td>
                            <td>RM<?php echo number_format((float)$payment['amount_due'], 2); ?></td>
                            <td>RM<?php echo number_format((float)$payment['amount_paid'], 2); ?></td>
                            <td>RM<?php echo number_format($balance, 2); ?></td>
                            <td><?php echo e($payment['payment_status']); ?></td>
                            <td class="no-wrap">
                                <a href="view.php?id=<?php echo e($payment['id']); ?>">View</a>
                                |
                                <a href="edit.php?id=<?php echo e($payment['id']); ?>">Edit</a>
                                |
                                <a href="record-payment.php?id=<?php echo e($payment['id']); ?>">Record</a>
                                |
                                <a href="waive.php?id=<?php echo e($payment['id']); ?>"
                                   onclick="return confirm('Waive this payment?');">
                                    Waive
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>