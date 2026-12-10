<?php
/**
 * Deposit Report — the school's deposit liability, not just its deposit cash flow.
 *
 * The transaction report already shows deposit money *moving* (received, then
 * later returned, netted into one bucket). What it cannot answer is the question
 * a school owner actually asks at year end: "how much deposit money are we still
 * holding, whose is it, and how long have we had it?" That is a balance, not a
 * flow, so it is computed from student_deposits.status rather than from
 * payment_transactions — a deposit collected three years ago and never returned
 * is still a liability today even though no transaction happened this period.
 *
 * Because of that, the page has two different time scopes on purpose, and both
 * are labelled on screen:
 *   - Outstanding / ageing figures are ALL-TIME (a balance as at today).
 *   - Collected / Returned / Net movement figures cover the selected period.
 *
 * Ageing matters commercially: deposits held past a year are usually students
 * who have long since left, and are the ones that turn into disputes or have to
 * be written back. They get their own bucket and their own KPI card.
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

$db  = new Database();
$pdo = $db->connect();

ensure_deposits_schema($pdo);         // DDL — student_deposits
ensure_package_billing_columns($pdo); // DDL — student_class_payments.item_label, for "Deposit For"

/* ------------------------------------------------------------- filters --- */

// Deliberately NOT defaulted to the current month like the other reports: the
// primary use of this page is "everything we are still holding", and a month
// filter would hide exactly the old deposits that matter most. Dates start
// empty and only constrain the table once the user sets them.
$startDate = trim($_GET['start_date'] ?? '');
$endDate   = trim($_GET['end_date'] ?? '');
$status    = $_GET['status'] ?? 'HELD';
$branchId  = $_GET['branch_id'] ?? '';

// Branch admin: the branch filter is not theirs to widen — pin it to their own
// branch whatever the query string says, and offer only that one option below.
if (is_branch_scoped()) {
    // One of their branches (they pick it in the Branch box); the first by default.
    $mine = current_branch_ids();
    $branchId = (string)(in_array((int)$branchId, $mine, true) ? (int)$branchId : (int)($mine[0] ?? 0));
}

$studentId = $_GET['student_id'] ?? '';
$aging     = $_GET['aging'] ?? '';

/* ------------------------------------------------------- column sorting --- */


// Whitelist, not interpolation: $sort lands inside an ORDER BY, which cannot be
// bound as a parameter, so the only safe version of this is a fixed map from a
// key the user may send to SQL this file wrote itself.
$sortColumns = [
    'student'   => 'u.full_name',
    'code'      => 's.student_code',
    'amount'    => 'sd.amount',
    'status'    => 'sd.status',
    'collected' => 'sd.collected_at',
    'age'       => 'days_held',
    'returned'  => 'sd.returned_at',
    'refunded'  => 'sd.returned_amount',
];
$sort = isset($sortColumns[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'movement';
$dir  = strtoupper($_GET['dir'] ?? '') === 'ASC' ? 'ASC' : 'DESC';

/**
 * A sortable <th>. Clicking the active column flips direction; clicking another
 * starts it at DESC, because for every column here (newest, largest, longest
 * held) the interesting end is the top one.
 */
function dep_sort_th(string $key, string $label, string $sort, string $dir, array $query): string
{
    $isActive = $sort === $key;
    $next     = ($isActive && $dir === 'DESC') ? 'ASC' : 'DESC';
    $arrow    = $isActive ? ($dir === 'DESC' ? ' ▾' : ' ▴') : '';
    $href     = '?' . http_build_query(array_merge($query, ['sort' => $key, 'dir' => $next, 'page' => 1]));

    return '<th class="dep-sortable' . ($isActive ? ' is-sorted' : '') . '">'
        . '<a href="' . e($href) . '">' . e($label) . e($arrow) . '</a></th>';
}

if (!in_array($status, ['HELD', 'RETURNED', ''], true)) {
    $status = 'HELD';
}

// Ageing bands in days. 12+ months is the "chase this" bucket.
$agingBands = [
    '0_3'     => ['label' => 'Under 3 months', 'min' => 0,   'max' => 89],
    '3_6'     => ['label' => '3 – 6 months',   'min' => 90,  'max' => 179],
    '6_12'    => ['label' => '6 – 12 months',  'min' => 180, 'max' => 364],
    '12_plus' => ['label' => 'Over 12 months', 'min' => 365, 'max' => null],
];
if (!isset($agingBands[$aging])) {
    $aging = '';
}

$branches = selectable_branches($pdo, false);

// Only students who actually have a deposit on record — a picker listing every
// student in the school would be mostly dead options on this page.
$studentPickerParams = [];
$studentPickerStmt = $pdo->prepare("
    SELECT DISTINCT s.id, s.student_code, u.full_name
    FROM student_deposits sd
    INNER JOIN students s ON sd.student_id = s.id
    INNER JOIN users    u ON s.user_id     = u.id
    WHERE 1 = 1
    " . branch_scope_student_sql('sd.student_id', $studentPickerParams) . "
    ORDER BY u.full_name
");
$studentPickerStmt->execute($studentPickerParams);
$students = $studentPickerStmt->fetchAll();

/* ------------------------------------------------- summary (all-time) ---- */

// Scoped by branch only. The date filter is deliberately not applied: this is a
// balance as at today, so restricting it to a period would understate what the
// school is holding.
$branchScope = $branchId !== ''
    ? " AND EXISTS (SELECT 1 FROM student_branches sb WHERE sb.student_id = sd.student_id AND sb.branch_id = :branch_id) "
    : '';
$branchParam = $branchId !== '' ? ['branch_id' => $branchId] : [];

$summaryStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN sd.status = 'HELD' THEN sd.amount ELSE 0 END), 0)          AS held_amount,
        COALESCE(SUM(CASE WHEN sd.status = 'HELD' THEN 1 ELSE 0 END), 0)                  AS held_count,
        COUNT(DISTINCT CASE WHEN sd.status = 'HELD' THEN sd.student_id END)               AS held_students,
        COALESCE(SUM(CASE WHEN sd.status = 'RETURNED' THEN sd.returned_amount ELSE 0 END), 0) AS returned_amount_all,
        COALESCE(SUM(CASE WHEN sd.status = 'RETURNED' THEN sd.amount - COALESCE(sd.returned_amount, 0) ELSE 0 END), 0) AS retained_all
    FROM student_deposits sd
    WHERE 1 = 1
    $branchScope
");
$summaryStmt->execute($branchParam);
$summary = $summaryStmt->fetch() ?: [];

// Movement period — the cards need a concrete range even when the table filter
// is left open, so they fall back to the current calendar month and say so.
$moveStart = $startDate !== '' ? $startDate : date('Y-m-01');
$moveEnd   = $endDate   !== '' ? $endDate   : date('Y-m-t');

$moveStmt = $pdo->prepare("
    SELECT
        -- Half-open ranges: these columns carry a time, so BETWEEN would cut
        -- the end date off at midnight and lose that whole day's movements.
        COALESCE(SUM(CASE WHEN sd.collected_at >= :s1 AND sd.collected_at < DATE_ADD(:e1, INTERVAL 1 DAY) THEN sd.amount ELSE 0 END), 0) AS collected_amount,
        COALESCE(SUM(CASE WHEN sd.collected_at >= :s2 AND sd.collected_at < DATE_ADD(:e2, INTERVAL 1 DAY) THEN 1 ELSE 0 END), 0)         AS collected_count,
        COALESCE(SUM(CASE WHEN sd.status = 'RETURNED' AND sd.returned_at >= :s3 AND sd.returned_at < DATE_ADD(:e3, INTERVAL 1 DAY)
                          THEN sd.returned_amount ELSE 0 END), 0)                                 AS returned_amount,
        COALESCE(SUM(CASE WHEN sd.status = 'RETURNED' AND sd.returned_at >= :s4 AND sd.returned_at < DATE_ADD(:e4, INTERVAL 1 DAY)
                          THEN 1 ELSE 0 END), 0)                                                  AS returned_count
    FROM student_deposits sd
    WHERE 1 = 1
    $branchScope
");
$moveStmt->execute($branchParam + [
    's1' => $moveStart, 'e1' => $moveEnd,
    's2' => $moveStart, 'e2' => $moveEnd,
    's3' => $moveStart, 'e3' => $moveEnd,
    's4' => $moveStart, 'e4' => $moveEnd,
]);
$movement = $moveStmt->fetch() ?: [];

$netMovement = (float)($movement['collected_amount'] ?? 0) - (float)($movement['returned_amount'] ?? 0);

// Ageing of what is still held, by how long since it was collected.
$ageStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN age.days < 90                       THEN age.amount ELSE 0 END), 0) AS b0_3,
        COALESCE(SUM(CASE WHEN age.days < 90                       THEN 1 ELSE 0 END), 0)          AS c0_3,
        COALESCE(SUM(CASE WHEN age.days BETWEEN 90 AND 179         THEN age.amount ELSE 0 END), 0) AS b3_6,
        COALESCE(SUM(CASE WHEN age.days BETWEEN 90 AND 179         THEN 1 ELSE 0 END), 0)          AS c3_6,
        COALESCE(SUM(CASE WHEN age.days BETWEEN 180 AND 364        THEN age.amount ELSE 0 END), 0) AS b6_12,
        COALESCE(SUM(CASE WHEN age.days BETWEEN 180 AND 364        THEN 1 ELSE 0 END), 0)          AS c6_12,
        COALESCE(SUM(CASE WHEN age.days >= 365                     THEN age.amount ELSE 0 END), 0) AS b12,
        COALESCE(SUM(CASE WHEN age.days >= 365                     THEN 1 ELSE 0 END), 0)          AS c12
    FROM (
        SELECT sd.amount, DATEDIFF(CURDATE(), sd.collected_at) AS days
        FROM student_deposits sd
        WHERE sd.status = 'HELD'
        $branchScope
    ) age
");
$ageStmt->execute($branchParam);
$ageRow = $ageStmt->fetch() ?: [];

$agingSummary = [
    '0_3'     => ['label' => 'Under 3 months', 'amount' => (float)($ageRow['b0_3'] ?? 0),  'count' => (int)($ageRow['c0_3'] ?? 0)],
    '3_6'     => ['label' => '3 – 6 months',   'amount' => (float)($ageRow['b3_6'] ?? 0),  'count' => (int)($ageRow['c3_6'] ?? 0)],
    '6_12'    => ['label' => '6 – 12 months',  'amount' => (float)($ageRow['b6_12'] ?? 0), 'count' => (int)($ageRow['c6_12'] ?? 0)],
    '12_plus' => ['label' => 'Over 12 months', 'amount' => (float)($ageRow['b12'] ?? 0),   'count' => (int)($ageRow['c12'] ?? 0)],
];

/* --------------------------------------------------------------- rows ---- */

// Branch names come from a correlated subquery rather than a JOIN + GROUP BY:
// a student can sit in several branches, and joining would fan each deposit out
// into one row per branch and double-count the money in the totals.
$sql = "
    SELECT
        sd.id,
        sd.amount,
        sd.status,
        sd.collected_at,
        sd.returned_at,
        sd.returned_amount,
        sd.returned_method,
        sd.note,
        s.id AS student_id,
        s.student_code,
        u.full_name AS student_name,
        scp.item_label,
        cu.full_name AS collected_by,
        ru.full_name AS returned_by,
        DATEDIFF(COALESCE(sd.returned_at, CURDATE()), sd.collected_at) AS days_held,
        (SELECT GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ')
           FROM student_branches sb
           INNER JOIN branches b ON sb.branch_id = b.id
          WHERE sb.student_id = s.id) AS branches
    FROM student_deposits sd
    INNER JOIN students s ON sd.student_id = s.id
    INNER JOIN users    u ON s.user_id     = u.id
    LEFT JOIN student_class_payments scp ON sd.student_class_payment_id = scp.id
    LEFT JOIN users cu ON sd.created_by  = cu.id
    LEFT JOIN users ru ON sd.returned_by = ru.id
    WHERE 1 = 1
";

$params = [];

if ($status !== '') {
    $sql .= " AND sd.status = :status ";
    $params['status'] = $status;
}

if ($branchId !== '') {
    $sql .= " AND EXISTS (SELECT 1 FROM student_branches sb2 WHERE sb2.student_id = s.id AND sb2.branch_id = :branch_id) ";
    $params['branch_id'] = $branchId;
}

if ($studentId !== '') {
    $sql .= " AND s.id = :student_id ";
    $params['student_id'] = $studentId;
}

// One "activity date" per row so a single date range covers both halves of the
// lifecycle: when a deposit was taken, or — once returned — when it went back.
if ($startDate !== '') {
    $sql .= " AND COALESCE(sd.returned_at, sd.collected_at) >= :start_date ";
    $params['start_date'] = $startDate;
}
if ($endDate !== '') {
    $sql .= " AND COALESCE(sd.returned_at, sd.collected_at) < DATE_ADD(:end_date, INTERVAL 1 DAY) ";
    $params['end_date'] = $endDate;
}

// Ageing only describes money still held, so selecting a band implies HELD.
if ($aging !== '') {
    $band = $agingBands[$aging];
    $sql .= " AND sd.status = 'HELD' AND DATEDIFF(CURDATE(), sd.collected_at) >= :age_min ";
    $params['age_min'] = $band['min'];
    if ($band['max'] !== null) {
        $sql .= " AND DATEDIFF(CURDATE(), sd.collected_at) <= :age_max ";
        $params['age_max'] = $band['max'];
    }
}

// Default is newest movement first, matching every other report listing. A
// clicked column header overrides it. sd.id is always the final tiebreaker so
// the order is total — without it, rows with equal values can swap position
// between page loads and appear to duplicate as you page through.
$orderExpr = $sort === 'movement'
    ? 'COALESCE(sd.returned_at, sd.collected_at)'
    : $sortColumns[$sort];
$sql .= " ORDER BY $orderExpr $dir, sd.id DESC ";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$report = [];
$totals = ['amount' => 0.0, 'returned_amount' => 0.0, 'retained' => 0.0];

foreach ($rows as $r) {
    $isReturned = $r['status'] === 'RETURNED';
    $returned   = $isReturned ? (float)$r['returned_amount'] : 0.0;

    // What the school kept when a deposit came back short — a damaged-book
    // charge, an unpaid balance netted off, or simply a partial return. Only
    // meaningful once the deposit is closed, so it stays 0 while still held.
    $retained = $isReturned ? round((float)$r['amount'] - $returned, 2) : null;

    $report[] = [
        'id'              => (int)$r['id'],
        'student_name'    => $r['student_name'],
        'student_code'    => $r['student_code'],
        'branches'        => $r['branches'] ?: '—',
        'item_label'      => $r['item_label'] ?: 'Deposit',
        'amount'          => (float)$r['amount'],
        'status'          => $r['status'],
        'status_label'    => $isReturned ? 'Returned' : 'Held',
        'collected_at'    => $r['collected_at'],
        'days_held'       => (int)$r['days_held'],
        'age_label'       => deposit_age_label((int)$r['days_held']),
        'returned_at'     => $r['returned_at'],
        // null rather than 0 while still held — see xlsx_cell(): a blank cell
        // says "nothing returned yet", a 0 says "returned nothing".
        'returned_amount' => $isReturned ? $returned : null,
        'returned_method' => $r['returned_method']
            ? ucwords(strtolower(str_replace('_', ' ', $r['returned_method'])))
            : '',
        'retained'        => $retained,
        'collected_by'    => $r['collected_by'] ?: '',
        'returned_by'     => $r['returned_by'] ?: '',
        'note'            => $r['note'],
    ];

    $totals['amount']          += (float)$r['amount'];
    $totals['returned_amount'] += $returned;
    $totals['retained']        += (float)$retained;
}

/** Human ageing label for a day count — "1 y 2 m" reads faster than "428". */
function deposit_age_label(int $days): string
{
    if ($days < 0) {
        return '—';
    }
    if ($days < 31) {
        return $days . ' day' . ($days === 1 ? '' : 's');
    }

    $months = (int)floor($days / 30.44);
    if ($months < 12) {
        return $months . ' mo';
    }

    $years    = (int)floor($months / 12);
    $leftover = $months % 12;

    return $years . ' y' . ($leftover > 0 ? ' ' . $leftover . ' mo' : '');
}

/* ------------------------------------------------------------- export ---- */

// Shared by the Excel export, the printed page and the on-screen table, so the
// three can never drift apart.
$exportColumns = [
    ['label' => 'Student',          'key' => 'student_name',    'type' => 'text',  'width' => 26],
    ['label' => 'Student ID',       'key' => 'student_code',    'type' => 'text',  'width' => 14],
    ['label' => 'Branch',           'key' => 'branches',        'type' => 'text',  'width' => 20],
    ['label' => 'Deposit For',      'key' => 'item_label',      'type' => 'text',  'width' => 26],
    ['label' => 'Deposit Amount',   'key' => 'amount',          'type' => 'money', 'width' => 15],
    ['label' => 'Status',           'key' => 'status_label',    'type' => 'text',  'width' => 11],
    ['label' => 'Collected On',     'key' => 'collected_at',    'type' => 'datetime', 'width' => 20],
    ['label' => 'Age / Held For',   'key' => 'age_label',       'type' => 'text',  'width' => 13],
    ['label' => 'Returned On',      'key' => 'returned_at',     'type' => 'datetime', 'width' => 20],
    ['label' => 'Returned Amount',  'key' => 'returned_amount', 'type' => 'money', 'width' => 16],
    ['label' => 'Retained',         'key' => 'retained',        'type' => 'money', 'width' => 14],
    ['label' => 'Return Method',    'key' => 'returned_method', 'type' => 'text',  'width' => 15],
    ['label' => 'Collected By',     'key' => 'collected_by',    'type' => 'text',  'width' => 18],
    ['label' => 'Returned By',      'key' => 'returned_by',     'type' => 'text',  'width' => 18],
    ['label' => 'Remarks',          'key' => 'note',            'type' => 'text',  'width' => 34],
];

$statusLabels    = ['' => 'All', 'HELD' => 'Held (outstanding)', 'RETURNED' => 'Returned'];
$branchLabel     = 'All Branches';
foreach ($branches as $b) {
    if ((string)$branchId === (string)$b['id']) {
        $branchLabel = $b['branch_name'];
    }
}
$studentLabel = 'All Students';
foreach ($students as $st) {
    if ((string)$studentId === (string)$st['id']) {
        $studentLabel = $st['full_name'] . ' (' . $st['student_code'] . ')';
    }
}

$rangeLabel = ($startDate === '' && $endDate === '')
    ? 'All dates'
    : (($startDate !== '' ? date('d M Y', strtotime($startDate)) : 'Earliest')
        . ' – ' . ($endDate !== '' ? date('d M Y', strtotime($endDate)) : 'Today'));

$reportFilters = [
    'Date Range' => $rangeLabel,
    'Status'     => $statusLabels[$status],
    'Branch'     => $branchLabel,
    'Student'    => $studentLabel,
    'Ageing'     => $aging !== '' ? $agingBands[$aging]['label'] : 'All',
];

if (($_GET['export'] ?? '') === 'excel') {
    report_send_excel('deposit-report_' . date('Y-m-d'), [
        'title'   => 'Deposit Report',
        'filters' => $reportFilters,
        'columns' => $exportColumns,
        'rows'    => $report,
        'totals'  => [
            'amount'          => $totals['amount'],
            'returned_amount' => $totals['returned_amount'],
            'retained'        => $totals['retained'],
        ],
    ]);
}

/* --------------------------------------------------------------- view ---- */

// The printed/PDF copy is the whole list — a report that silently stops at row
// 30 is worse than no report. Only the on-screen table pages.
$isPrint    = report_is_print_mode();
$perPage    = 30;
$total      = count($report);
$totalPages = max(1, (int)ceil($total / $perPage));
$page       = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pagedReport = $isPrint ? $report : array_slice($report, ($page - 1) * $perPage, $perPage);

$canReturn = can('create', 'module_billing');

$pageTitle = 'Money Report';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';

/** Money with the sign in front of the currency: "-RM200.00", not "RM-200.00". */
function dep_rm(float $v): string
{
    return $v < 0 ? '-RM' . number_format(abs($v), 2) : 'RM' . number_format($v, 2);
}
?>

<main class="main-content">
    <div class="topbar">
        <h1>Money Report</h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <?php echo report_print_head('Money Report — Deposits', $reportFilters); ?>
        <?php $reportTab = 'deposits'; require __DIR__ . '/../../../includes/partials/money_report_tabs.php'; ?>

        <!-- Three cards. This was two rows of four; Average Held and Retained
             All-Time were reference figures nobody acted on, and Students /
             Collected / Returned say more as context under the number they
             belong to than as headlines of their own. -->
        <h2 class="section-heading">Deposits — as at <?php echo e(date('d M Y')); ?></h2>
        <div class="dashboard-grid">
            <div class="dashboard-card">
                <h3>Total Held</h3>
                <div class="number">RM<?php echo number_format((float)$summary['held_amount'], 2); ?></div>
                <p class="muted-text">
                    Money owed back ·
                    <?php echo number_format((int)$summary['held_students']); ?> student<?php echo (int)$summary['held_students'] === 1 ? '' : 's'; ?>,
                    <?php echo number_format((int)$summary['held_count']); ?> deposit<?php echo (int)$summary['held_count'] === 1 ? '' : 's'; ?>
                </p>
            </div>

            <div class="dashboard-card">
                <h3>Net Movement</h3>
                <div class="number"><?php echo dep_rm($netMovement); ?></div>
                <p class="muted-text">
                    RM<?php echo number_format((float)$movement['collected_amount'], 2); ?> in
                    (<?php echo number_format((int)$movement['collected_count']); ?>)
                    · RM<?php echo number_format((float)$movement['returned_amount'], 2); ?> out
                    (<?php echo number_format((int)$movement['returned_count']); ?>)
                    <br><?php echo e(date('d M Y', strtotime($moveStart))); ?> to <?php echo e(date('d M Y', strtotime($moveEnd))); ?><?php echo ($startDate === '' && $endDate === '') ? ' (this month)' : ''; ?>
                </p>
            </div>

            <div class="dashboard-card<?php echo $agingSummary['12_plus']['amount'] > 0 ? ' rep-card-warn' : ''; ?>">
                <h3>Held Over 12 Months</h3>
                <div class="number">RM<?php echo number_format($agingSummary['12_plus']['amount'], 2); ?></div>
                <p class="muted-text"><?php echo number_format($agingSummary['12_plus']['count']); ?> deposit<?php echo $agingSummary['12_plus']['count'] === 1 ? '' : 's'; ?> — likely dormant</p>
            </div>
        </div>
        </div>

        <div class="content-card">
            <h2>Ageing of Deposits Held</h2>
            <p class="muted-text">How long the school has been holding each outstanding deposit. Click a band to filter the list below.</p>

            <div class="dep-aging">
                <?php
                $agingTotal = array_sum(array_column($agingSummary, 'amount'));
                foreach ($agingSummary as $key => $band):
                    $share = $agingTotal > 0 ? ($band['amount'] / $agingTotal) * 100 : 0;
                    $bandParams = array_merge($_GET, ['aging' => $aging === $key ? '' : $key, 'status' => 'HELD']);
                    unset($bandParams['page'], $bandParams['export'], $bandParams['print']);
                ?>
                    <a class="dep-aging-band<?php echo $aging === $key ? ' is-active' : ''; ?>"
                       href="?<?php echo e(http_build_query($bandParams)); ?>">
                        <span class="dep-aging-label"><?php echo e($band['label']); ?></span>
                        <span class="dep-aging-amount">RM<?php echo number_format($band['amount'], 2); ?></span>
                        <span class="dep-aging-bar"><span style="width:<?php echo number_format($share, 1); ?>%"></span></span>
                        <span class="dep-aging-count"><?php echo number_format($band['count']); ?> deposit<?php echo $band['count'] === 1 ? '' : 's'; ?> · <?php echo number_format($share, 1); ?>%</span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Deposit Records</h2>
                    <p class="muted-text">Oldest first. Dates filter on when a deposit was collected, or — once returned — when it was returned.</p>
                </div>
                <?php echo report_toolbar(); ?>
            </div>

            <form method="get" class="filter-form">
                <div>
                    <label>Status</label>
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <?php foreach ($statusLabels as $key => $label): ?>
                            <option value="<?php echo e($key); ?>" <?php echo $status === $key ? 'selected' : ''; ?>>
                                <?php echo e($label); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Start Date</label>
                    <input type="date" name="start_date" value="<?php echo e($startDate); ?>" class="filter-input">
                </div>

                <div>
                    <label>End Date</label>
                    <input type="date" name="end_date" value="<?php echo e($endDate); ?>" class="filter-input">
                </div>

                <div>
                    <label>Branch</label>
                    <select name="branch_id" class="filter-input" onchange="this.form.submit()">
                        <?php if (!is_branch_scoped()): ?>
                        <option value="">All Branches</option>
                        <?php endif; ?>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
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
                    <label>Ageing</label>
                    <select name="aging" class="filter-input" onchange="this.form.submit()">
                        <option value="">Any Age</option>
                        <?php foreach ($agingBands as $key => $band): ?>
                            <option value="<?php echo e($key); ?>" <?php echo $aging === $key ? 'selected' : ''; ?>>
                                <?php echo e($band['label']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>

                <?php if ($startDate !== '' || $endDate !== '' || $branchId !== '' || $studentId !== '' || $aging !== '' || $status !== 'HELD'): ?>
                <div class="self-end">
                    <a class="report-export-btn" href="?">Reset</a>
                </div>
                <?php endif; ?>
            </form>

            <p class="muted-text">
                <strong><?php echo number_format($total); ?></strong> deposit<?php echo $total === 1 ? '' : 's'; ?> matched
                — <?php echo dep_rm($totals['amount']); ?> in deposits<?php if ($totals['returned_amount'] > 0): ?>,
                <?php echo dep_rm($totals['returned_amount']); ?> returned<?php endif; ?>.
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <?php
                    // Everything except sort/dir/page is carried into each sort
                    // link, so clicking a header keeps the filters you set.
                    $sortQuery = $_GET;
                    unset($sortQuery['sort'], $sortQuery['dir'], $sortQuery['page']);
                    ?>
                    <tr>
                        <?php echo dep_sort_th('student',   'Student',      $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('code',      'Student ID',   $sort, $dir, $sortQuery); ?>
                        <th>Branch</th>
                        <th>Deposit For</th>
                        <?php echo dep_sort_th('amount',    'Amount',       $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('status',    'Status',       $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('collected', 'Collected On', $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('age',       'Age',          $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('returned',  'Returned On',  $sort, $dir, $sortQuery); ?>
                        <?php echo dep_sort_th('refunded',  'Returned',     $sort, $dir, $sortQuery); ?>
                        <th>Retained</th>
                        <th>Remarks</th>
                        <?php if ($canReturn && !$isPrint): ?><th class="no-print">Action</th><?php endif; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($report)): ?>
                        <tr>
                            <td data-label="" colspan="<?php echo $canReturn && !$isPrint ? 13 : 12; ?>">No deposits match these filters.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($pagedReport as $r): ?>
                        <tr>
                            <td data-label="Student"><?php echo e($r['student_name']); ?></td>
                            <td data-label="Student ID"><?php echo e($r['student_code']); ?></td>
                            <td data-label="Branch"><?php echo e($r['branches']); ?></td>
                            <td data-label="Deposit For"><?php echo e($r['item_label']); ?></td>
                            <td data-label="Amount"><strong>RM<?php echo number_format($r['amount'], 2); ?></strong></td>
                            <td data-label="Status">
                                <span class="badge <?php echo $r['status'] === 'HELD' ? 'badge-active' : 'badge-inactive'; ?>">
                                    <?php echo e($r['status_label']); ?>
                                </span>
                            </td>
                            <td data-label="Collected On" style="white-space:nowrap;"><?php echo e(format_datetime_smart($r['collected_at'])); ?></td>
                            <td data-label="Age">
                                <?php if ($r['status'] === 'HELD' && $r['days_held'] >= 365): ?>
                                    <span class="dep-age-old"><?php echo e($r['age_label']); ?></span>
                                <?php else: ?>
                                    <?php echo e($r['age_label']); ?>
                                <?php endif; ?>
                            </td>
                            <td data-label="Returned On" style="white-space:nowrap;"><?php echo $r['returned_at'] ? e(format_datetime_smart($r['returned_at'])) : '—'; ?></td>
                            <td data-label="Returned"><?php echo $r['status'] === 'RETURNED' ? 'RM' . number_format($r['returned_amount'], 2) : '—'; ?></td>
                            <td data-label="Retained"><?php echo $r['retained'] != 0 ? dep_rm($r['retained']) : '—'; ?></td>
                            <td data-label="Remarks"><?php echo $r['note'] !== '' ? e($r['note']) : '—'; ?></td>
                            <?php if ($canReturn && !$isPrint): ?>
                            <td data-label="Action" class="no-print">
                                <?php if ($r['status'] === 'HELD'): ?>
                                    <a class="btn-sm btn-sm-enable" href="<?php echo BASE_URL; ?>/modules/admin/billing/return-deposit.php?id=<?php echo (int)$r['id']; ?>">Return</a>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if (!empty($report)): ?>
                    <tfoot>
                        <tr>
                            <td colspan="4"><strong>Total</strong></td>
                            <td><strong>RM<?php echo number_format($totals['amount'], 2); ?></strong></td>
                            <td colspan="4"></td>
                            <td><strong>RM<?php echo number_format($totals['returned_amount'], 2); ?></strong></td>
                            <td><strong><?php echo dep_rm($totals['retained']); ?></strong></td>
                            <td></td>
                            <?php if ($canReturn && !$isPrint): ?><td class="no-print"></td><?php endif; ?>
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
.dep-aging {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    gap: 12px;
    margin-top: 14px;
}
.dep-aging-band {
    display: block;
    padding: 12px 14px;
    border: 1px solid var(--border);
    border-radius: 10px;
    text-decoration: none;
    color: inherit;
    background: var(--input-bg);
    transition: border-color .15s ease, transform .15s ease;
}
.dep-aging-band:hover { border-color: var(--primary); transform: translateY(-1px); }
.dep-aging-band.is-active { border-color: var(--primary); box-shadow: inset 0 0 0 1px var(--primary); }
.dep-aging-label  { display: block; font-size: 12.5px; color: var(--text-muted); }
.dep-aging-amount { display: block; font-size: 18px; font-weight: 700; margin: 2px 0 8px; }
.dep-aging-bar {
    display: block;
    height: 5px;
    border-radius: 3px;
    background: var(--border-light);
    overflow: hidden;
}
.dep-aging-bar > span { display: block; height: 100%; background: var(--primary); }
.dep-aging-count { display: block; font-size: 12px; color: var(--text-muted); margin-top: 6px; }

.dep-age-old { color: var(--danger); font-weight: 600; }
</style>

<?php echo report_print_script(); ?>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
