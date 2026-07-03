<?php
$pageTitle = 'Payment History';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_STUDENT) {
    redirect('index.php');
}
require_feature('portal_student');
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_package_billing_columns($pdo); // DDL — package invoice columns

$studentStmt = $pdo->prepare("SELECT id FROM students WHERE user_id = :user_id LIMIT 1");
$studentStmt->execute(['user_id' => $_SESSION['user_id']]);
$student = $studentStmt->fetch();

if (!$student) {
    render_error_page('Student profile not found.', 404);
}
$studentId = $student['id'];

$statuses   = ['UNPAID', 'PARTIAL', 'PAID', 'WAIVED'];
$statusFilt = strtoupper(trim($_GET['status'] ?? ''));

// Summary across all of the student's billing records.
$summaryStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(amount_due), 0)  AS total_due,
        COALESCE(SUM(amount_paid), 0) AS total_paid,
        COALESCE(SUM(CASE WHEN payment_status IN ('UNPAID','PARTIAL')
                          THEN amount_due - amount_paid ELSE 0 END), 0) AS outstanding
    FROM student_class_payments
    WHERE student_id = :student_id
");
$summaryStmt->execute(['student_id' => $studentId]);
$summary = $summaryStmt->fetch();

$sql = "
    SELECT
        scp.id,
        scp.billing_period_start,
        scp.billing_period_end,
        scp.fee_type,
        scp.amount_due,
        scp.amount_paid,
        scp.payment_status,
        scp.due_date,
        scp.package_id,
        scp.item_label,
        " . billing_item_columns() . "
    FROM student_class_payments scp
    " . billing_item_joins() . "
    WHERE scp.student_id = :student_id
";
$params = ['student_id' => $studentId];

if (in_array($statusFilt, $statuses, true)) {
    $sql .= " AND scp.payment_status = :status ";
    $params['status'] = $statusFilt;
}

$sql .= " ORDER BY scp.due_date DESC, scp.billing_period_start DESC, scp.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payments = $stmt->fetchAll();

function payment_status_pill(string $status): string
{
    switch ($status) {
        case 'PAID':    return 'pill pill-success';
        case 'PARTIAL': return 'pill pill-warning';
        case 'WAIVED':  return 'pill';
        default:        return 'pill pill-danger'; // UNPAID
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Payment History</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Student'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Billed</h3>
                <div class="number">RM<?php echo number_format((float)$summary['total_due'], 2); ?></div>
            </div>
            <div class="dashboard-card">
                <h3>Total Paid</h3>
                <div class="number">RM<?php echo number_format((float)$summary['total_paid'], 2); ?></div>
            </div>
            <div class="dashboard-card">
                <h3>Outstanding</h3>
                <div class="number">RM<?php echo number_format((float)$summary['outstanding'], 2); ?></div>
            </div>
        </div>

        <div class="content-card">
            <div class="filter-form">
                <div>
                    <h2>Billing Records</h2>
                    <p class="muted-text">Your invoices and their payment status.</p>
                </div>
                <form method="get">
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All statuses</option>
                        <?php foreach ($statuses as $st): ?>
                            <option value="<?php echo $st; ?>" <?php echo $statusFilt === $st ? 'selected' : ''; ?>>
                                <?php echo ucfirst(strtolower($st)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="btn-dark">Filter</button></noscript>
                </form>
            </div>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Billed Item</th>
                        <th>Period</th>
                        <th>Due Date</th>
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
                            <td data-label="" colspan="8">No billing records found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($payments as $p): ?>
                        <?php $balance = (float)$p['amount_due'] - (float)$p['amount_paid']; ?>
                        <tr>
                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($p)); ?><br>
                                <small><?php echo !empty($p['package_id']) ? '' : e($p['class_code']) . ' · '; ?><?php echo e($p['branch_name']); ?></small>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e($p['billing_period_start']); ?><br>→ <?php echo e($p['billing_period_end']); ?>
                            </td>
                            <td data-label="Due Date"><?php echo e($p['due_date'] ?: '—'); ?></td>
                            <td data-label="Due">RM<?php echo number_format((float)$p['amount_due'], 2); ?></td>
                            <td data-label="Paid">RM<?php echo number_format((float)$p['amount_paid'], 2); ?></td>
                            <td data-label="Balance">RM<?php echo number_format($balance, 2); ?></td>
                            <td data-label="Status">
                                <span class="<?php echo payment_status_pill($p['payment_status']); ?>">
                                    <?php echo e($p['payment_status']); ?>
                                </span>
                            </td>
                            <td data-label="" class="no-wrap">
                                <a href="view.php?id=<?php echo e($p['id']); ?>">View</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
