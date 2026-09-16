<?php
$pageTitle = 'Billing Management';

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
ensure_package_billing_columns($pdo); // DDL — package invoice columns on student_class_payments
ensure_deposits_schema($pdo);         // DDL — student_deposits
$proofCountParams = [];
$proofCountStmt = $pdo->prepare("
    SELECT COUNT(*) FROM payment_proofs pp
    INNER JOIN student_class_payments pscp ON pscp.id = pp.student_class_payment_id
    WHERE pp.status = 'PENDING'
    " . branch_scope_student_sql('pscp.student_id', $proofCountParams) . "
");
$proofCountStmt->execute($proofCountParams);
$pendingProofs = (int)$proofCountStmt->fetchColumn();

// Deposits currently held (not yet returned) — surfaced as a stat card plus
// the entry point into return-deposit.php.
$depositParams = [];
$depositStmt = $pdo->prepare("
    SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total
    FROM student_deposits
    WHERE status = 'HELD'
    " . branch_scope_student_sql('student_id', $depositParams) . "
");
$depositStmt->execute($depositParams);
$depositAgg    = $depositStmt->fetch();
$depositsHeld  = (int)$depositAgg['n'];
$depositsTotal = (float)$depositAgg['total'];

// Un-billed credit debt: negative credits (classes attended beyond paid credits)
// not yet turned into an invoice. Distinct from invoiced "Outstanding" below; we
// surface it as a cross-link so admins can act on it (Bill Packages). Reuses the
// same per-student valuation as the Student Credits page.
$showCreditDebt     = is_feature_enabled('module_packages');
$creditDebtStudents = 0;
$creditDebtOwed     = 0.0;
$creditDebtUnpriced = 0;
if ($showCreditDebt) {
    ensure_packages_schema($pdo); // DDL — idempotent; tables may not exist on a fresh DB
    ensure_credits_schema($pdo);
    foreach (credit_owed_by_student($pdo) as $o) {
        if ($o['credits'] > 0) {
            $creditDebtStudents++;
            $creditDebtOwed     += $o['owed'];
            $creditDebtUnpriced += $o['unpriced'];
        }
    }
}

// ── Filters ──────────────────────────────────────────────────────────────────
$search  = trim($_GET['search']   ?? '');
$status  = strtoupper(trim($_GET['status'] ?? ''));   // UNPAID|PARTIAL|PAID|WAIVED|OVERDUE
$period  = trim($_GET['period']   ?? '');              // YYYY-MM
$classId = (int)($_GET['class_id'] ?? 0);

$today = date('Y-m-d');

// ── Class list for filter dropdown ───────────────────────────────────────────
$classListParams = [];
$classListStmt = $pdo->prepare("
    SELECT c.id, c.class_name, c.class_code, b.branch_name
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE 1 = 1
    " . branch_scope_sql('c.branch_id', $classListParams) . "
    ORDER BY b.branch_name, c.class_name
");
$classListStmt->execute($classListParams);
$classList = $classListStmt->fetchAll();

// ── Shared FROM/JOIN/WHERE, reused by the aggregate summary and the page query ─
// student_deposits is 1:1 with a payment line (uniq_sd_payment), so this LEFT
// JOIN can't fan out rows or skew the aggregate SUMs below.
$fromSql = "
    FROM student_class_payments scp
    INNER JOIN students s   ON scp.student_id = s.id
    INNER JOIN users u      ON s.user_id      = u.id
    " . billing_item_joins() . "
    LEFT JOIN student_deposits sd ON sd.student_class_payment_id = scp.id
    WHERE 1 = 1
";

$params = [];

// Branch admin: invoices for students based at their own branch. Scoped on the
// STUDENT, not the class — a package invoice has no class (packages are global),
// so the student is what places the invoice at a branch.
$fromSql .= branch_scope_student_sql('scp.student_id', $params);

if ($search !== '') {
    $fromSql .= " AND (u.full_name LIKE :s1 OR s.student_code LIKE :s2
                   OR c.class_name LIKE :s3 OR c.class_code LIKE :s4
                   OR pk.label LIKE :s5 OR lv.name LIKE :s6
                   OR b.branch_name LIKE :s7) ";
    // Distinct placeholders — :search can't be reused with EMULATE_PREPARES=false.
    $like = '%' . $search . '%';
    $params['s1'] = $like; $params['s2'] = $like; $params['s3'] = $like;
    $params['s4'] = $like; $params['s5'] = $like; $params['s6'] = $like;
    $params['s7'] = $like;
}

if ($status === 'OVERDUE') {
    // Distinct placeholder name from the aggregate query's own :agg_today below —
    // the same $today value appears twice in one prepared statement, and named
    // placeholders can't repeat with EMULATE_PREPARES=false.
    $fromSql .= " AND scp.due_date < :where_today AND scp.payment_status IN ('UNPAID','PARTIAL') ";
    $params['where_today'] = $today;
} elseif ($status === 'OUTSTANDING') {
    $fromSql .= " AND scp.payment_status IN ('UNPAID','PARTIAL') ";
} elseif ($status !== '') {
    $fromSql .= " AND scp.payment_status = :status ";
    $params['status'] = $status;
}

if ($period !== '') {
    $fromSql .= " AND scp.billing_period_start LIKE :period ";
    $params['period'] = $period . '%';
}

if ($classId > 0) {
    $fromSql .= " AND scp.class_id = :class_id ";
    $params['class_id'] = $classId;
}

$hasFilter = ($search !== '' || $status !== '' || $period !== '' || $classId > 0);

// ── Filtered summary — one aggregate query over the full filtered set, not a
//    PHP loop over (now paginated) rows. Math mirrors the old loop exactly.
$aggStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS n,
        COALESCE(SUM(scp.amount_due), 0)  AS total_due,
        COALESCE(SUM(scp.amount_paid), 0) AS total_paid,
        COALESCE(SUM(CASE WHEN scp.payment_status IN ('UNPAID','PARTIAL')
                           THEN scp.amount_due - scp.amount_paid ELSE 0 END), 0) AS total_outstanding,
        COALESCE(SUM(CASE WHEN scp.payment_status IN ('UNPAID','PARTIAL')
                           AND scp.due_date IS NOT NULL
                           AND scp.due_date < :agg_today
                           THEN 1 ELSE 0 END), 0) AS overdue_count
    {$fromSql}
");
$aggStmt->execute(array_merge($params, ['agg_today' => $today]));
$agg = $aggStmt->fetch();

$totalRecords     = (int)$agg['n'];
$totalDue         = (float)$agg['total_due'];
$totalPaid        = (float)$agg['total_paid'];
$totalOutstanding = (float)$agg['total_outstanding'];
$overdueCount     = (int)$agg['overdue_count'];

// ── Page of records ─────────────────────────────────────────────────────────
$perPage    = 25;
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$page       = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset     = ($page - 1) * $perPage;
$total      = $totalRecords; // alias — includes/partials/pagination.php's contract

$listStmt = $pdo->prepare("
    SELECT
        scp.id,
        scp.student_id,
        scp.class_id,
        scp.billing_period_start,
        scp.billing_period_end,
        scp.fee_type,
        scp.amount_due,
        scp.amount_paid,
        scp.payment_status,
        scp.due_date,
        scp.package_id,
        scp.item_label,
        s.student_code,
        u.full_name AS student_name,
        sd.status AS deposit_status,
        sd.returned_amount AS deposit_returned_amount,
        sd.returned_at AS deposit_returned_at,
        " . billing_item_columns() . "
    {$fromSql}
    ORDER BY scp.billing_period_start DESC, u.full_name ASC
    LIMIT {$perPage} OFFSET {$offset}
");
$listStmt->execute($params);
$payments = $listStmt->fetchAll();

// Top unpaid/partial invoices, biggest balance owed first — independent of the
// table filters above, so it always reflects who actually owes the most.
$topUnpaidLimit = 8;
$topUnpaidParams = [];
$topUnpaidStmt = $pdo->prepare("
    SELECT
        scp.id,
        (scp.amount_due - scp.amount_paid) AS balance,
        scp.payment_status,
        scp.due_date,
        s.student_code,
        u.full_name AS student_name,
        " . billing_item_columns() . "
    FROM student_class_payments scp
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u    ON s.user_id      = u.id
    " . billing_item_joins() . "
    WHERE scp.payment_status IN ('UNPAID', 'PARTIAL')
    " . branch_scope_student_sql('scp.student_id', $topUnpaidParams) . "
    ORDER BY balance DESC, scp.due_date IS NULL, scp.due_date ASC
    LIMIT {$topUnpaidLimit}
");
$topUnpaidStmt->execute($topUnpaidParams);
$topUnpaid = $topUnpaidStmt->fetchAll();

// friendly_period() and status_pill() now live in includes/functions.php,
// shared with the student dashboard/payments pages.

$isSuperAdmin = current_user_role() === ROLE_SUPER_ADMIN;

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Billing Management</h1>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <?php if ($showCreditDebt && $creditDebtStudents > 0): ?>
        <div class="content-card" style="border-left:6px solid var(--danger);background:#fff5f5;">
            <h2 style="color:var(--danger);margin-top:0;">⚠ Un-billed class credits</h2>
            <p style="margin:0 0 10px;">
                <strong><?php echo $creditDebtStudents; ?></strong> student<?php echo $creditDebtStudents === 1 ? '' : 's'; ?>
                owe<?php echo $creditDebtStudents === 1 ? 's' : ''; ?> approximately
                <strong style="color:var(--danger);">≈ RM<?php echo number_format($creditDebtOwed, 2); ?></strong>
                for classes attended beyond their paid credits, not yet invoiced.
                <span class="muted-text">This is separate from invoiced Outstanding below.</span>
                <?php if ($creditDebtUnpriced > 0): ?>
                    <span class="muted-text">(<?php echo $creditDebtUnpriced; ?> credit<?php echo $creditDebtUnpriced === 1 ? '' : 's'; ?> at a level with no active package price are excluded.)</span>
                <?php endif; ?>
            </p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="<?php echo BASE_URL; ?>/modules/admin/packages/credits.php" class="btn-dark">Review credits</a>
                <?php if (can('create', 'module_billing')): ?>
                <a href="sell-package.php" class="primary-btn">Record Package Sale</a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Summary cards (filtered) -->
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3><?php echo $hasFilter ? 'Records shown' : 'Total records'; ?></h3>
                <div class="number"><?php echo $totalRecords; ?></div>
                <?php if ($hasFilter): ?>
                    <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">filtered</div>
                <?php endif; ?>
            </div>
            <div class="dashboard-card">
                <h3>Outstanding</h3>
                <div class="number" style="color:<?php echo $totalOutstanding > 0 ? 'var(--danger)' : 'inherit'; ?>">
                    RM<?php echo number_format($totalOutstanding, 2); ?>
                </div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">unpaid + partial</div>
            </div>
            <div class="dashboard-card">
                <h3>Collected</h3>
                <div class="number" style="color:var(--success);">
                    RM<?php echo number_format($totalPaid, 2); ?>
                </div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">total paid</div>
            </div>
            <div class="dashboard-card" style="<?php echo $overdueCount > 0 ? 'border-left:3px solid var(--danger);' : ''; ?>">
                <h3>Overdue</h3>
                <div class="number" style="<?php echo $overdueCount > 0 ? 'color:var(--danger);' : ''; ?>">
                    <?php echo $overdueCount; ?>
                </div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">
                    <?php if ($overdueCount > 0): ?>
                        <a href="?status=OVERDUE" style="color:var(--danger);">View overdue →</a>
                    <?php else: ?>
                        all on time
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($showCreditDebt && $creditDebtStudents > 0): ?>
            <div class="dashboard-card" style="border-left:3px solid var(--danger);">
                <h3>Un-billed credit debt</h3>
                <div class="number" style="color:var(--danger);">RM<?php echo number_format($creditDebtOwed, 2); ?></div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">
                    <?php echo $creditDebtStudents; ?> student<?php echo $creditDebtStudents === 1 ? '' : 's'; ?> · not yet invoiced
                </div>
            </div>
            <?php endif; ?>
            <div class="dashboard-card">
                <h3>Deposits Held</h3>
                <div class="number">RM<?php echo number_format($depositsTotal, 2); ?></div>
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">
                    <?php if ($depositsHeld > 0): ?>
                        <a href="return-deposit.php"><?php echo $depositsHeld; ?> deposit<?php echo $depositsHeld === 1 ? '' : 's'; ?> · return →</a>
                    <?php else: ?>
                        none held
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($topUnpaid)): ?>
        <div class="content-card">
            <div class="page-title-row" style="margin-bottom:14px;">
                <div>
                    <h2 style="margin:0 0 2px;">Unpaid — highest balance first</h2>
                    <p class="muted-text" style="margin:0;">Who owes the most right now, across all periods.</p>
                </div>
                <a href="?status=OUTSTANDING" class="btn-link">View all outstanding →</a>
            </div>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Billed Item</th>
                        <th>Balance Owed</th>
                        <th>Status</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($topUnpaid as $u):
                        $isOverdue = !empty($u['due_date']) && $u['due_date'] < $today && $u['payment_status'] !== 'PAID';
                    ?>
                        <tr style="<?php echo $isOverdue ? 'background:#fff8f8;' : ''; ?>">
                            <td data-label="Student">
                                <span style="font-weight:600;"><?php echo e($u['student_name']); ?></span><br>
                                <small style="color:var(--text-muted);"><?php echo e($u['student_code']); ?></small>
                            </td>
                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($u)); ?>
                            </td>
                            <td data-label="Balance Owed" style="white-space:nowrap;">
                                <span style="font-weight:700;color:<?php echo $isOverdue ? 'var(--danger)' : 'inherit'; ?>;">
                                    RM<?php echo number_format((float)$u['balance'], 2); ?>
                                </span>
                            </td>
                            <td data-label="Status">
                                <?php echo status_pill($u['payment_status']); ?>
                                <?php if ($isOverdue): ?>
                                    <br><span style="font-size:11px;color:var(--danger);font-weight:600;">Overdue</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="" class="no-wrap">
                                <a href="view.php?id=<?php echo e($u['id']); ?>">View</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <div class="content-card">
            <!-- Header row -->
            <div class="page-title-row" style="margin-bottom:18px;">
                <div>
                    <h2 style="margin:0 0 2px;">Class Payments</h2>
                    <p class="muted-text" style="margin:0;">
                        <?php echo $totalRecords; ?> record<?php echo $totalRecords === 1 ? '' : 's'; ?>
                        <?php echo $hasFilter ? 'matching current filters' : 'total'; ?>
                    </p>
                </div>
                <?php if (can('create', 'module_billing')): ?>
                <div class="billing-cta">
                    <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:flex-end;">
                        <a href="sell-package.php" class="primary-btn billing-cta-btn">+ Record Package Sale</a>
                        <a href="return-deposit.php" class="btn-dark billing-cta-btn">Return Deposit</a>
                    </div>
                    <p class="billing-cta-hint">For payments collected in person — records the invoice, payment, and class credits in one step.</p>
                </div>
                <?php endif; ?>
            </div>

            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:16px;">
                <a href="proofs.php" class="btn-link" style="position:relative;">
                    Proof Submissions
                    <?php if ($pendingProofs > 0): ?>
                        <span style="position:absolute;top:-6px;right:-14px;background:var(--danger);color:#fff;border-radius:10px;padding:1px 6px;font-size:11px;font-weight:700;line-height:1.4;">
                            <?php echo $pendingProofs; ?>
                        </span>
                    <?php endif; ?>
                </a>
                <span class="muted-text">·</span>
                <a href="transactions.php" class="btn-link">Transactions</a>
            </div>

            <?php if (can('create', 'module_billing')): ?>
            <details class="form-section billing-advanced">
                <summary>Advanced — create an unpaid invoice</summary>
                <p class="muted-text" style="margin-top:-4px;">
                    For payments not collected on the spot (e.g. bank transfer to be confirmed later, or a fee due
                    on a future date). These create an invoice that stays <strong>unpaid</strong> until someone
                    records the payment separately — most staff won't need this.
                </p>
                <div style="display:flex;gap:8px;flex-wrap:wrap;">
                    <a href="generate-packages.php" class="btn-dark">Bill Packages (unpaid)</a>
                    <a href="first-invoice.php" class="btn-dark">Student Invoice</a>
                    <a href="generate.php" class="btn-dark">Class Billing</a>
                </div>
            </details>
            <?php endif; ?>

            <!-- Filters -->
            <details class="billing-filters"<?php echo $hasFilter ? ' open' : ''; ?> style="margin-bottom:12px;">
                <summary style="cursor:pointer;font-weight:600;font-size:13px;color:var(--text-body);padding:6px 0;">
                    Filters<?php echo $hasFilter ? ' <span class="muted-text" style="font-weight:400;">— active, showing ' . $totalRecords . ' of all records</span>' : ' <span class="muted-text" style="font-weight:400;">— search, status, period, class</span>'; ?>
                </summary>
            <form method="get" id="filter-form">
                <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:16px;">

                    <div style="display:flex;flex-direction:column;gap:4px;flex:1;min-width:200px;">
                        <label style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);font-weight:600;">Search</label>
                        <input type="text" name="search" placeholder="Student, class, branch…"
                               value="<?php echo e($search); ?>"
                               class="filter-input" style="height:40px;">
                    </div>

                    <div style="display:flex;flex-direction:column;gap:4px;">
                        <label style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);font-weight:600;">Status</label>
                        <select name="status" class="filter-input" style="height:40px;" id="status-filter">
                            <option value="">All status</option>
                            <?php foreach (['OUTSTANDING' => 'Outstanding (unpaid + partial)', 'UNPAID' => 'Unpaid', 'PARTIAL' => 'Partial', 'PAID' => 'Paid', 'WAIVED' => 'Waived', 'OVERDUE' => '⚠ Overdue'] as $val => $label): ?>
                                <option value="<?php echo $val; ?>" <?php echo $status === $val ? 'selected' : ''; ?>>
                                    <?php echo $label; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div style="display:flex;flex-direction:column;gap:4px;">
                        <label style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);font-weight:600;">Period</label>
                        <input type="month" name="period"
                               value="<?php echo e($period); ?>"
                               class="filter-input" style="height:40px;"
                               id="period-filter">
                    </div>

                    <div style="display:flex;flex-direction:column;gap:4px;min-width:180px;">
                        <label style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);font-weight:600;">Class</label>
                        <select name="class_id" class="filter-input" style="height:40px;" id="class-filter">
                            <option value="">All classes</option>
                            <?php
                            $lastBranch = '';
                            foreach ($classList as $cl):
                                if ($cl['branch_name'] !== $lastBranch):
                                    if ($lastBranch !== '') echo '</optgroup>';
                                    echo '<optgroup label="' . e($cl['branch_name']) . '">';
                                    $lastBranch = $cl['branch_name'];
                                endif;
                            ?>
                                <option value="<?php echo e($cl['id']); ?>" <?php echo $classId === (int)$cl['id'] ? 'selected' : ''; ?>>
                                    <?php echo e($cl['class_code']); ?> — <?php echo e($cl['class_name']); ?>
                                </option>
                            <?php endforeach; ?>
                            <?php if ($lastBranch !== '') echo '</optgroup>'; ?>
                        </select>
                    </div>

                    <div style="display:flex;gap:8px;align-items:flex-end;">
                        <button type="submit" class="btn-dark" style="height:40px;padding:0 18px;">Filter</button>
                        <?php if ($hasFilter): ?>
                            <a href="index.php" class="btn-link" style="height:40px;display:flex;align-items:center;padding:0 12px;border:1.5px solid var(--border);border-radius:10px;font-size:13px;color:var(--text-muted);font-weight:500;">
                                Clear ✕
                            </a>
                        <?php endif; ?>
                    </div>

                </div>
            </form>
            </details>

            <!-- Active filter chips -->
            <?php if ($hasFilter): ?>
                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
                    <?php if ($status !== ''): ?>
                        <span style="background:var(--input-bg);border:1.5px solid var(--border);border-radius:20px;padding:3px 12px;font-size:12px;color:var(--text-body);">
                            Status: <strong><?php echo $status === 'OVERDUE' ? 'Overdue' : ucfirst(strtolower($status)); ?></strong>
                        </span>
                    <?php endif; ?>
                    <?php if ($period !== ''): ?>
                        <?php $pd = DateTime::createFromFormat('Y-m', $period); ?>
                        <span style="background:var(--input-bg);border:1.5px solid var(--border);border-radius:20px;padding:3px 12px;font-size:12px;color:var(--text-body);">
                            Period: <strong><?php echo $pd ? $pd->format('M Y') : e($period); ?></strong>
                        </span>
                    <?php endif; ?>
                    <?php if ($classId > 0): ?>
                        <?php
                        $activeClass = array_filter($classList, fn($c) => (int)$c['id'] === $classId);
                        $activeClass = reset($activeClass);
                        ?>
                        <span style="background:var(--input-bg);border:1.5px solid var(--border);border-radius:20px;padding:3px 12px;font-size:12px;color:var(--text-body);">
                            Class: <strong><?php echo $activeClass ? e($activeClass['class_name']) : 'ID ' . $classId; ?></strong>
                        </span>
                    <?php endif; ?>
                    <?php if ($search !== ''): ?>
                        <span style="background:var(--input-bg);border:1.5px solid var(--border);border-radius:20px;padding:3px 12px;font-size:12px;color:var(--text-body);">
                            Search: <strong>"<?php echo e($search); ?>"</strong>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Table -->
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Billed Item</th>
                        <th>Period</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($payments)): ?>
                        <tr>
                            <td colspan="6" style="text-align:center;padding:40px 20px;color:var(--text-muted);">
                                <?php if ($hasFilter): ?>
                                    No records match your filters. <a href="index.php">Clear filters</a>
                                <?php else: ?>
                                    No billing records yet. <a href="generate.php">Generate billing</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($payments as $p):
                        $balance       = (float)$p['amount_due'] - (float)$p['amount_paid'];
                        $isSettled     = in_array($p['payment_status'], ['PAID', 'WAIVED']);
                        $isOverdue     = !$isSettled && !empty($p['due_date']) && $p['due_date'] < $today;
                        $rowStyle      = $isOverdue ? 'background:#fff8f8;' : '';
                        $depositReturned = ($p['deposit_status'] ?? null) === 'RETURNED';
                    ?>
                        <tr style="<?php echo $rowStyle; ?>">

                            <td data-label="Student">
                                <span style="font-weight:600;"><?php echo e($p['student_name']); ?></span><br>
                                <small style="color:var(--text-muted);"><?php echo e($p['student_code']); ?></small>
                            </td>

                            <td data-label="Billed Item">
                                <?php echo e(billing_item_label($p)); ?>
                                <?php if (!empty($p['package_id'])): ?>
                                    <span class="pill pill-neutral" style="font-size:10px;">Package</span>
                                <?php endif; ?>
                                <br>
                                <small style="color:var(--text-muted);"><?php echo e($p['branch_name']); ?></small>
                            </td>

                            <td data-label="Period" style="white-space:nowrap;">
                                <?php echo friendly_period($p['billing_period_start'], $p['billing_period_end']); ?><br>
                                <small style="color:var(--text-muted);"><?php echo e(fee_type_label($p['fee_type'])); ?></small>
                            </td>

                            <td data-label="Amount" style="white-space:nowrap;">
                                <?php if ($isSettled): ?>
                                    <span style="font-weight:600;color:var(--success);">RM<?php echo number_format((float)$p['amount_due'], 2); ?></span><br>
                                    <small style="color:var(--text-muted);"><?php echo $p['payment_status'] === 'WAIVED' ? 'Waived' : 'Paid in full'; ?></small>
                                    <?php if ($depositReturned): ?>
                                        <br><small style="color:var(--danger);font-weight:600;">
                                            ↩ Returned RM<?php echo number_format((float)$p['deposit_returned_amount'], 2); ?>
                                            <?php echo !empty($p['deposit_returned_at']) ? '· ' . e($p['deposit_returned_at']) : ''; ?>
                                        </small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span style="font-weight:700;color:<?php echo $isOverdue ? 'var(--danger)' : 'inherit'; ?>;">RM<?php echo number_format($balance, 2); ?></span><br>
                                    <small style="color:var(--text-muted);">
                                        of RM<?php echo number_format((float)$p['amount_due'], 2); ?><?php if ((float)$p['amount_paid'] > 0): ?> · RM<?php echo number_format((float)$p['amount_paid'], 2); ?> paid<?php endif; ?>
                                    </small>
                                <?php endif; ?>
                            </td>

                            <td data-label="Status">
                                <?php echo status_pill($p['payment_status']); ?>
                                <?php if ($isOverdue): ?>
                                    <br><span style="font-size:11px;color:var(--danger);font-weight:600;margin-top:3px;display:inline-block;">
                                        Overdue <?php echo !empty($p['due_date']) ? '· ' . date('j M', strtotime($p['due_date'])) : ''; ?>
                                    </span>
                                <?php elseif (!$isSettled && !empty($p['due_date'])): ?>
                                    <br><small style="color:var(--text-muted);">Due <?php echo date('j M', strtotime($p['due_date'])); ?></small>
                                <?php endif; ?>
                            </td>

                            <td data-label="" class="no-wrap">
                                <div class="table-actions">
                                    <a href="view.php?id=<?php echo e($p['id']); ?>">View</a>
                                    <?php if (can('edit', 'module_billing')): ?>
                                        <a href="edit.php?id=<?php echo e($p['id']); ?>">Edit</a>
                                    <?php endif; ?>
                                    <?php if (!$isSettled && can('create', 'module_billing')): ?>
                                        <a href="record-payment.php?id=<?php echo e($p['id']); ?>" style="color:var(--success);font-weight:700;">Record</a>
                                    <?php endif; ?>
                                    <?php if ($isSuperAdmin): ?>
                                        <form method="post" action="delete.php" style="display:contents;"
                                              onsubmit="return confirm('Permanently delete this billing record? This also removes its recorded payments, proof uploads, and any credits it granted. This cannot be undone.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                            <input type="hidden" name="id" value="<?php echo e($p['id']); ?>">
                                            <button type="submit" class="btn-link action-danger">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>

                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>

        </div>
    </div><!-- /.page-content -->

<style>
.billing-cta { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; max-width: 320px; }
.billing-cta-btn { font-size: 15px; padding: 12px 22px; }
.billing-cta-hint { margin: 0; font-size: 12px; line-height: 1.4; color: var(--text-muted); text-align: right; }
.billing-advanced { margin-bottom: 16px; }
.billing-advanced > summary { font-size: 13px; font-family: inherit; font-weight: 600; color: var(--text-muted); padding: 10px 0; }
.billing-advanced[open] > summary { color: var(--text-body); }
@media (max-width: 640px) {
    .billing-cta { align-items: flex-start; max-width: none; }
    .billing-cta-hint { text-align: left; }
}
</style>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>

<script>
// Auto-submit on dropdown/month change
['status-filter', 'period-filter', 'class-filter'].forEach(id => {
    const el = document.getElementById(id);
    if (el) el.addEventListener('change', () => document.getElementById('filter-form').submit());
});
</script>
