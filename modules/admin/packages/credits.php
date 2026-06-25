<?php
$pageTitle = 'Student Credits';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('view', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction
ensure_credits_schema($pdo);  // DDL — outside any transaction

$search = trim($_GET['search'] ?? '');

// Students with their net credit total across all branches/levels.
$sql = "
    SELECT
        s.id,
        s.student_code,
        s.status,
        u.full_name,
        u.email,
        COALESCE(SUM(cl.delta), 0) AS net_credits,
        COUNT(DISTINCT CONCAT(cl.branch_id, '-', cl.level_id)) AS bucket_count
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN credit_ledger cl ON cl.student_id = s.id
";
$params = [];
if ($search !== '') {
    $sql .= "
        WHERE u.full_name LIKE :s1
           OR u.email LIKE :s2
           OR s.student_code LIKE :s3
    ";
    $params['s1'] = '%' . $search . '%';
    $params['s2'] = '%' . $search . '%';
    $params['s3'] = '%' . $search . '%';
}
$sql .= " GROUP BY s.id, s.student_code, s.status, u.full_name, u.email ORDER BY u.full_name";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

// Money owed for negative credits, valued PER BUCKET (branch+level) at that
// bucket's LOWEST active package price, then summed per student. credit_ledger
// stores no money amount, so this is an estimate at today's prices. A negative
// bucket whose branch+level has no active package can't be valued ("unpriced").
$owedByStudent = [];
$owedSql = "
    SELECT t.student_id,
           SUM(-t.bucket_balance)                           AS owed_credits,
           SUM(-t.bucket_balance * COALESCE(t.price, 0))     AS owed_rm,
           SUM(CASE WHEN t.price IS NULL THEN 1 ELSE 0 END)  AS unpriced_buckets
    FROM (
        SELECT cl.student_id, cl.branch_id, cl.level_id,
               SUM(cl.delta) AS bucket_balance,
               pkp.price_per_class AS price
        FROM credit_ledger cl
        LEFT JOIN (
            SELECT branch_id, level_id, MIN(price_per_class) AS price_per_class
            FROM packages
            WHERE status = 'ACTIVE'
            GROUP BY branch_id, level_id
        ) pkp ON pkp.branch_id = cl.branch_id AND pkp.level_id = cl.level_id
        GROUP BY cl.student_id, cl.branch_id, cl.level_id
        HAVING bucket_balance < 0
    ) t
    GROUP BY t.student_id
";
foreach ($pdo->query($owedSql) as $r) {
    $owedByStudent[(int)$r['student_id']] = [
        'credits'  => (int)$r['owed_credits'],
        'owed'     => (float)$r['owed_rm'],
        'unpriced' => (int)$r['unpriced_buckets'],
    ];
}

// Owed totals for the summary cards — summed over the (possibly filtered) list.
$totalOwed        = 0.0;
$totalOwedCredits = 0;
$studentsOwing    = 0;
$unpricedTotal    = 0;
foreach ($students as $st) {
    $o = $owedByStudent[(int)$st['id']] ?? null;
    if ($o && $o['credits'] > 0) {
        $studentsOwing++;
        $totalOwed        += $o['owed'];
        $totalOwedCredits += $o['credits'];
        $unpricedTotal    += $o['unpriced'];
    }
}

// Split into negative vs non-negative (positive + zero), preserving the
// alphabetical order from the query, and tally the summary counts.
$negative    = [];
$nonNegative = [];
foreach ($students as $st) {
    if ((int)$st['net_credits'] < 0) {
        $negative[] = $st;
    } else {
        $nonNegative[] = $st;
    }
}
// Negative table: most negative first. Positive/balanced table: most positive
// first. Equal balances keep the query's alphabetical order (stable sort, PHP 8).
usort($negative,    fn($a, $b) => (int)$a['net_credits'] <=> (int)$b['net_credits']);
usort($nonNegative, fn($a, $b) => (int)$b['net_credits'] <=> (int)$a['net_credits']);

$negCount  = count($negative);
$posCount  = 0;
$zeroCount = 0;
foreach ($nonNegative as $st) {
    if ((int)$st['net_credits'] > 0) { $posCount++; } else { $zeroCount++; }
}

/**
 * Render one credits table inside a content card. $danger tints the heading red
 * (used for the negative-credits group).
 */
function render_credit_table(string $title, string $subtitle, array $rows, string $emptyMsg, bool $danger, array $owed): void
{
    ?>
    <div class="content-card">
        <div class="page-title-row">
            <div>
                <h2 style="margin:0;<?php echo $danger ? 'color:#b00020;' : ''; ?>"><?php echo e($title); ?></h2>
                <?php if ($subtitle !== ''): ?>
                    <p class="muted-text" style="margin:4px 0 0;"><?php echo e($subtitle); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if (empty($rows)): ?>
            <p class="muted-text"><?php echo e($emptyMsg); ?></p>
        <?php else: ?>
        <div class="table-scroll">
            <table>
                <thead>
                <tr>
                    <th>Code</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Credit Buckets</th>
                    <th>Net Credits</th>
                    <th>Owed (RM)</th>
                    <th>Action</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $st):
                    $o = $owed[(int)$st['id']] ?? null;
                ?>
                    <tr>
                        <td data-label="Code"><?php echo e($st['student_code']); ?></td>
                        <td data-label="Name"><?php echo e($st['full_name']); ?></td>
                        <td data-label="Email"><?php echo e($st['email']); ?></td>
                        <td data-label="Credit Buckets"><?php echo (int)$st['bucket_count']; ?></td>
                        <td data-label="Net Credits">
                            <strong style="color:<?php echo (int)$st['net_credits'] < 0 ? '#b00020' : 'inherit'; ?>">
                                <?php echo (int)$st['net_credits']; ?>
                            </strong>
                        </td>
                        <td data-label="Owed (RM)">
                            <?php if ($o && $o['credits'] > 0): ?>
                                <strong style="color:#b00020;">RM<?php echo number_format((float)$o['owed'], 2); ?></strong>
                                <?php if ($o['unpriced'] > 0): ?><span title="Some negative credits have no active package price and are excluded">*</span><?php endif; ?>
                            <?php else: ?>
                                <span class="muted-text">—</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="">
                            <div class="table-actions">
                                <a href="credit-student.php?student_id=<?php echo e($st['id']); ?>">Manage Credits</a>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Credits</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <p><a href="index.php">&larr; Back to Packages</a></p>

        <!-- Summary cards -->
        <div class="dashboard-grid">
            <div class="dashboard-card" style="<?php echo $negCount > 0 ? 'border-left:3px solid #b00020;' : ''; ?>">
                <h3>Negative credits</h3>
                <div class="number" style="<?php echo $negCount > 0 ? 'color:#b00020;' : ''; ?>"><?php echo $negCount; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">students with net below zero</div>
            </div>
            <div class="dashboard-card" style="<?php echo $totalOwed > 0 ? 'border-left:3px solid #b00020;' : ''; ?>">
                <h3>Owed (RM)</h3>
                <div class="number" style="<?php echo $totalOwed > 0 ? 'color:#b00020;' : ''; ?>">RM<?php echo number_format($totalOwed, 2); ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">
                    <?php echo $totalOwedCredits; ?> credit<?php echo $totalOwedCredits === 1 ? '' : 's'; ?> · <?php echo $studentsOwing; ?> student<?php echo $studentsOwing === 1 ? '' : 's'; ?> owing
                </div>
            </div>
            <div class="dashboard-card">
                <h3>In credit</h3>
                <div class="number"><?php echo $posCount; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">positive net balance</div>
            </div>
            <div class="dashboard-card">
                <h3>Balanced</h3>
                <div class="number"><?php echo $zeroCount; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">zero net credits</div>
            </div>
        </div>
        <?php if ($unpricedTotal > 0): ?>
            <p class="muted-text" style="margin:-6px 0 0;font-size:12px;">
                * Some negative credits are at a branch/level with no active package price, so they can't be valued and are excluded from the amount owed.
            </p>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Credits by Student</h2>
                    <p class="muted-text">
                        Net credits = total purchased minus attended. Negative means the student
                        attended more classes than they paid credits for. <strong>Owed (RM)</strong> values
                        each negative branch/level balance at that level's lowest active package price.
                    </p>
                </div>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search student by name, code, email..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                </div>
            </form>
            <?php if ($search !== ''): ?>
                <p class="muted-text" style="margin:0;">Cards and tables below reflect your search. <a href="credits.php">Clear search</a></p>
            <?php endif; ?>
        </div>

        <?php
        render_credit_table(
            'Negative Credits (' . $negCount . ')',
            'Attended more classes than credits paid — these students owe credits.',
            $negative,
            $search !== '' ? 'No matching students have negative credits.' : 'No students currently have negative credits.',
            true,
            $owedByStudent
        );

        render_credit_table(
            'Positive & Balanced Credits (' . count($nonNegative) . ')',
            'Students with remaining credits or a zero balance. A net-positive student can still owe in one level — see Owed (RM).',
            $nonNegative,
            'No students found.',
            false,
            $owedByStudent
        );
        ?>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
