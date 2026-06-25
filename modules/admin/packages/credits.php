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
$deficit   = 0; // sum of negative balances (a negative number)
foreach ($nonNegative as $st) {
    if ((int)$st['net_credits'] > 0) { $posCount++; } else { $zeroCount++; }
}
foreach ($negative as $st) {
    $deficit += (int)$st['net_credits'];
}

/**
 * Render one credits table inside a content card. $danger tints the heading red
 * (used for the negative-credits group).
 */
function render_credit_table(string $title, string $subtitle, array $rows, string $emptyMsg, bool $danger): void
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
                    <th>Action</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $st): ?>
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
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">students who owe credits</div>
            </div>
            <div class="dashboard-card">
                <h3>In credit</h3>
                <div class="number"><?php echo $posCount; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">positive balance</div>
            </div>
            <div class="dashboard-card">
                <h3>Balanced</h3>
                <div class="number"><?php echo $zeroCount; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">zero net credits</div>
            </div>
            <div class="dashboard-card">
                <h3>Total deficit</h3>
                <div class="number" style="<?php echo $deficit < 0 ? 'color:#b00020;' : ''; ?>"><?php echo $deficit; ?></div>
                <div style="font-size:12px;color:#7a6657;margin-top:4px;">sum of negative balances</div>
            </div>
        </div>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Credits by Student</h2>
                    <p class="muted-text">
                        Net credits = total purchased minus attended. Negative means the student
                        attended more classes than they paid credits for.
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
            true
        );

        render_credit_table(
            'Positive & Balanced Credits (' . count($nonNegative) . ')',
            'Students with remaining credits or a zero balance.',
            $nonNegative,
            'No students found.',
            false
        );
        ?>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
