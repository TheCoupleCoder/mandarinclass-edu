<?php
$pageTitle = 'Payment Proofs';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_payment_proofs_table($pdo);
ensure_package_billing_columns($pdo); // DDL — package invoice columns

$statusFilter = strtoupper(trim($_GET['status'] ?? 'PENDING'));
if (!in_array($statusFilter, ['PENDING', 'APPROVED', 'REJECTED', ''])) {
    $statusFilter = 'PENDING';
}

// Counts per status for the tab badges.
$countsStmt = $pdo->query("
    SELECT status, COUNT(*) AS cnt
    FROM payment_proofs
    GROUP BY status
");
$counts = ['PENDING' => 0, 'APPROVED' => 0, 'REJECTED' => 0];
foreach ($countsStmt->fetchAll() as $row) {
    $counts[$row['status']] = (int)$row['cnt'];
}

$sql = "
    SELECT
        pp.id,
        pp.student_class_payment_id,
        pp.filename,
        pp.original_name,
        pp.amount,
        pp.notes,
        pp.status,
        pp.admin_notes,
        pp.uploaded_at,
        pp.reviewed_at,
        u.full_name  AS student_name,
        s.student_code,
        scp.package_id,
        scp.item_label,
        " . billing_item_columns() . ",
        scp.amount_due,
        scp.amount_paid,
        scp.payment_status AS billing_status
    FROM payment_proofs pp
    INNER JOIN students s              ON pp.student_id               = s.id
    INNER JOIN users u                 ON s.user_id                   = u.id
    INNER JOIN student_class_payments scp ON pp.student_class_payment_id = scp.id
    " . billing_item_joins() . "
    WHERE 1 = 1
";
$params = [];

// Branch admin: payment proofs from their own branch's students only.
$sql .= branch_scope_student_sql('pp.student_id', $params);

if ($statusFilter !== '') {
    $sql .= " AND pp.status = :status ";
    $params['status'] = $statusFilter;
}

$sql .= " ORDER BY pp.uploaded_at " . ($statusFilter === 'PENDING' ? 'ASC' : 'DESC');

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$proofs = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
                ['label' => 'Payment Proofs'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Payment Proofs</h1>
        </div>
    </div>

    <div class="page-content">

        <!-- Tab bar -->
        <div style="display:flex;gap:4px;margin-bottom:20px;border-bottom:2px solid var(--border);">
            <?php foreach (['PENDING' => 'Pending', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected'] as $val => $label): ?>
                <?php $isActive = $statusFilter === $val; ?>
                <a href="?status=<?php echo $val; ?>"
                   style="padding:10px 20px;font-weight:600;font-size:14px;border-bottom:2px solid <?php echo $isActive ? 'var(--primary)' : 'transparent'; ?>;margin-bottom:-2px;color:<?php echo $isActive ? 'var(--primary)' : 'var(--text-muted)'; ?>;text-decoration:none;display:flex;align-items:center;gap:8px;">
                    <?php echo $label; ?>
                    <?php if ($counts[$val] > 0): ?>
                        <span style="background:<?php echo $val === 'PENDING' ? 'var(--danger)' : 'var(--border)'; ?>;color:<?php echo $val === 'PENDING' ? '#fff' : 'var(--text-muted)'; ?>;border-radius:10px;padding:1px 8px;font-size:11px;font-weight:700;">
                            <?php echo $counts[$val]; ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="content-card">
            <div class="page-title-row" style="margin-bottom:20px;">
                <div>
                    <h2 style="margin:0 0 2px;"><?php echo ucfirst(strtolower($statusFilter ?: 'All')); ?> Submissions</h2>
                    <p class="muted-text" style="margin:0;"><?php echo count($proofs); ?> record<?php echo count($proofs) === 1 ? '' : 's'; ?></p>
                </div>
            </div>

            <?php if (empty($proofs)): ?>
                <p style="text-align:center;color:var(--text-muted);padding:40px 0;">
                    No <?php echo strtolower($statusFilter ?: ''); ?> submissions.
                </p>
            <?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Submitted</th>
                        <th>Student</th>
                        <th>Billed Item</th>
                        <th>Amount Claimed</th>
                        <th>Billing Status</th>
                        <th>File</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($proofs as $p): ?>
                        <tr>
                            <td data-label="Submitted" style="white-space:nowrap;font-size:13px;">
                                <?php echo e(date('j M Y', strtotime($p['uploaded_at']))); ?><br>
                                <small style="color:var(--text-muted);"><?php echo e(date('g:ia', strtotime($p['uploaded_at']))); ?></small>
                            </td>
                            <td data-label="Student">
                                <span style="font-weight:600;"><?php echo e($p['student_name']); ?></span><br>
                                <small style="color:var(--text-muted);"><?php echo e($p['student_code']); ?></small>
                            </td>
                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($p)); ?><br>
                                <small style="color:var(--text-muted);"><?php echo e($p['branch_name']); ?></small>
                            </td>
                            <td data-label="Amount Claimed" style="font-weight:700;">
                                RM<?php echo number_format((float)$p['amount'], 2); ?>
                                <?php
                                $balance = (float)$p['amount_due'] - (float)$p['amount_paid'];
                                if (abs($p['amount'] - $balance) > 0.005):
                                ?>
                                    <br><small style="color:var(--text-muted);font-weight:400;">Balance: RM<?php echo number_format($balance, 2); ?></small>
                                <?php endif; ?>
                            </td>
                            <td data-label="Billing Status">
                                <?php
                                $bsMap = [
                                    'UNPAID'  => 'pill-danger',
                                    'PARTIAL' => 'pill-warning',
                                    'PAID'    => 'pill-success',
                                    'WAIVED'  => 'pill-neutral',
                                ];
                                $bsCls = $bsMap[$p['billing_status']] ?? 'pill-neutral';
                                echo '<span class="pill ' . $bsCls . '">' . ucfirst(strtolower($p['billing_status'])) . '</span>';
                                ?>
                            </td>
                            <td data-label="File" style="font-size:13px;">
                                <a href="<?php echo e(payment_proof_url($p['filename'])); ?>" target="_blank">
                                    <?php echo e($p['original_name']); ?>
                                </a>
                            </td>
                            <td data-label="" class="no-wrap">
                                <?php if ($p['status'] === 'PENDING'): ?>
                                    <a href="proof-review.php?id=<?php echo e($p['id']); ?>" class="primary-btn" style="font-size:13px;padding:6px 14px;">Review</a>
                                <?php else: ?>
                                    <a href="proof-review.php?id=<?php echo e($p['id']); ?>">View</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
