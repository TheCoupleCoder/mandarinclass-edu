<?php
/**
 * Payments (portal redesign of Billing Management) — one page, six tabs, every
 * table paginated:
 *
 *   To check  — student-uploaded receipts (5 a page). Click a row and the receipt
 *               plus Approve / Reject opens underneath (posts to proof-review.php,
 *               which records the payment and grants credits exactly as before).
 *   Unpaid    — unpaid / part-paid bills, highest balance first.
 *   All bills — the full billing table with search / status / period / class.
 *   Receipts  — every payment received.
 *   Deposits  — deposits held, students who have left first.
 *   Bill a class — the old Class Billing run (kept; marked "to discuss").
 *
 * Branch admins see their own branch's students only, as before.
 */
$pageTitle = 'Payments';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';
$pdo = (new Database())->connect();

ensure_payment_proofs_table($pdo);
ensure_package_billing_columns($pdo);
ensure_deposits_schema($pdo);

$today = date('Y-m-d');
$isSuperAdmin = current_user_role() === ROLE_SUPER_ADMIN;
$canDeleteBills = access_gate('@billing.delete', $isSuperAdmin);
$rm = static fn(float $v): string => 'RM ' . number_format($v, 2);
$methodLabel = static fn(?string $m): string => ucwords(strtolower(str_replace('_', ' ', (string)$m)));

/* ---------- Tiles ---------- */
$p = [];
$q = $pdo->prepare("SELECT COUNT(*) FROM payment_proofs pp WHERE pp.status = 'PENDING'" . branch_scope_student_sql('pp.student_id', $p));
$q->execute($p);
$pendingProofs = (int)$q->fetchColumn();

$p = [];
$q = $pdo->prepare("
    SELECT COALESCE(SUM(CASE WHEN payment_status IN ('UNPAID','PARTIAL') THEN amount_due - amount_paid ELSE 0 END), 0) AS outstanding,
           COALESCE(SUM(CASE WHEN payment_status IN ('UNPAID','PARTIAL') AND due_date IS NOT NULL AND due_date < :t
                             THEN amount_due - amount_paid ELSE 0 END), 0) AS overdue
    FROM student_class_payments scp WHERE 1 = 1" . branch_scope_student_sql('scp.student_id', $p));
$q->execute(array_merge($p, ['t' => $today]));
$money = $q->fetch();

$p = [];
$q = $pdo->prepare("
    SELECT COALESCE(SUM(pt.amount), 0) FROM payment_transactions pt
    JOIN student_class_payments scp ON scp.id = pt.student_class_payment_id
    WHERE pt.payment_date >= :ms" . branch_scope_student_sql('scp.student_id', $p));
$q->execute(array_merge($p, ['ms' => date('Y-m-01')]));
$collectedMonth = (float)$q->fetchColumn();

$p = [];
$q = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM student_deposits WHERE status = 'HELD'" . branch_scope_student_sql('student_id', $p));
$q->execute($p);
$depositAgg = $q->fetch();

$showCreditDebt = is_feature_enabled('module_packages');
$creditDebtStudents = 0;
$creditDebtOwed = 0.0;
if ($showCreditDebt) {
    ensure_packages_schema($pdo);
    ensure_credits_schema($pdo);
    $owedAll = credit_owed_by_student($pdo);
    if (is_branch_scoped()) {
        $p = [];
        $s = $pdo->prepare("SELECT s.id FROM students s WHERE 1 = 1" . branch_scope_student_sql('s.id', $p));
        $s->execute($p);
        $owedAll = array_intersect_key($owedAll, array_flip(array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN))));
    }
    foreach ($owedAll as $o) {
        if ($o['credits'] > 0) {
            $creditDebtStudents++;
            $creditDebtOwed += $o['owed'];
        }
    }
}

/* ---------- Tab ---------- */
$tabs = [
    'check'    => 'To check (' . $pendingProofs . ')',
    'unpaid'   => 'Unpaid',
    'bills'    => 'All bills',
    'receipts' => 'Receipts',
    'deposits' => 'Deposits',
    'classbill' => 'Bill a class',
];
$tab = $_GET['tab'] ?? ($pendingProofs > 0 ? 'check' : 'unpaid');
if (!isset($tabs[$tab])) {
    $tab = 'unpaid';
}
$page = max(1, (int)($_GET['page'] ?? 1));

$proofs = [];
$sel = null;
$rows = [];
$total = 0;
$perPage = 10;
$totalPages = 1;

if ($tab === 'check') {
    $perPage = 5;
    $p = [];
    $base = "
        SELECT pp.id, pp.amount, pp.notes, pp.filename, pp.uploaded_at, pp.student_class_payment_id,
               u.full_name AS student_name, s.student_code,
               scp.amount_due, scp.amount_paid, scp.package_id, scp.item_label, " . billing_item_columns() . "
        FROM payment_proofs pp
        JOIN students s ON s.id = pp.student_id JOIN users u ON u.id = s.user_id
        JOIN student_class_payments scp ON scp.id = pp.student_class_payment_id
        " . billing_item_joins() . "
        WHERE pp.status = 'PENDING'" . branch_scope_student_sql('pp.student_id', $p);
    $pag = paginate($pdo, $base, $p, $page, $perPage, 'ORDER BY pp.uploaded_at ASC, pp.id ASC');
    $proofs = $pag['rows'];
    $page = $pag['page'];
    $total = $pag['total'];
    $totalPages = $pag['totalPages'];
    $selId = (int)($_GET['proof'] ?? ($proofs[0]['id'] ?? 0));
    foreach ($proofs as $pr) {
        if ((int)$pr['id'] === $selId) {
            $sel = $pr;
        }
    }
} elseif ($tab === 'unpaid') {
    $p = [];
    $base = "
        SELECT scp.id, scp.amount_due, scp.amount_paid, (scp.amount_due - scp.amount_paid) AS balance, scp.payment_status,
               scp.due_date, scp.package_id, scp.item_label, s.student_code, u.full_name AS student_name, s.id AS student_id,
               " . billing_item_columns() . "
        FROM student_class_payments scp
        JOIN students s ON s.id = scp.student_id JOIN users u ON u.id = s.user_id
        " . billing_item_joins() . "
        WHERE scp.payment_status IN ('UNPAID', 'PARTIAL')" . branch_scope_student_sql('scp.student_id', $p);
    $pag = paginate($pdo, $base, $p, $page, $perPage, 'ORDER BY balance DESC, scp.due_date IS NULL, scp.due_date ASC');
    [$rows, $page, $total, $totalPages] = [$pag['rows'], $pag['page'], $pag['total'], $pag['totalPages']];
} elseif ($tab === 'bills') {
    $search  = trim($_GET['search'] ?? '');
    $status  = strtoupper(trim($_GET['status'] ?? ''));
    $period  = trim($_GET['period'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
        $period = '';
    }
    $classId = (int)($_GET['class_id'] ?? 0);
    $p = [];
    $cl = $pdo->prepare("SELECT c.id, c.class_name, b.branch_name FROM classes c JOIN branches b ON b.id = c.branch_id WHERE 1 = 1"
        . branch_scope_sql('c.branch_id', $p) . " ORDER BY b.branch_name, c.class_name");
    $cl->execute($p);
    $classList = $cl->fetchAll();

    $params = [];
    $base = "
        SELECT scp.id, scp.student_id, scp.class_id, scp.billing_period_start, scp.billing_period_end, scp.fee_type,
               scp.amount_due, scp.amount_paid, scp.payment_status, scp.due_date, scp.package_id, scp.item_label,
               s.student_code, u.full_name AS student_name,
               (SELECT MAX(ptd.payment_date) FROM payment_transactions ptd
                 WHERE ptd.student_class_payment_id = scp.id AND ptd.amount > 0) AS paid_on,
               (SELECT COUNT(*) FROM payment_transactions ptc
                 WHERE ptc.student_class_payment_id = scp.id AND ptc.amount > 0) AS payment_count,
               sd.status AS deposit_status, sd.returned_amount AS deposit_returned_amount,
               " . billing_item_columns() . "
        FROM student_class_payments scp
        INNER JOIN students s ON scp.student_id = s.id
        INNER JOIN users u ON s.user_id = u.id
        " . billing_item_joins() . "
        LEFT JOIN student_deposits sd ON sd.student_class_payment_id = scp.id
        WHERE 1 = 1" . branch_scope_student_sql('scp.student_id', $params);
    if ($search !== '') {
        $base .= " AND (u.full_name LIKE :s1 OR s.student_code LIKE :s2 OR c.class_name LIKE :s3 OR c.class_code LIKE :s4
                   OR pk.label LIKE :s5 OR lv.name LIKE :s6 OR b.branch_name LIKE :s7) ";
        $like = '%' . $search . '%';
        foreach (range(1, 7) as $i) {
            $params['s' . $i] = $like;
        }
    }
    if ($status === 'OVERDUE') {
        $base .= " AND scp.due_date < :where_today AND scp.payment_status IN ('UNPAID','PARTIAL') ";
        $params['where_today'] = $today;
    } elseif ($status === 'OUTSTANDING') {
        $base .= " AND scp.payment_status IN ('UNPAID','PARTIAL') ";
    } elseif (in_array($status, ['UNPAID', 'PARTIAL', 'PAID', 'WAIVED'], true)) {
        $base .= " AND scp.payment_status = :status ";
        $params['status'] = $status;
    }
    // Payment month: bills with a payment received in that month — the same
    // date the Payment date column shows (not the month the bill is for).
    if ($period !== '') {
        $base .= " AND EXISTS (SELECT 1 FROM payment_transactions ptm
                               WHERE ptm.student_class_payment_id = scp.id AND ptm.amount > 0
                                 AND ptm.payment_date >= :pm_from AND ptm.payment_date < :pm_to) ";
        $params['pm_from'] = $period . '-01';
        $params['pm_to']   = date('Y-m-01', strtotime($period . '-01 +1 month'));
    }
    if ($classId > 0) {
        $base .= " AND scp.class_id = :class_id ";
        $params['class_id'] = $classId;
    }
    $hasFilter = ($search !== '' || $status !== '' || $period !== '' || $classId > 0);
    $pag = paginate($pdo, $base, $params, $page, $perPage, $period !== '' ? 'ORDER BY paid_on DESC, u.full_name ASC' : 'ORDER BY scp.billing_period_start DESC, u.full_name ASC');
    [$rows, $page, $total, $totalPages] = [$pag['rows'], $pag['page'], $pag['total'], $pag['totalPages']];
} elseif ($tab === 'receipts' || $tab === 'deposits') {
    // Shared filter for Receipts and Deposits: student (code or name) and a
    // date range — payment date for receipts, date collected for deposits.
    $fq   = trim($_GET['q'] ?? '');
    $from = trim($_GET['from'] ?? '');
    $to   = trim($_GET['to'] ?? '');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '';
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : '';
    $hasFilter = ($fq !== '' || $from !== '' || $to !== '');
    $dateCol = $tab === 'receipts' ? 'pt.payment_date' : 'd.collected_at';
    $fSql = '';
    $fParams = [];
    if ($fq !== '') {
        $fSql .= " AND (s.student_code LIKE :fq1 OR u.full_name LIKE :fq2) ";
        $fParams['fq1'] = '%' . $fq . '%';
        $fParams['fq2'] = '%' . $fq . '%';
    }
    if ($from !== '') {
        $fSql .= " AND $dateCol >= :f_from ";
        $fParams['f_from'] = $from;
    }
    if ($to !== '') {
        $fSql .= " AND $dateCol < DATE_ADD(:f_to, INTERVAL 1 DAY) ";
        $fParams['f_to'] = $to;
    }
}
if ($tab === 'receipts') {
    $p = [];
    $base = "
        SELECT pt.id, pt.payment_date, pt.amount, pt.payment_method, pt.reference_no, pt.student_class_payment_id,
               u.full_name AS student_name, s.student_code, scp.package_id, scp.item_label, " . billing_item_columns() . "
        FROM payment_transactions pt
        JOIN student_class_payments scp ON scp.id = pt.student_class_payment_id
        JOIN students s ON s.id = scp.student_id JOIN users u ON u.id = s.user_id
        " . billing_item_joins() . "
        WHERE 1 = 1" . branch_scope_student_sql('scp.student_id', $p) . $fSql;
    $p += $fParams;
    $pag = paginate($pdo, $base, $p, $page, $perPage, 'ORDER BY pt.payment_date DESC, pt.id DESC');
    [$rows, $page, $total, $totalPages] = [$pag['rows'], $pag['page'], $pag['total'], $pag['totalPages']];
} elseif ($tab === 'deposits') {
    $p = [];
    $base = "
        SELECT d.id, d.amount, d.collected_at, s.id AS student_id, s.status AS student_status, s.student_code, u.full_name AS student_name
        FROM student_deposits d JOIN students s ON s.id = d.student_id JOIN users u ON u.id = s.user_id
        WHERE d.status = 'HELD'" . branch_scope_student_sql('s.id', $p) . $fSql;
    $p += $fParams;
    $pag = paginate($pdo, $base, $p, $page, $perPage, "ORDER BY (s.status = 'ACTIVE'), d.collected_at ASC");
    [$rows, $page, $total, $totalPages] = [$pag['rows'], $pag['page'], $pag['total'], $pag['totalPages']];
}

$tabUrl = static fn(string $t): string => '?tab=' . $t;

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Payments</h1>
        <div class="user-info"><a class="user-info-me" href="<?php echo BASE_URL; ?>/modules/account/profile.php" title="My profile"><?php echo e($_SESSION['full_name'] ?? ''); ?></a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-muted"><?php echo e(date('F Y')); ?> · <?php echo e(is_branch_scoped() ? (current_branch_name() ?? 'Your branch') : 'All branches'); ?></div>
            <?php if (can('create', 'module_billing')): ?><a class="rd-btn rd-btn-primary" href="sell-package.php">Take payment</a><?php endif; ?>
            <a class="rd-btn rd-btn-ghost" href="official-receipt.php" target="_blank" rel="noopener">Blank official receipt</a>
        </div>

        <div class="rd-tiles">
            <div class="rd-tile"><div class="rd-muted">Collected in <?php echo e(date('F')); ?></div><div class="rd-tile-v"><?php echo e($rm($collectedMonth)); ?></div></div>
            <a class="rd-tile <?php echo $money['outstanding'] > 0 ? 'rd-tile-warn' : ''; ?>" href="?tab=unpaid"><div class="rd-muted">Unpaid</div><div class="rd-tile-v"><?php echo e($rm((float)$money['outstanding'])); ?></div></a>
            <a class="rd-tile" href="?tab=bills&status=OVERDUE"><div class="rd-muted">Overdue</div><div class="rd-tile-v" style="<?php echo $money['overdue'] > 0 ? 'color:var(--danger-dark);' : ''; ?>"><?php echo e($rm((float)$money['overdue'])); ?></div></a>
            <?php if ($showCreditDebt): ?><a class="rd-tile" href="<?php echo BASE_URL; ?>/modules/admin/students/index.php?quick=owes"><div class="rd-muted">Classes owed, not billed</div><div class="rd-tile-v"><?php echo e($rm($creditDebtOwed)); ?></div><div class="rd-muted rd-small"><?php echo $creditDebtStudents; ?> student<?php echo $creditDebtStudents === 1 ? '' : 's'; ?></div></a><?php endif; ?>
            <a class="rd-tile" href="?tab=deposits"><div class="rd-muted">Deposits held</div><div class="rd-tile-v"><?php echo e($rm((float)$depositAgg['total'])); ?></div><div class="rd-muted rd-small"><?php echo (int)$depositAgg['n']; ?> deposits</div></a>
        </div>

        <nav class="rd-tabs" aria-label="Payment views">
            <?php foreach ($tabs as $k => $label): ?>
                <a href="<?php echo e($tabUrl($k)); ?>" class="<?php echo $tab === $k ? 'is-on' : ''; ?>" <?php echo $tab === $k ? 'aria-current="page"' : ''; ?>><?php echo e($label); ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($tab === 'check'): ?>
            <section class="rd-card" style="padding:8px 18px 14px;">
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:720px;">
                    <thead><tr><th>Uploaded</th><th>Student</th><th>For</th><th class="rd-r">Bill</th><th class="rd-r">They paid</th><th>Match</th></tr></thead>
                    <tbody>
                    <?php if (!$proofs): ?><tr><td colspan="6" style="text-align:center;padding:28px;font-weight:600;color:var(--rd-ok-fg);">&#10003; All receipts checked. New uploads from students appear here and on Today.</td></tr><?php endif; ?>
                    <?php foreach ($proofs as $pr):
                        $bal = (float)$pr['amount_due'] - (float)$pr['amount_paid'];
                        $diff = round($bal - (float)$pr['amount'], 2);
                        $isSel = $sel && (int)$sel['id'] === (int)$pr['id'];
                        $rowUrl = '?tab=check&page=' . $page . '&proof=' . (int)$pr['id'] . '#detail';
                    ?>
                        <tr class="is-click <?php echo $isSel ? 'is-on' : ''; ?>" onclick="window.location.href='<?php echo e($rowUrl); ?>'">
                            <td style="white-space:nowrap;"><?php echo e(format_datetime_smart($pr['uploaded_at'])); ?></td>
                            <td><a href="<?php echo e($rowUrl); ?>" style="font-weight:600;" <?php echo $isSel ? 'aria-current="true"' : ''; ?>><?php echo e($pr['student_name']); ?></a><div class="rd-muted rd-small"><?php echo e($pr['student_code']); ?></div></td>
                            <td><?php echo e(billing_item_label($pr)); ?></td>
                            <td class="rd-r"><?php echo e($rm($bal)); ?></td>
                            <td class="rd-r" style="font-weight:700;"><?php echo e($rm((float)$pr['amount'])); ?></td>
                            <td><?php echo abs($diff) < 0.005 ? '<span class="rd-tag rd-tag-ok">Matches</span>' : ($diff > 0 ? '<span class="rd-tag rd-tag-warn">Short ' . e($rm($diff)) . '</span>' : '<span class="rd-tag rd-tag-info">Over ' . e($rm(-$diff)) . '</span>'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php $pagParam = 'page'; require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
            </section>

            <?php if ($sel):
                $isImg = in_array(strtolower(pathinfo($sel['filename'], PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'webp'], true);
                $fileUrl = payment_proof_url($sel['filename']);
                $bal = (float)$sel['amount_due'] - (float)$sel['amount_paid'];
                $ret = 'modules/admin/billing/index.php?tab=check';
            ?>
            <section class="rd-card" id="detail" aria-labelledby="detT">
                <div class="rd-row rd-between" style="align-items:baseline;">
                    <h2 class="rd-h2" id="detT"><?php echo e($sel['student_name']); ?> · <?php echo e(billing_item_label($sel)); ?></h2>
                    <span class="rd-muted">Uploaded <?php echo e(format_datetime_smart($sel['uploaded_at'])); ?></span>
                </div>
                <div class="rd-master" style="margin-top:16px;">
                    <div style="flex:1 1 240px;max-width:300px;">
                        <a href="<?php echo e($fileUrl); ?>" target="_blank" rel="noopener" title="Open full size">
                            <?php if ($isImg): ?><img src="<?php echo e($fileUrl); ?>" alt="Receipt uploaded by <?php echo e($sel['student_name']); ?>" style="width:100%;border-radius:12px;border:1px solid var(--border-light);"><?php else: ?><span class="rd-btn rd-btn-ghost">Open the receipt (PDF)</span><?php endif; ?>
                        </a>
                        <?php if ($sel['notes']): ?><div class="rd-muted rd-small" style="margin-top:8px;">Their note: “<?php echo e($sel['notes']); ?>”</div><?php endif; ?>
                    </div>
                    <div class="rd-stack" style="flex:1 1 320px;min-width:0;gap:14px;">
                        <div class="rd-tiles">
                            <div class="rd-tile" style="padding:10px 12px;"><div class="rd-muted rd-small">Bill</div><strong><?php echo e($rm((float)$sel['amount_due'])); ?></strong></div>
                            <div class="rd-tile" style="padding:10px 12px;"><div class="rd-muted rd-small">Already paid</div><strong><?php echo e($rm((float)$sel['amount_paid'])); ?></strong></div>
                            <div class="rd-tile" style="padding:10px 12px;"><div class="rd-muted rd-small">They say they paid</div><strong><?php echo e($rm((float)$sel['amount'])); ?></strong></div>
                        </div>
                        <?php if (can('create', 'module_billing')): ?>
                        <form method="post" action="proof-review.php?id=<?php echo (int)$sel['id']; ?>" class="rd-stack" style="gap:12px;"
                              onsubmit="return confirm('Record this payment? Credits are added if the bill is now fully paid, and a receipt is emailed.');">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="approve"><input type="hidden" name="return_to" value="<?php echo e($ret); ?>">
                            <div class="rd-grid">
                                <div class="rd-field"><label for="pa">Amount (RM)</label><input id="pa" name="amount" type="number" step="0.01" min="0.01" max="<?php echo e(number_format($bal, 2, '.', '')); ?>" class="rd-input" value="<?php echo e(number_format(min((float)$sel['amount'], $bal), 2, '.', '')); ?>"></div>
                                <div class="rd-field"><label for="pd">Paid on</label><input id="pd" name="payment_date" type="date" class="rd-input" value="<?php echo e(substr((string)$sel['uploaded_at'], 0, 10)); ?>"></div>
                                <div class="rd-field"><label for="pm">Method</label><select id="pm" name="payment_method" class="rd-input"><?php foreach (['BANK_TRANSFER', 'ONLINE_TRANSFER', 'E_WALLET', 'CASH', 'CARD', 'OTHER'] as $mv): ?><option value="<?php echo $mv; ?>"><?php echo e($methodLabel($mv)); ?></option><?php endforeach; ?></select></div>
                                <div class="rd-field"><label for="pr">Reference</label><input id="pr" name="reference_no" class="rd-input" maxlength="100"></div>
                            </div>
                            <div class="rd-row">
                                <button type="submit" class="rd-btn rd-btn-green">Approve &amp; record payment</button>
                                <button type="button" class="rd-btn rd-btn-ghost" onclick="var f=document.getElementById('rejF');f.hidden=!f.hidden;">Reject</button>
                                <a class="rd-link" href="proof-review.php?id=<?php echo (int)$sel['id']; ?>">Open full review page</a>
                            </div>
                        </form>
                        <form method="post" action="proof-review.php?id=<?php echo (int)$sel['id']; ?>" id="rejF" hidden class="rd-panel">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="reject"><input type="hidden" name="return_to" value="<?php echo e($ret); ?>">
                            <div class="rd-field" style="flex:1 1 280px;"><label for="rr">Reason (the student sees this)</label><input id="rr" name="admin_notes" required class="rd-input" placeholder="e.g. Amount doesn't match — please check"></div>
                            <button type="submit" class="rd-btn rd-btn-primary">Send rejection</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </section>
            <?php endif; ?>

        <?php elseif ($tab === 'unpaid'): ?>
            <section class="rd-card" style="padding:8px 18px 14px;">
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:720px;">
                    <thead><tr><th>Student</th><th>For</th><th>Due</th><th class="rd-r">Balance</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr><td colspan="5" class="rd-muted" style="text-align:center;padding:24px;">Nothing unpaid.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $u):
                        $over = !empty($u['due_date']) && substr($u['due_date'], 0, 10) < $today; ?>
                        <tr>
                            <td><a href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$u['student_id']; ?>&tab=payments" style="font-weight:600;"><?php echo e($u['student_name']); ?></a><div class="rd-muted rd-small"><?php echo e($u['student_code']); ?></div></td>
                            <td><?php echo e(billing_item_label($u)); ?> <?php echo status_pill($u['payment_status']); ?></td>
                            <td><?php echo $u['due_date'] ? '<span class="rd-tag ' . ($over ? 'rd-tag-bad' : 'rd-tag-neutral') . '">' . ($over ? 'Overdue · ' : 'Due ') . e(date('j M', strtotime($u['due_date']))) . '</span>' : '<span class="rd-muted">—</span>'; ?></td>
                            <td class="rd-r" style="font-weight:700;"><?php echo e($rm((float)$u['balance'])); ?></td>
                            <td class="rd-r" style="white-space:nowrap;">
                                <?php if (can('create', 'module_billing')): ?><a class="rd-btn rd-btn-primary rd-btn-sm" href="record-payment.php?id=<?php echo (int)$u['id']; ?>">Record payment</a><?php endif; ?>
                                <a class="rd-link" href="view.php?id=<?php echo (int)$u['id']; ?>">View / waive</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
                <div class="rd-muted rd-small" style="margin-top:6px;">Highest balance first. Waiving cancels a charge (for goodwill) and is logged — open the bill to waive it.</div>
            </section>

        <?php elseif ($tab === 'bills'): ?>
            <section class="rd-card rd-stack" style="gap:12px;">
                <form method="get" class="rd-filters">
                    <input type="hidden" name="tab" value="bills">
                    <div class="rd-field"><label for="bq">Search</label><input id="bq" name="search" class="rd-input" placeholder="Student, class, branch…" value="<?php echo e($search); ?>"></div>
                    <div class="rd-field"><label for="bs">Status</label><select id="bs" name="status" class="rd-input"><option value="">All</option>
                        <?php foreach (['OUTSTANDING' => 'Outstanding', 'UNPAID' => 'Unpaid', 'PARTIAL' => 'Part paid', 'PAID' => 'Paid', 'WAIVED' => 'Waived', 'OVERDUE' => 'Overdue'] as $v => $l): ?><option value="<?php echo $v; ?>" <?php echo $status === $v ? 'selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?></select></div>
                    <div class="rd-field"><label for="bp">Payment month</label><input id="bp" type="month" name="period" class="rd-input" value="<?php echo e($period); ?>"></div>
                    <div class="rd-field"><label for="bc">Class</label><select id="bc" name="class_id" class="rd-input"><option value="">All classes</option>
                        <?php foreach ($classList as $c): ?><option value="<?php echo (int)$c['id']; ?>" <?php echo $classId === (int)$c['id'] ? 'selected' : ''; ?>><?php echo e($c['branch_name'] . ' · ' . $c['class_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="rd-row"><button type="submit" class="rd-btn rd-btn-dark">Filter</button><?php if ($hasFilter): ?><a class="rd-link" href="?tab=bills">Clear</a><?php endif; ?></div>
                </form>
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:820px;">
                    <thead><tr><th>Student</th><th>For</th><th>Payment date</th><th class="rd-r">Amount</th><th class="rd-r">Paid</th><th>Status</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr><td colspan="7" class="rd-muted" style="text-align:center;padding:24px;"><?php echo $hasFilter ? 'No bills match these filters.' : 'No bills yet.'; ?></td></tr><?php endif; ?>
                    <?php foreach ($rows as $b):
                        $settled = in_array($b['payment_status'], ['PAID', 'WAIVED'], true);
                        $over = !$settled && !empty($b['due_date']) && substr($b['due_date'], 0, 10) < $today; ?>
                        <tr>
                            <td><span style="font-weight:600;"><?php echo e($b['student_name']); ?></span><div class="rd-muted rd-small"><?php echo e($b['student_code']); ?></div></td>
                            <td><?php echo e(billing_item_label($b)); ?><?php if (($b['deposit_status'] ?? '') === 'RETURNED'): ?><div class="rd-small" style="color:var(--danger-dark);">Deposit returned <?php echo e($rm((float)$b['deposit_returned_amount'])); ?></div><?php endif; ?></td>
                            <td style="white-space:nowrap;">
                                <?php if (!empty($b['paid_on'])): ?>
                                    <?php echo e(date('j M Y', strtotime($b['paid_on']))); ?>
                                    <?php if ((int)$b['payment_count'] > 1): ?><div class="rd-muted rd-small">latest of <?php echo (int)$b['payment_count']; ?> payments</div><?php endif; ?>
                                <?php else: ?>
                                    <span class="rd-muted"><?php echo $b['payment_status'] === 'WAIVED' ? '—' : 'Not paid yet'; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="rd-r"><?php echo e($rm((float)$b['amount_due'])); ?></td>
                            <td class="rd-r"><?php echo e($rm((float)$b['amount_paid'])); ?></td>
                            <td><?php echo status_pill($b['payment_status']); ?><?php if ($over): ?> <span class="rd-tag rd-tag-bad">Overdue</span><?php endif; ?></td>
                            <td class="rd-r" style="white-space:nowrap;">
                                <a class="rd-link" href="view.php?id=<?php echo (int)$b['id']; ?>">View</a>
                                <?php if (can('edit', 'module_billing')): ?><a class="rd-link" href="edit.php?id=<?php echo (int)$b['id']; ?>">Edit</a><?php endif; ?>
                                <?php if (!$settled && can('create', 'module_billing')): ?><a class="rd-link" href="record-payment.php?id=<?php echo (int)$b['id']; ?>" style="color:var(--rd-ok-fg);">Record</a><?php endif; ?>
                                <?php if ($canDeleteBills): ?>
                                    <form method="post" action="delete.php" style="display:inline;" onsubmit="return confirm('Permanently delete this bill? This also removes its payments, proof uploads and any credits it granted. This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="id" value="<?php echo (int)$b['id']; ?>">
                                        <button type="submit" class="rd-link rd-link-red">Delete</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
                <div class="rd-row rd-small" style="gap:6px 14px;border-top:1px solid var(--border-light);padding-top:12px;">
                    <span class="rd-muted">Create unpaid bills:</span>
                    <a href="generate-packages.php">Bill packages</a>
                    <a href="first-invoice.php">New student's first bill</a>
                    <a href="generate.php">Bill a whole class</a>
                </div>
            </section>

        <?php elseif ($tab === 'receipts'): ?>
            <section class="rd-card" style="padding:14px 18px;">
            <form method="get" class="rd-filters" style="margin:4px 0 14px;">
                <input type="hidden" name="tab" value="receipts">
                <div class="rd-field"><label for="fq">Student</label><input id="fq" name="q" class="rd-input" placeholder="Student code or name" value="<?php echo e($fq); ?>"></div>
                <div class="rd-field"><label for="ff">Paid from</label><input id="ff" type="date" name="from" class="rd-input" value="<?php echo e($from); ?>"></div>
                <div class="rd-field"><label for="ft">To</label><input id="ft" type="date" name="to" class="rd-input" value="<?php echo e($to); ?>"></div>
                <div class="rd-row"><button type="submit" class="rd-btn rd-btn-dark">Filter</button><?php if ($hasFilter): ?><a class="rd-link" href="?tab=receipts">Clear</a><?php endif; ?></div>
            </form>
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:760px;">
                    <thead><tr><th>Receipt</th><th>Date</th><th>Student</th><th>For</th><th>Method</th><th class="rd-r">Amount</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr><td colspan="7" class="rd-muted" style="text-align:center;padding:24px;"><?php echo $hasFilter ? 'No payments match these filters.' : 'No payments yet.'; ?></td></tr><?php endif; ?>
                    <?php foreach ($rows as $t): ?>
                        <tr>
                            <td><a href="<?php echo e(receipt_url((int)$t['id'])); ?>" target="_blank" rel="noopener"><?php echo e(function_exists('receipt_number') ? receipt_number((int)$t['id']) : '#' . (int)$t['id']); ?></a></td>
                            <td style="white-space:nowrap;"><?php echo e(date('j M Y', strtotime($t['payment_date']))); ?></td>
                            <td><?php echo e($t['student_name']); ?></td>
                            <td><?php echo e(billing_item_label($t)); ?></td>
                            <td><?php echo e($methodLabel($t['payment_method'])); ?><?php echo $t['reference_no'] ? '<div class="rd-muted rd-small">' . e($t['reference_no']) . '</div>' : ''; ?></td>
                            <td class="rd-r" style="font-weight:600;<?php echo (float)$t['amount'] < 0 ? 'color:var(--danger-dark);' : ''; ?>"><?php echo e($rm((float)$t['amount'])); ?></td>
                            <td class="rd-r" style="white-space:nowrap;"><?php if ((float)$t['amount'] > 0): ?><a class="rd-link" href="official-receipt.php?id=<?php echo (int)$t['id']; ?>" target="_blank" rel="noopener">Official receipt</a> · <?php endif; ?><a class="rd-link" href="view.php?id=<?php echo (int)$t['student_class_payment_id']; ?>">Bill</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
                <div class="rd-muted rd-small" style="margin-top:6px;">To delete a payment, open its bill — deleting a payment that added credits takes those credits back. <a href="transactions.php">Search all payments →</a></div>
            </section>

        <?php elseif ($tab === 'deposits'): ?>
            <section class="rd-card" style="padding:14px 18px;">
            <form method="get" class="rd-filters" style="margin:4px 0 14px;">
                <input type="hidden" name="tab" value="deposits">
                <div class="rd-field"><label for="fq">Student</label><input id="fq" name="q" class="rd-input" placeholder="Student code or name" value="<?php echo e($fq); ?>"></div>
                <div class="rd-field"><label for="ff">Collected from</label><input id="ff" type="date" name="from" class="rd-input" value="<?php echo e($from); ?>"></div>
                <div class="rd-field"><label for="ft">To</label><input id="ft" type="date" name="to" class="rd-input" value="<?php echo e($to); ?>"></div>
                <div class="rd-row"><button type="submit" class="rd-btn rd-btn-dark">Filter</button><?php if ($hasFilter): ?><a class="rd-link" href="?tab=deposits">Clear</a><?php endif; ?></div>
            </form>
                <div class="rd-table-wrap"><table class="rd-table" style="min-width:640px;">
                    <thead><tr><th>Student</th><th>Status</th><th>Held since</th><th class="rd-r">Amount</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$rows): ?><tr><td colspan="5" class="rd-muted" style="text-align:center;padding:24px;"><?php echo $hasFilter ? 'No deposits match these filters.' : 'No deposits held.'; ?></td></tr><?php endif; ?>
                    <?php foreach ($rows as $d): $left = $d['student_status'] !== 'ACTIVE'; ?>
                        <tr>
                            <td><a href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$d['student_id']; ?>&tab=payments" style="font-weight:600;"><?php echo e($d['student_name']); ?></a><div class="rd-muted rd-small"><?php echo e($d['student_code']); ?></div></td>
                            <td><span class="rd-tag <?php echo $left ? 'rd-tag-warn' : 'rd-tag-ok'; ?>"><?php echo $left ? 'No longer active' : 'Active'; ?></span></td>
                            <td><?php echo e(friendly_date($d['collected_at'])); ?></td>
                            <td class="rd-r"><?php echo e($rm((float)$d['amount'])); ?></td>
                            <td class="rd-r"><?php if (can('edit', 'module_billing')): ?><a class="rd-btn <?php echo $left ? 'rd-btn-primary' : 'rd-btn-ghost'; ?> rd-btn-sm" href="return-deposit.php?id=<?php echo (int)$d['id']; ?>">Return</a><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
                <div class="rd-muted rd-small" style="margin-top:6px;">Students who are no longer active are listed first.</div>
            </section>

        <?php else: ?>
            <section class="rd-card rd-stack" style="gap:12px;">
                <div class="rd-row"><span class="rd-tag rd-tag-warn">To discuss</span><span class="rd-muted">Do we still need this? It sends one bill to every student in a class (the old "Class Billing"). For one student, use Take payment or the bills below.</span></div>
                <div class="rd-row">
                    <a class="rd-btn rd-btn-primary" href="generate.php">Bill a whole class</a>
                    <a class="rd-btn rd-btn-ghost" href="generate-packages.php">Bill packages (unpaid)</a>
                    <a class="rd-btn rd-btn-ghost" href="first-invoice.php">New student's first bill</a>
                </div>
            </section>
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
