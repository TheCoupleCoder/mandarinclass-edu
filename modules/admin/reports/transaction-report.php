<?php
/**
 * Transaction Report — every cash movement in a period, split by fee category.
 *
 * Also carries the invoice-side headline figures (invoiced / outstanding /
 * overdue / collection rate) that used to live on a separate billing report.
 * That page listed the same money per student from the accrual side and was
 * removed as a duplicate; only its aggregates are kept, as cards, so nothing
 * re-creates a second per-student money table. The cards read
 * student_class_payments — invoices — while the ledger below reads
 * payment_transactions — receipts. They are deliberately different sources and
 * will not tie to each other: an invoice raised this month may be paid next.
 */

require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/report_export.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_reports');
require_permission('view', 'module_reports');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_package_billing_columns($pdo); // DDL — package/fee columns on student_class_payments
ensure_fee_catalog_schema($pdo);      // DDL — fee_catalog, for the Registration/Material/Deposit split below
ensure_deposits_schema($pdo);         // DDL — student_deposits, for deposit returns below

$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? date('Y-m-t');
$studentId = $_GET['student_id'] ?? '';
$paymentMethod = $_GET['payment_method'] ?? '';
$branchId      = $_GET['branch_id'] ?? '';

// Branch admin: the branch filter is not theirs to widen — pin it to their own
// branch whatever the query string says, and offer only that one option below.
if (is_branch_scoped()) {
    // One of their branches (they pick it in the Branch box); the first by default.
    $mine = current_branch_ids();
    $branchId = (string)(in_array((int)$branchId, $mine, true) ? (int)$branchId : (int)($mine[0] ?? 0));
}

// '' | 'ONLINE' | 'PHYSICAL'. Anything else is treated as no filter.
$classType     = in_array($_GET['class_type'] ?? '', ['ONLINE', 'PHYSICAL'], true)
    ? $_GET['class_type'] : '';

$students = $pdo->query("
    SELECT s.id, s.student_code, u.full_name
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    ORDER BY u.full_name
")->fetchAll();

// Branches for the filter. Scoped through student_branches — the STUDENT's
// branch, not the class's — because one-time fees, package sales and deposits
// carry no class_id at all. Filtering on the class's branch would silently drop
// every registration, materials and deposit line out of the ledger.
$branches = selectable_branches($pdo);

// Built once and reused by both halves of the ledger (payments received and
// deposits returned) so the two can never disagree about what the filter means.
$branchWhere = $branchId !== ''
    ? " AND EXISTS (SELECT 1 FROM student_branches sb
                    WHERE sb.student_id = s.id AND sb.branch_id = :branch_id) "
    : '';

// Online vs physical comes from the STUDENT'S ENROLLED CLASSES, not from the
// billing row's own class_id. In this deployment billing is package/level
// based and scp.class_id is NULL on all 3,846 rows, so keying off it would
// classify every single payment as "no class" and the split would read 0 / 0
// forever. student_classes -> classes.is_online is the only link that can
// actually answer the question.
$classTypeWhere = '';
if ($classType === 'ONLINE') {
    $classTypeWhere = " AND EXISTS (SELECT 1 FROM student_classes sc_f
                                    INNER JOIN classes c_f ON sc_f.class_id = c_f.id
                                    WHERE sc_f.student_id = s.id AND c_f.is_online = 1) ";
} elseif ($classType === 'PHYSICAL') {
    $classTypeWhere = " AND EXISTS (SELECT 1 FROM student_classes sc_f
                                    INNER JOIN classes c_f ON sc_f.class_id = c_f.id
                                    WHERE sc_f.student_id = s.id AND c_f.is_online = 0) ";
}

// Reused by both halves of the ledger so the column and the filter agree.
$modeSelect = "
        EXISTS (SELECT 1 FROM student_classes sc_o
                INNER JOIN classes c_o ON sc_o.class_id = c_o.id
                WHERE sc_o.student_id = s.id AND c_o.is_online = 1) AS stu_online,
        EXISTS (SELECT 1 FROM student_classes sc_p
                INNER JOIN classes c_p ON sc_p.class_id = c_p.id
                WHERE sc_p.student_id = s.id AND c_p.is_online = 0) AS stu_physical,
";



/**
 * Invoice-side position for a period: what was billed, what has been settled
 * against it, and how much of the remainder has already passed its due date.
 * WAIVED lines are excluded from outstanding/overdue — nobody is chasing money
 * the school has already decided to forgo, and counting it would inflate the
 * follow-up figure.
 */
function fetch_invoice_totals(PDO $pdo, string $start, string $end): array
{
    // A branch admin sees their own branch's students only (billing is
    // scoped by the student's branch), like the rest of this report.
    $scope = [];
    $scopeSql = branch_scope_student_sql('scp.student_id', $scope);
    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(scp.amount_due), 0)  AS invoiced,
            COALESCE(SUM(scp.amount_paid), 0) AS collected,
            COALESCE(SUM(CASE WHEN scp.payment_status <> 'WAIVED'
                              THEN GREATEST(scp.amount_due - scp.amount_paid, 0) ELSE 0 END), 0) AS outstanding,
            COALESCE(SUM(CASE WHEN scp.payment_status <> 'WAIVED'
                               AND scp.due_date IS NOT NULL AND scp.due_date < CURDATE()
                              THEN GREATEST(scp.amount_due - scp.amount_paid, 0) ELSE 0 END), 0) AS overdue,
            COALESCE(SUM(CASE WHEN scp.payment_status <> 'WAIVED'
                               AND scp.due_date IS NOT NULL AND scp.due_date < CURDATE()
                               AND scp.amount_due > scp.amount_paid
                              THEN 1 ELSE 0 END), 0) AS overdue_count,
            COUNT(DISTINCT CASE WHEN scp.payment_status <> 'WAIVED' AND scp.amount_due > scp.amount_paid
                                THEN scp.student_id END) AS students_owing
        FROM student_class_payments scp
        WHERE scp.billing_period_start <= :end_date
          AND scp.billing_period_end   >= :start_date
          {$scopeSql}
    ");
    $stmt->execute(['start_date' => $start, 'end_date' => $end] + $scope);
    $row = $stmt->fetch() ?: [];

    $invoiced  = round((float)($row['invoiced'] ?? 0), 2);
    $collected = round((float)($row['collected'] ?? 0), 2);

    // 99.96% would display as "100.0%" next to a non-zero Outstanding card,
    // which reads as a reporting bug. Only a genuinely full collection is
    // allowed to show 100%.
    $rate = $invoiced > 0 ? ($collected / $invoiced) * 100 : 0.0;
    if ($rate > 99.9 && $collected < $invoiced) {
        $rate = 99.9;
    }

    return [
        'invoiced'        => $invoiced,
        'collected'       => $collected,
        'outstanding'     => round((float)($row['outstanding'] ?? 0), 2),
        'overdue'         => round((float)($row['overdue'] ?? 0), 2),
        'overdue_count'   => (int)($row['overdue_count'] ?? 0),
        'students_owing'  => (int)($row['students_owing'] ?? 0),
        'collection_rate' => $rate,
    ];
}

$invoiceTotals = fetch_invoice_totals($pdo, $startDate, $endDate);

// Deposit returns can put Deposit/Total into negative territory (cash out
// exceeded cash in for the period) — format that as "-RM200.00", not "RM-200.00".
function fmt_signed_rm(float $v): string
{
    return $v < 0 ? '-RM' . number_format(abs($v), 2) : 'RM' . number_format($v, 2);
}

// Each payment_transactions row is one real cash movement, already tied to a
// single fee_catalog category (or none, for class/package tuition) via
// student_class_payments — so it pivots cleanly into one bucket per row.
// Nothing here is grouped or estimated; every figure traces to one row's id.
$sql = "
    SELECT
        pt.id AS txn_id,
        pt.payment_date,
        pt.payment_method,
        pt.amount,
        pt.reference_no,
        pt.remarks,
        u.full_name AS student_name,
        s.student_code,
        scp.class_id,
        scp.package_id,
        c.is_online,
        " . $modeSelect . "
        " . billing_item_columns() . "
    FROM payment_transactions pt
    INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
    INNER JOIN students s ON scp.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    " . billing_item_joins() . "
    WHERE pt.payment_date >= :start_date
      AND pt.payment_date <  DATE_ADD(:end_date, INTERVAL 1 DAY)
    $branchWhere
    $classTypeWhere
";

$params = [
    'start_date' => $startDate,
    'end_date' => $endDate,
];

if ($studentId !== '') {
    $sql .= " AND s.id = :student_id ";
    $params['student_id'] = $studentId;
}

if ($paymentMethod !== '') {
    $sql .= " AND pt.payment_method = :payment_method ";
    $params['payment_method'] = $paymentMethod;
}

if ($branchId !== '') {
    $params['branch_id'] = $branchId;
}

$sql .= " ORDER BY pt.payment_date DESC, pt.id DESC ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Deposit returns are a separate cash movement — money going back OUT to the
// student — tracked on student_deposits, not payment_transactions. Pulled
// separately and merged below as negative Deposit-bucket rows so the report
// shows the full deposit lifecycle: received, then later returned.
$returnsSql = "
    SELECT
        sd.id AS deposit_id,
        sd.returned_at AS event_date,
        sd.returned_amount AS amount,
        sd.returned_method AS payment_method,
        sd.note AS return_note,
        u.full_name AS student_name,
        s.student_code,
        scp.class_id,
        scp.package_id,
        c.is_online,
        " . $modeSelect . "
        " . billing_item_columns() . "
    FROM student_deposits sd
    INNER JOIN students s ON sd.student_id = s.id
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN student_class_payments scp ON sd.student_class_payment_id = scp.id
    " . billing_item_joins() . "
    WHERE sd.status = 'RETURNED'
      AND sd.returned_at >= :start_date
      AND sd.returned_at <  DATE_ADD(:end_date, INTERVAL 1 DAY)
    $branchWhere
    $classTypeWhere
";

$returnsParams = [
    'start_date' => $startDate,
    'end_date' => $endDate,
];

if ($branchId !== '') {
    $returnsParams['branch_id'] = $branchId;
}

if ($studentId !== '') {
    $returnsSql .= " AND s.id = :student_id ";
    $returnsParams['student_id'] = $studentId;
}

if ($paymentMethod !== '') {
    $returnsSql .= " AND sd.returned_method = :payment_method ";
    $returnsParams['payment_method'] = $paymentMethod;
}

$returnsStmt = $pdo->prepare($returnsSql);
$returnsStmt->execute($returnsParams);
$returnRows = $returnsStmt->fetchAll();

// Pivot each transaction's amount into its category column. fee_category is
// only set for one-time fee_catalog charges; a class/package tuition line has
// no fee_category, so it falls into "fee" instead.
$categoryColumn = [
    'REGISTRATION' => 'registration',
    'MATERIALS'    => 'material',
    'DEPOSIT'      => 'deposit',
];

$report = [];
$totals = ['fee' => 0.0, 'deposit' => 0.0, 'registration' => 0.0, 'material' => 0.0, 'other' => 0.0, 'total' => 0.0];

foreach ($rows as $row) {
    $amount = (float)$row['amount'];
    $bucket = $categoryColumn[$row['fee_category'] ?? ''] ?? (empty($row['fee_category']) ? 'fee' : 'other');

    $line = ['fee' => 0.0, 'deposit' => 0.0, 'registration' => 0.0, 'material' => 0.0, 'other' => 0.0];
    $line[$bucket] = $amount;

    $classMode = txn_class_mode($row);

    $report[] = [
        'student_name'   => $row['student_name'],
        'student_code'   => $row['student_code'],
        'date'           => $row['payment_date'],
        'payment_method' => $row['payment_method'],
        'reference_no'   => $row['reference_no'],
        'remarks'        => $row['remarks'],
        'item_label'     => billing_item_label($row),
        'class_mode'     => $classMode,
        'total'          => $amount,
    ] + $line;

    foreach ($line as $k => $v) {
        $totals[$k] += $v;
    }
    $totals['total'] += $amount;
}

// Deposit returns — always the Deposit bucket, always negative (cash out).
foreach ($returnRows as $row) {
    $amount = -1 * (float)$row['amount'];
    $line = ['fee' => 0.0, 'deposit' => $amount, 'registration' => 0.0, 'material' => 0.0, 'other' => 0.0];

    $classMode = txn_class_mode($row);

    $noteText = trim((string)($row['return_note'] ?? ''));
    $remarks = 'Deposit returned' . ($noteText !== '' ? ' — ' . $noteText : '');

    $report[] = [
        'student_name'   => $row['student_name'],
        'student_code'   => $row['student_code'],
        'date'           => $row['event_date'],
        'payment_method' => $row['payment_method'],
        'reference_no'   => null,
        'remarks'        => $remarks,
        'item_label'     => billing_item_label($row),
        'class_mode'     => $classMode,
        'total'          => $amount,
    ] + $line;

    foreach ($line as $k => $v) {
        $totals[$k] += $v;
    }
    $totals['total'] += $amount;
}

/**
 * How to label this row's class type.
 *
 * Prefers the billing row's own class when it has one (most precise), and
 * otherwise falls back to what the student is enrolled in. A student in both an
 * online and an in-centre class is "Mixed" rather than being silently counted
 * on one side.
 */
function txn_class_mode(array $row): string
{
    if (!empty($row['class_id'])) {
        return $row['is_online'] ? 'Online' : 'Physical';
    }
    $online   = !empty($row['stu_online']);
    $physical = !empty($row['stu_physical']);
    if ($online && $physical) { return 'Mixed'; }
    if ($online)   { return 'Online'; }
    if ($physical) { return 'Physical'; }
    return 'No class';
}

// Online vs physical split of the ledger ABOVE — computed from $report rather
// than with another query, so it automatically honours every filter (including
// the branch and class-type ones) and can never drift from the table it sits
// over. Rows with no class at all — package sales, registration and deposit
// lines — land in "unassigned", which is shown only when it is non-zero so the
// usual case stays a clean two-column split.
// Payments vs refunds, for the Collected card's subtext. A deposit going back
// out is not a payment, so it is counted separately rather than inflating the
// "N payments" figure.
$ledgerCount = 0;
$refundCount = 0;
foreach ($report as $_c) {
    if ((float)$_c['total'] < 0) { $refundCount++; } else { $ledgerCount++; }
}

$modeSplit = [
    'Online'   => ['total' => 0.0, 'count' => 0],
    'Physical' => ['total' => 0.0, 'count' => 0],
    'Mixed'    => ['total' => 0.0, 'count' => 0],
    'Other'    => ['total' => 0.0, 'count' => 0],
];
foreach ($report as $_r) {
    $bucket = isset($modeSplit[$_r['class_mode']]) ? $_r['class_mode'] : 'Other';
    $modeSplit[$bucket]['total'] += (float)$_r['total'];
    $modeSplit[$bucket]['count']++;
}

// Merge received payments and deposit returns into one chronological ledger.
usort($report, static function (array $a, array $b): int {
    return strcmp($b['date'], $a['date']);
});

// Category filter — e.g. "just the deposit activity" (both received and
// returned, since a return still lives in the deposit bucket as a negative).
// Applied after the merge so it covers both sources, and before the chart/CSV/
// table below so all three stay consistent with each other.
$categoryLabels = [
    'fee'          => 'Fee',
    'deposit'      => 'Deposit',
    'registration' => 'Registration',
    'material'     => 'Material',
    'other'        => 'Other',
];
$category = $_GET['category'] ?? '';

if ($category !== '' && isset($categoryLabels[$category])) {
    $report = array_values(array_filter($report, static function (array $r) use ($category): bool {
        return ($r[$category] ?? 0) != 0;
    }));

    $totals = ['fee' => 0.0, 'deposit' => 0.0, 'registration' => 0.0, 'material' => 0.0, 'other' => 0.0, 'total' => 0.0];
    foreach ($report as $r) {
        foreach (['fee', 'deposit', 'registration', 'material', 'other'] as $k) {
            $totals[$k] += $r[$k];
        }
        $totals['total'] += $r['total'];
    }
}

// Slim per-transaction payload for the trend chart — bucketed into week/month/year
// client-side so switching the view doesn't need a round trip.
$chartRows = array_map(static function (array $r): array {
    return [
        // Date only. The chart buckets by week/month/year, so the time is noise
        // to it — and payment_date became a DATETIME, which the browser cannot
        // parse once 'T00:00:00' is appended to it (see bucketKey below).
        'date'         => substr((string)$r['date'], 0, 10),
        'fee'          => round($r['fee'], 2),
        'deposit'      => round($r['deposit'], 2),
        'registration' => round($r['registration'], 2),
        'material'     => round($r['material'], 2),
        'other'        => round($r['other'], 2),
    ];
}, $report);

$studentLabel = 'All Students';
foreach ($students as $st) {
    if ((string)$studentId === (string)$st['id']) {
        $studentLabel = $st['full_name'] . ' (' . $st['student_code'] . ')';
    }
}

$reportFilters = [
    'Date Range'   => date('d M Y', strtotime($startDate)) . ' – ' . date('d M Y', strtotime($endDate)),
    'Student'      => $studentLabel,
    'Category'     => $category !== '' && isset($categoryLabels[$category]) ? $categoryLabels[$category] : 'All Categories',
    'Payment Type' => $paymentMethod !== '' ? ucwords(strtolower(str_replace('_', ' ', $paymentMethod))) : 'All',
];

if (($_GET['export'] ?? '') === 'excel') {
    report_send_excel('transaction-report_' . $startDate . '_to_' . $endDate, [
        'title'   => 'Transaction Report',
        'filters' => $reportFilters,
        'columns' => [
            ['label' => 'Student',                'key' => 'student_name',   'type' => 'text',  'width' => 26],
            ['label' => 'Student ID',             'key' => 'student_code',   'type' => 'text',  'width' => 14],
            ['label' => 'Transaction Date',       'key' => 'date',           'type' => 'datetime', 'width' => 20],
            ['label' => 'Payment Type',           'key' => 'payment_method', 'type' => 'text',  'width' => 16],
            ['label' => 'Receipt / Bank Ref No.', 'key' => 'reference_no',   'type' => 'text',  'width' => 20],
            ['label' => 'Fee',                    'key' => 'fee',            'type' => 'money', 'width' => 14],
            ['label' => 'Deposit',                'key' => 'deposit',        'type' => 'money', 'width' => 14],
            ['label' => 'Registration',           'key' => 'registration',   'type' => 'money', 'width' => 14],
            ['label' => 'Material',               'key' => 'material',       'type' => 'money', 'width' => 14],
            ['label' => 'Other',                  'key' => 'other',          'type' => 'money', 'width' => 14],
            ['label' => 'Total',                  'key' => 'total',          'type' => 'money', 'width' => 15],
            ['label' => 'Class',                  'key' => 'class_mode',     'type' => 'text',  'width' => 12],
            ['label' => 'Billed Item',            'key' => 'item_label',     'type' => 'text',  'width' => 32],
            ['label' => 'Remarks',                'key' => 'remarks',        'type' => 'text',  'width' => 32],
        ],
        'rows'   => $report,
        'totals' => [
            'fee'          => $totals['fee'],
            'deposit'      => $totals['deposit'],
            'registration' => $totals['registration'],
            'material'     => $totals['material'],
            'other'        => $totals['other'],
            'total'        => $totals['total'],
        ],
    ]);
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="transaction-report_' . $startDate . '_to_' . $endDate . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM — without it, Excel assumes Windows-1252 and
                                   // mangles multi-byte characters like "—" into "â€”"

    // $escape is passed explicitly: PHP 8.4+ deprecates relying on its default,
    // and the notice would be written straight into the downloaded file. '' is
    // also the correct value for Excel — backslash escaping is not RFC 4180 CSV.
    $csv = static function (array $fields) use ($out): void {
        fputcsv($out, $fields, ',', '"', '');
    };

    $csv(['Student', 'Student ID', 'Transaction Date', 'Payment Type', 'Receipt / Bank Ref No.', 'Fee', 'Deposit', 'Registration', 'Material', 'Other', 'Total', 'Class', 'Billed Item', 'Remarks']);
    foreach ($report as $r) {
        $csv([
            $r['student_name'], $r['student_code'], $r['date'], $r['payment_method'], $r['reference_no'],
            number_format($r['fee'], 2, '.', ''), number_format($r['deposit'], 2, '.', ''),
            number_format($r['registration'], 2, '.', ''), number_format($r['material'], 2, '.', ''),
            number_format($r['other'], 2, '.', ''), number_format($r['total'], 2, '.', ''),
            $r['class_mode'], $r['item_label'], $r['remarks'],
        ]);
    }
    $csv(['', '', '', 'TOTAL', '',
        number_format($totals['fee'], 2, '.', ''), number_format($totals['deposit'], 2, '.', ''),
        number_format($totals['registration'], 2, '.', ''), number_format($totals['material'], 2, '.', ''),
        number_format($totals['other'], 2, '.', ''), number_format($totals['total'], 2, '.', ''),
        '', '', '',
    ]);
    fclose($out);
    exit;
}

// Table pagination — totals, the chart, and the exports above all read the full
// $report; only the on-screen table is sliced to a page. The printed/PDF copy
// takes the full list too: a report that silently stops at row 30 is worse than
// no report.
$isPrint = report_is_print_mode();
$perPage = 30;
$total = count($report);
$totalPages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedReport = $isPrint ? $report : array_slice($report, ($page - 1) * $perPage, $perPage);

$pageTitle = 'Money Report';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Money Report</h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <?php echo report_print_head('Money Report — Payments & billing', $reportFilters); ?>
        <?php $reportTab = 'payments'; require __DIR__ . '/../../../includes/partials/money_report_tabs.php'; ?>

        <!-- Three cards, all covering the SAME period as everything else on the
             page. There used to be a six-card "this month / this year" row here
             whose numbers disagreed with the table below it by design — which is
             why it could read RM0.00 while the table showed a full month. The
             per-category split it carried was never lost: the table's Total row
             breaks out Fee / Deposit / Registration / Material for this range. -->
        <h2 class="section-heading"><?php echo e(date('d M Y', strtotime($startDate))); ?> to <?php echo e(date('d M Y', strtotime($endDate))); ?></h2>
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Collected</h3>
                <div class="number"><?php echo fmt_signed_rm($totals['total']); ?></div>
                <p class="muted-text">
                    <?php echo number_format($ledgerCount); ?> payment<?php echo $ledgerCount === 1 ? '' : 's'; ?><?php if ($refundCount > 0): ?>, <?php echo number_format($refundCount); ?> refunded<?php endif; ?>
                </p>
            </div>
            <div class="dashboard-card<?php echo $invoiceTotals['overdue'] > 0 ? ' rep-card-warn' : ''; ?>">
                <h3>Outstanding</h3>
                <div class="number">RM<?php echo number_format($invoiceTotals['outstanding'], 2); ?></div>
                <p class="muted-text">
                    <?php echo number_format($invoiceTotals['students_owing']); ?> student<?php echo $invoiceTotals['students_owing'] === 1 ? '' : 's'; ?>
                    <?php if ($invoiceTotals['overdue'] > 0): ?>
                        · RM<?php echo number_format($invoiceTotals['overdue'], 2); ?> overdue
                    <?php endif; ?>
                </p>
            </div>
            <div class="dashboard-card">
                <h3>Collection Rate</h3>
                <div class="number"><?php echo number_format($invoiceTotals['collection_rate'], 1); ?>%</div>
                <p class="muted-text">RM<?php echo number_format($invoiceTotals['collected'], 2); ?> of RM<?php echo number_format($invoiceTotals['invoiced'], 2); ?> billed</p>
            </div>
        </div>

        <!-- One line rather than its own row of cards: it is a breakdown of the
             Collected figure above, not a separate headline. -->
        <p class="muted-text" style="margin:10px 0 20px;font-size:13px;">
            <strong>By class type:</strong>
            Online RM<?php echo number_format($modeSplit['Online']['total'], 2); ?>
            · Physical RM<?php echo number_format($modeSplit['Physical']['total'], 2); ?>
            <?php if ($modeSplit['Mixed']['count'] > 0): ?>
                · Mixed RM<?php echo number_format($modeSplit['Mixed']['total'], 2); ?>
            <?php endif; ?>
            <?php if ($modeSplit['Other']['count'] > 0): ?>
                · Not in a class RM<?php echo number_format($modeSplit['Other']['total'], 2); ?>
            <?php endif; ?>
            <br>
            <!-- Separate sentence, and about the other two cards: Outstanding and
                 Collection Rate are invoice-side, the Collected card is cash-side,
                 and running the two together as one clause read as if the caveat
                 applied to the class split. -->
            Outstanding and collection rate cover what was <em>billed</em> in this range, so they
            will not tie exactly to what was received.
        </p>

        <div class="content-card txn-chart" data-chart-rows='<?php echo json_encode($chartRows, JSON_NUMERIC_CHECK); ?>'>
            <div class="page-title-row">
                <h2>Trend</h2>
                <div class="txn-chart-range" role="group" aria-label="Chart time grouping">
                    <button type="button" class="txn-chart-range-btn" data-bucket="week">Week</button>
                    <button type="button" class="txn-chart-range-btn is-active" data-bucket="month">Month</button>
                    <button type="button" class="txn-chart-range-btn" data-bucket="year">Year</button>
                </div>
            </div>
            <p class="muted-text">Trend of the transactions above, one line per fee category, grouped by the selected period. Adjust the date filter below to widen the range this covers.</p>

            <div class="txn-chart-legend" role="group" aria-label="Toggle fee categories on the chart"></div>
            <div class="txn-chart-scroll">
                <svg class="txn-chart-svg" role="img" aria-label="Transaction trend by period, one line per fee category"></svg>
            </div>
            <div class="txn-chart-tooltip" hidden></div>
            <p class="txn-chart-empty muted-text" hidden>No transactions in this range to chart.</p>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Transactions</h2>
                    <p class="muted-text">Every cash movement in the selected range, split by fee category.</p>
                </div>
                <?php echo report_toolbar(); ?>
            </div>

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
                    <label>Student</label>
                    <select name="student_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Students</option>
                        <?php foreach ($students as $st): ?>
                            <option value="<?php echo e($st['id']); ?>" <?php echo (string)$studentId === (string)$st['id'] ? 'selected' : ''; ?>>
                                <?php echo e($st['full_name']); ?> (<?php echo e($st['student_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Branch</label>
                    <select name="branch_id" class="filter-input" onchange="this.form.submit()">
                        <?php if (!is_branch_scoped()): ?>
                        <option value="">All Branches</option>
                        <?php endif; ?>
                        <?php foreach ($branches as $br): ?>
                            <option value="<?php echo e($br['id']); ?>" <?php echo (string)$branchId === (string)$br['id'] ? 'selected' : ''; ?>>
                                <?php echo e($br['branch_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Class Type</label>
                    <select name="class_type" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="ONLINE"<?php echo $classType === 'ONLINE' ? ' selected' : ''; ?>>Online only</option>
                        <option value="PHYSICAL"<?php echo $classType === 'PHYSICAL' ? ' selected' : ''; ?>>Physical only</option>
                    </select>
                </div>

                <div>
                    <label>Category</label>
                    <select name="category" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Categories</option>
                        <?php foreach ($categoryLabels as $catKey => $catLabel): ?>
                            <option value="<?php echo e($catKey); ?>" <?php echo $category === $catKey ? 'selected' : ''; ?>>
                                <?php echo e($catLabel); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Payment Type</label>
                    <select name="payment_method" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <?php foreach (['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET', 'OTHER'] as $method): ?>
                            <option value="<?php echo $method; ?>" <?php echo $paymentMethod === $method ? 'selected' : ''; ?>>
                                <?php echo ucwords(strtolower(str_replace('_', ' ', $method))); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>

                <div class="self-end">
                    <?php // Kept alongside the Excel button — some accounting packages import CSV only. ?>
                    <a class="report-export-btn" href="?<?php echo e(http_build_query(array_merge($_GET, ['export' => 'csv']))); ?>">Export CSV</a>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Student ID</th>
                        <th>Date</th>
                        <th>Payment Type</th>
                        <th>Receipt / Bank Ref No.</th>
                        <th>Fee</th>
                        <th>Deposit</th>
                        <th>Registration</th>
                        <th>Material</th>
                        <th>Other</th>
                        <th>Total</th>
                        <th>Class</th>
                        <th>Remarks</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($report)): ?>
                        <tr>
                            <td data-label="" colspan="13">No transactions found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($pagedReport as $r): ?>
                        <tr>
                            <td data-label="Student"><?php echo e($r['student_name']); ?></td>
                            <td data-label="Student ID"><?php echo e($r['student_code']); ?></td>
                            <td data-label="Date" style="white-space:nowrap;"><?php echo e(format_datetime_smart($r['date'])); ?></td>
                            <td data-label="Payment Type"><?php echo e(ucwords(strtolower(str_replace('_', ' ', $r['payment_method'])))); ?></td>
                            <td data-label="Receipt / Bank Ref No."><?php echo $r['reference_no'] !== '' && $r['reference_no'] !== null ? e($r['reference_no']) : '—'; ?></td>
                            <td data-label="Fee"><?php echo $r['fee'] > 0 ? 'RM' . number_format($r['fee'], 2) : '—'; ?></td>
                            <td data-label="Deposit"><?php echo $r['deposit'] != 0 ? fmt_signed_rm($r['deposit']) : '—'; ?></td>
                            <td data-label="Registration"><?php echo $r['registration'] > 0 ? 'RM' . number_format($r['registration'], 2) : '—'; ?></td>
                            <td data-label="Material"><?php echo $r['material'] > 0 ? 'RM' . number_format($r['material'], 2) : '—'; ?></td>
                            <td data-label="Other"><?php echo $r['other'] > 0 ? 'RM' . number_format($r['other'], 2) : '—'; ?></td>
                            <td data-label="Total"><strong><?php echo fmt_signed_rm($r['total']); ?></strong></td>
                            <td data-label="Class"><?php echo e($r['class_mode']); ?></td>
                            <td data-label="Remarks"><?php echo $r['remarks'] !== '' && $r['remarks'] !== null ? e($r['remarks']) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if (!empty($report)): ?>
                    <tfoot>
                        <tr>
                            <td colspan="5"><strong>Total</strong></td>
                            <td><strong>RM<?php echo number_format($totals['fee'], 2); ?></strong></td>
                            <td><strong><?php echo fmt_signed_rm($totals['deposit']); ?></strong></td>
                            <td><strong>RM<?php echo number_format($totals['registration'], 2); ?></strong></td>
                            <td><strong>RM<?php echo number_format($totals['material'], 2); ?></strong></td>
                            <td><strong>RM<?php echo number_format($totals['other'], 2); ?></strong></td>
                            <td><strong><?php echo fmt_signed_rm($totals['total']); ?></strong></td>
                            <td></td>
                            <td></td>
                        </tr>
                    </tfoot>
                    <?php endif; ?>
                </table>
            </div>

            <?php if (!$isPrint): ?>
                <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
            <?php endif; ?>
        </div>
    </div>

<style>
.txn-chart-range {
    display: flex;
    gap: 4px;
    background: var(--input-bg);
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 3px;
}
.txn-chart-range-btn {
    border: none;
    background: transparent;
    color: var(--text-muted);
    font-size: 13px;
    font-weight: 600;
    padding: 5px 14px;
    border-radius: 6px;
    cursor: pointer;
}
.txn-chart-range-btn:hover { color: var(--text-body); }
.txn-chart-range-btn.is-active { background: var(--primary); color: #fff; }
.txn-chart-range-btn:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }

.txn-chart-legend {
    display: flex;
    flex-wrap: wrap;
    gap: 16px;
    margin: 14px 0 8px;
}
.txn-chart-legend-item {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 13px;
    color: var(--text-body);
    background: transparent;
    border: none;
    padding: 3px 6px;
    margin: -3px -6px;
    border-radius: 6px;
    cursor: pointer;
}
.txn-chart-legend-item:hover { background: var(--input-bg); }
.txn-chart-legend-item:focus-visible { outline: 2px solid var(--primary); outline-offset: 1px; }
.txn-chart-legend-item.is-off { color: var(--text-muted); text-decoration: line-through; }
.txn-chart-legend-item.is-off .txn-chart-legend-swatch { opacity: 0.3; }
.txn-chart-legend-swatch { width: 11px; height: 11px; border-radius: 3px; flex: none; }

.txn-chart-scroll { overflow-x: auto; }
.txn-chart-svg { display: block; }
.txn-chart-svg text { font-family: inherit; }

.txn-chart-tooltip {
    position: fixed;
    z-index: 50;
    pointer-events: none;
    background: var(--text-main);
    color: #fff;
    font-size: 12.5px;
    line-height: 1.5;
    padding: 8px 11px;
    border-radius: 6px;
    box-shadow: 0 6px 18px rgba(0,0,0,.22);
    max-width: 220px;
}
.txn-chart-tooltip strong { display: block; font-size: 12px; opacity: .8; margin-bottom: 2px; }
.txn-chart-tooltip .tt-row { display: flex; align-items: center; gap: 6px; white-space: nowrap; }
.txn-chart-tooltip .tt-dot { width: 8px; height: 8px; border-radius: 50%; flex: none; }
.txn-chart-tooltip .tt-val { margin-left: auto; padding-left: 12px; font-variant-numeric: tabular-nums; }
</style>



<script>
(function () {
    var root = document.querySelector('.txn-chart');
    if (!root) return;

    var rows = JSON.parse(root.dataset.chartRows || '[]');
    var svg = root.querySelector('.txn-chart-svg');
    var scroller = root.querySelector('.txn-chart-scroll'); // measured to size the plot to the card
    var legendEl = root.querySelector('.txn-chart-legend');
    var tooltip = root.querySelector('.txn-chart-tooltip');
    var emptyEl = root.querySelector('.txn-chart-empty');
    var buttons = root.querySelectorAll('.txn-chart-range-btn');

    // Ink tokens — this app's own validated text colors (not a generic gray),
    // so axis/labels stay readable against the card surface (#fffaf5).
    var INK_STRONG = '#3f2416';  // matches --text-body
    var INK_MUTED  = '#6d584a';  // matches --text-muted (6.4:1 on #fffaf5)
    var GRID       = '#e8ddd3';  // matches --border-light — structural, not text
    var SURFACE    = '#fffaf5';  // matches --card-bg — used for the marker ring

    // Fixed categorical order + hues — never reassigned, never cycled.
    var SERIES = [
        { key: 'fee',          label: 'Fee',          color: '#2a78d6' },
        { key: 'deposit',      label: 'Deposit',      color: '#eb6834' },
        { key: 'registration', label: 'Registration', color: '#1baf7a' },
        { key: 'material',     label: 'Material',     color: '#eda100' },
        { key: 'other',        label: 'Other',        color: '#e87ba4' }
    ];

    var hiddenSeries = {}; // key -> true when toggled off; persists across re-renders

    legendEl.innerHTML = SERIES.map(function (s) {
        return '<button type="button" class="txn-chart-legend-item" data-key="' + s.key + '" aria-pressed="true">'
            + '<span class="txn-chart-legend-swatch" style="background:' + s.color + '"></span>' + s.label
            + '</button>';
    }).join('');

    legendEl.querySelectorAll('.txn-chart-legend-item').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = btn.dataset.key;
            if (hiddenSeries[key]) {
                delete hiddenSeries[key];
                btn.classList.remove('is-off');
                btn.setAttribute('aria-pressed', 'true');
            } else {
                hiddenSeries[key] = true;
                btn.classList.add('is-off');
                btn.setAttribute('aria-pressed', 'false');
            }
            render(currentBucket);
        });
    });

    function pad2(n) { return n < 10 ? '0' + n : '' + n; }

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    // ISO week (Mon–Sun) containing d, plus its own Monday/Sunday for the label —
    // "Wk 17" tells you nothing; the actual date range does.
    function isoWeek(d) {
        var date = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
        var day = date.getUTCDay() || 7;
        date.setUTCDate(date.getUTCDate() + 4 - day); // Thursday of this ISO week
        var yearStart = new Date(Date.UTC(date.getUTCFullYear(), 0, 1));
        var week = Math.ceil((((date - yearStart) / 86400000) + 1) / 7);
        var monday = new Date(date); monday.setUTCDate(date.getUTCDate() - 3);
        var sunday = new Date(date); sunday.setUTCDate(date.getUTCDate() + 3);
        return { year: date.getUTCFullYear(), week: week, monday: monday, sunday: sunday };
    }

    function weekLabel(monday, sunday) {
        var mLabel = MONTHS[monday.getUTCMonth()] + ' ' + monday.getUTCDate();
        if (monday.getUTCMonth() === sunday.getUTCMonth()) {
            return mLabel + '–' + sunday.getUTCDate(); // Apr 20–26
        }
        return mLabel + '–' + MONTHS[sunday.getUTCMonth()] + ' ' + sunday.getUTCDate(); // Apr 28–May 4
    }

    function bucketKey(dateStr, bucketBy) {
        // Take only the leading YYYY-MM-DD. The payload sends a bare date, but a
        // full "2026-08-19 11:00:00" would otherwise become the unparseable
        // "2026-08-19 11:00:00T00:00:00" and every point would drop out as an
        // Invalid Date — silently, since NaN just fails to plot.
        var dayOnly = String(dateStr).slice(0, 10);
        var d = new Date(dayOnly + 'T00:00:00');
        if (isNaN(d)) { return null; }
        if (bucketBy === 'year') {
            var y = d.getFullYear();
            return { key: '' + y, label: '' + y, order: y };
        }
        if (bucketBy === 'month') {
            var ym = d.getFullYear() + '-' + pad2(d.getMonth() + 1);
            var label = d.toLocaleDateString(undefined, { month: 'short', year: 'numeric' });
            return { key: ym, label: label, order: d.getFullYear() * 12 + d.getMonth() };
        }
        var w = isoWeek(d);
        var key = w.year + '-W' + pad2(w.week);
        return { key: key, label: weekLabel(w.monday, w.sunday), order: w.year * 100 + w.week };
    }

    function buildBuckets(bucketBy) {
        var map = {};
        rows.forEach(function (r) {
            var b = bucketKey(r.date, bucketBy);
            // An unparseable date is skipped rather than crashing the whole
            // chart — one bad row should cost one point, not the graph.
            if (!b) { return; }
            if (!map[b.key]) {
                map[b.key] = { key: b.key, label: b.label, order: b.order, fee: 0, deposit: 0, registration: 0, material: 0, other: 0, total: 0 };
            }
            SERIES.forEach(function (s) {
                map[b.key][s.key] += (r[s.key] || 0);
                map[b.key].total += (r[s.key] || 0);
            });
        });
        return Object.keys(map).map(function (k) { return map[k]; }).sort(function (a, b) { return a.order - b.order; });
    }

    function niceMax(v) {
        if (v <= 0) return 100;
        var pow = Math.pow(10, Math.floor(Math.log(v) / Math.LN10));
        var n = v / pow;
        var step = n <= 1 ? 1 : n <= 2 ? 2 : n <= 5 ? 5 : 10;
        return step * pow;
    }

    function fmtRM(v) {
        var n = Math.round(v);
        return (n < 0 ? '-RM' : 'RM') + Math.abs(n).toLocaleString();
    }

    function svgEl(tag, attrs) {
        var el = document.createElementNS('http://www.w3.org/2000/svg', tag);
        Object.keys(attrs || {}).forEach(function (k) { el.setAttribute(k, attrs[k]); });
        return el;
    }

    function r1(v) { return Math.round(v * 10) / 10; }

    /**
     * Smooth path through the points using monotone cubic interpolation
     * (Fritsch–Carlson tangents), NOT a plain Catmull-Rom spline.
     *
     * The distinction matters for money: a naive spline overshoots between
     * points, so a series running 0 → 5,000 → 0 would bulge above 5,000, and a
     * series touching zero would dip visibly below it — drawing revenue that
     * was never collected. Monotone interpolation clamps the tangent to 0 at
     * every local extremum, so the curve is smooth but never leaves the range
     * of the actual data. Each point still sits exactly on its own value.
     */
    function smoothPath(pts) {
        if (!pts.length) return '';
        if (pts.length === 1) return 'M' + r1(pts[0][0]) + ' ' + r1(pts[0][1]);

        var n = pts.length, dx = [], dy = [], slope = [], i;

        for (i = 0; i < n - 1; i++) {
            dx[i] = pts[i + 1][0] - pts[i][0];
            dy[i] = pts[i + 1][1] - pts[i][1];
            slope[i] = dx[i] === 0 ? 0 : dy[i] / dx[i];
        }

        var tan = new Array(n);
        tan[0] = slope[0];
        tan[n - 1] = slope[n - 2];

        for (i = 1; i < n - 1; i++) {
            if (slope[i - 1] * slope[i] <= 0) {
                tan[i] = 0; // local peak or trough — flatten so the curve can't overshoot
            } else {
                var w1 = 2 * dx[i] + dx[i - 1];
                var w2 = dx[i] + 2 * dx[i - 1];
                tan[i] = (w1 + w2) / (w1 / slope[i - 1] + w2 / slope[i]);
            }
        }

        var d = 'M' + r1(pts[0][0]) + ' ' + r1(pts[0][1]);
        for (i = 0; i < n - 1; i++) {
            var third = dx[i] / 3;
            d += ' C' + r1(pts[i][0] + third) + ' ' + r1(pts[i][1] + tan[i] * third)
                + ' ' + r1(pts[i + 1][0] - third) + ' ' + r1(pts[i + 1][1] - tan[i + 1] * third)
                + ' ' + r1(pts[i + 1][0]) + ' ' + r1(pts[i + 1][1]);
        }
        return d;
    }

    var layout = null; // set on each render(); read by the hover handler

    function render(bucketBy) {
        var buckets = buildBuckets(bucketBy);
        svg.innerHTML = '';
        hideTooltip();

        if (!buckets.length) {
            emptyEl.hidden = false;
            svg.setAttribute('height', 0);
            layout = null;
            return;
        }
        emptyEl.hidden = true;

        var manyPoints = buckets.length > 12;
        // Floor, not the actual spacing: points are never packed tighter than
        // this, and once they would be the chart grows past the card and the
        // scroller takes over instead of cramming labels together.
        var minPointGap = manyPoints ? 54 : 72;
        var marginRight = 120, marginTop = 24;
        var marginBottom = manyPoints ? 64 : 36;
        var plotH = 260;

        var visibleSeries = SERIES.filter(function (s) { return !hiddenSeries[s.key]; });

        // Deposit returns can push values below zero, so the scale can't just
        // assume a bottom-pinned baseline — it needs a real min..max range with
        // zero drawn wherever it actually falls.
        var rawMax = Math.max.apply(null, buckets.map(function (b) {
            return Math.max.apply(null, visibleSeries.map(function (s) { return b[s.key]; }).concat(0));
        }));
        var rawMin = Math.min.apply(null, buckets.map(function (b) {
            return Math.min.apply(null, visibleSeries.map(function (s) { return b[s.key]; }).concat(0));
        }));
        var maxVal = niceMax(rawMax);
        var minVal = rawMin < 0 ? -niceMax(-rawMin) : 0;
        var valueRange = (maxVal - minVal) || 1;

        var tickCount = 4;
        var ticks = [];
        for (var ti = 0; ti <= tickCount; ti++) {
            ticks.push(Math.round(minVal + valueRange * ti / tickCount));
        }

        // Size the left margin to the widest tick label so "RM10,000" never
        // clips against the card edge — a fixed margin only worked by luck
        // for smaller numbers.
        var maxTickChars = Math.max.apply(null, ticks.map(function (t) { return fmtRM(t).length; }));
        var marginLeft = Math.max(60, maxTickChars * 7 + 20);

        // Fill the card horizontally rather than sizing to a fixed gap per point.
        // A month view with 3 buckets used to render a narrow chart hugging the
        // left edge with dead space beside it; now the plot stretches to the
        // container and the gap between points is derived from the width. Only
        // when that would squeeze points closer than minPointGap does the chart
        // exceed the container and become scrollable.
        var containerW = (scroller && scroller.clientWidth) || root.clientWidth || 0;
        var availableW = containerW - marginLeft - marginRight;
        var neededW = (buckets.length - 1) * minPointGap;
        var plotW = Math.max(neededW, availableW, 40);

        // One bucket has no gap to spread, so it is centred instead of pinned
        // to the y-axis where it would read as a stray dot.
        var singleton = buckets.length === 1;
        var pointGap = singleton ? 0 : plotW / (buckets.length - 1);

        var width = marginLeft + plotW + marginRight;
        var height = marginTop + plotH + marginBottom;

        svg.setAttribute('width', width);
        svg.setAttribute('height', height);
        svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);

        function xAt(i) { return singleton ? marginLeft + plotW / 2 : marginLeft + i * pointGap; }
        function yAt(v) { return marginTop + plotH - ((v - minVal) / valueRange) * plotH; }

        // Gridlines (structural, recessive) + y-axis value labels (readable ink).
        ticks.forEach(function (t) {
            var y = yAt(t);
            svg.appendChild(svgEl('line', {
                x1: marginLeft, x2: marginLeft + plotW, y1: y, y2: y,
                stroke: GRID, 'stroke-width': 1
            }));
            svg.appendChild(svgEl('text', {
                x: marginLeft - 10, y: y + 4, 'text-anchor': 'end',
                fill: INK_MUTED, 'font-size': 12
            })).textContent = fmtRM(t);
        });

        // Zero baseline — the real reference line once returns can go negative.
        // Coincides with the plot bottom when everything is non-negative, so
        // this is a no-op visually for the common case.
        svg.appendChild(svgEl('line', {
            x1: marginLeft, x2: marginLeft + plotW, y1: yAt(0), y2: yAt(0),
            stroke: '#c9b9a8', 'stroke-width': 1
        }));

        // X-axis labels — rotated when there are many points so they don't collide.
        buckets.forEach(function (b, i) {
            var x = xAt(i);
            var label = svgEl('text', {
                x: x, y: marginTop + plotH + (manyPoints ? 18 : 20),
                'text-anchor': manyPoints ? 'end' : 'middle',
                fill: INK_MUTED, 'font-size': 12
            });
            label.textContent = b.label;
            if (manyPoints) {
                label.setAttribute('transform', 'rotate(-55 ' + x + ' ' + (marginTop + plotH + 18) + ')');
            }
            svg.appendChild(label);
        });

        // One 2px smoothed line + markers per category, drawn in fixed series
        // order. Toggled-off series (via the legend) are skipped entirely.
        var lastPoints = [];
        visibleSeries.forEach(function (s) {
            var pts = buckets.map(function (b, i) { return [xAt(i), yAt(b[s.key])]; });
            svg.appendChild(svgEl('path', {
                d: smoothPath(pts), fill: 'none', stroke: s.color, 'stroke-width': 2,
                'stroke-linejoin': 'round', 'stroke-linecap': 'round'
            }));
            pts.forEach(function (p) {
                svg.appendChild(svgEl('circle', {
                    cx: p[0], cy: p[1], r: 4, fill: s.color,
                    stroke: SURFACE, 'stroke-width': 2
                }));
            });
            var last = buckets[buckets.length - 1];
            lastPoints.push({ series: s, y: pts[pts.length - 1][1], value: last[s.key] });
        });

        // End-of-line direct labels — value at the end, decluttered so they never
        // overlap each other OR spill past the plot into the x-axis label below.
        lastPoints.sort(function (a, b) { return a.y - b.y; });
        var minGap = 22;
        for (var i = 1; i < lastPoints.length; i++) {
            if (lastPoints[i].y - lastPoints[i - 1].y < minGap) {
                lastPoints[i].y = lastPoints[i - 1].y + minGap;
            }
        }
        if (lastPoints.length) {
            var bottomOverflow = lastPoints[lastPoints.length - 1].y - (marginTop + plotH - 4);
            if (bottomOverflow > 0) {
                lastPoints.forEach(function (p) { p.y -= bottomOverflow; });
            }
            var topOverflow = (marginTop + 8) - lastPoints[0].y;
            if (topOverflow > 0) {
                lastPoints.forEach(function (p) { p.y += topOverflow; });
            }
        }
        var labelX = xAt(buckets.length - 1) + 16;
        lastPoints.forEach(function (p) {
            var g = svgEl('g', {});
            g.appendChild(svgEl('circle', { cx: labelX, cy: p.y - 4, r: 3, fill: p.series.color }));
            var t = svgEl('text', {
                x: labelX + 11, y: p.y, fill: INK_STRONG, 'font-size': 12, 'font-weight': 600
            });
            t.textContent = fmtRM(p.value);
            g.appendChild(t);
            svg.appendChild(g);
        });

        // Crosshair + shared tooltip: one invisible overlay over the plot area.
        var crosshair = svgEl('line', {
            x1: marginLeft, x2: marginLeft, y1: marginTop, y2: marginTop + plotH,
            stroke: '#c9b9a8', 'stroke-width': 1, 'stroke-dasharray': '3,3', visibility: 'hidden'
        });
        svg.appendChild(crosshair);

        var overlay = svgEl('rect', {
            x: marginLeft, y: marginTop, width: plotW, height: plotH,
            fill: 'transparent'
        });
        overlay.addEventListener('mousemove', function (evt) {
            var rect = svg.getBoundingClientRect();
            var scale = rect.width / width;
            var mouseX = (evt.clientX - rect.left) / scale;
            // pointGap is 0 for a single bucket — that division would be NaN.
            var idx = singleton ? 0 : Math.round((mouseX - marginLeft) / pointGap);
            idx = Math.max(0, Math.min(buckets.length - 1, idx));
            var bx = xAt(idx);
            crosshair.setAttribute('x1', bx);
            crosshair.setAttribute('x2', bx);
            crosshair.setAttribute('visibility', 'visible');
            showTooltip(evt, buckets[idx]);
        });
        overlay.addEventListener('mouseleave', function () {
            crosshair.setAttribute('visibility', 'hidden');
            hideTooltip();
        });
        svg.appendChild(overlay);

        layout = { buckets: buckets, xAt: xAt };
    }

    function showTooltip(evt, bucket) {
        var rowsHtml = SERIES.filter(function (s) { return !hiddenSeries[s.key]; }).map(function (s) {
            return '<div class="tt-row"><span class="tt-dot" style="background:' + s.color + '"></span>' + s.label + '<span class="tt-val">' + fmtRM(bucket[s.key]) + '</span></div>';
        }).join('');
        tooltip.innerHTML = '<strong>' + bucket.label + '</strong>' + rowsHtml;
        tooltip.hidden = false;
        tooltip.style.left = (evt.clientX + 14) + 'px';
        tooltip.style.top = (evt.clientY + 14) + 'px';
    }
    function hideTooltip() { tooltip.hidden = true; }

    var currentBucket = 'month';
    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            buttons.forEach(function (b) { b.classList.remove('is-active'); });
            btn.classList.add('is-active');
            currentBucket = btn.dataset.bucket;
            render(currentBucket);
        });
    });

    render(currentBucket);

    // The plot width is now derived from the container, so a resize genuinely
    // changes the geometry — coalesce to one re-render per frame rather than
    // one per resize event.
    var resizePending = false;
    window.addEventListener('resize', function () {
        if (resizePending) return;
        resizePending = true;
        window.requestAnimationFrame(function () {
            resizePending = false;
            render(currentBucket);
        });
    });
})();
</script>

<?php echo report_print_script(); ?>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
