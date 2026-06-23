<?php
$pageTitle = 'Manage Student Credits';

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

$studentId = (int)($_GET['student_id'] ?? $_POST['student_id'] ?? 0);
if ($studentId <= 0) {
    redirect('modules/admin/packages/credits.php');
}

$stmt = $pdo->prepare("
    SELECT s.id, s.student_code, u.full_name, u.email
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $studentId]);
$student = $stmt->fetch();
if (!$student) {
    redirect('modules/admin/packages/credits.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'grant_package') {
        require_permission('create', 'module_packages');
        $packageId = (int)($_POST['package_id'] ?? 0);
        $note      = trim($_POST['note'] ?? '');
        if ($packageId <= 0) {
            $error = 'Please choose a package to grant.';
        } else {
            $ok = credit_grant_from_package($pdo, $studentId, $packageId, [
                'source_type' => 'manual',
                'note'        => $note !== '' ? $note : 'Manual package grant',
            ]);
            if ($ok) {
                audit_log('GRANT_CREDITS', 'PACKAGES',
                    'Granted package ID ' . $packageId . ' credits to student ID ' . $studentId);
                redirect('modules/admin/packages/credit-student.php?student_id=' . $studentId . '&saved=1');
            }
            $error = 'That package no longer exists.';
        }
    } elseif ($action === 'adjust') {
        require_permission('edit', 'module_packages');
        $branchId = (int)($_POST['branch_id'] ?? 0);
        $levelId  = (int)($_POST['level_id'] ?? 0);
        $delta    = (int)($_POST['delta'] ?? 0);
        $reason   = $_POST['reason'] ?? 'ADJUSTMENT';
        $note     = trim($_POST['note'] ?? '');

        if (!in_array($reason, ['ADJUSTMENT', 'REFUND'], true)) {
            $reason = 'ADJUSTMENT';
        }
        if ($branchId <= 0 || $levelId <= 0) {
            $error = 'Please choose a branch and level.';
        } elseif ($delta === 0) {
            $error = 'Credit amount must be a non-zero number (use a minus sign to deduct).';
        } else {
            credit_record($pdo, $studentId, $branchId, $levelId, $delta, $reason, ['note' => $note]);
            audit_log('ADJUST_CREDITS', 'PACKAGES',
                'Adjusted credits by ' . $delta . ' (' . $reason . ') for student ID ' . $studentId
                . ' branch ' . $branchId . ' level ' . $levelId);
            redirect('modules/admin/packages/credit-student.php?student_id=' . $studentId . '&saved=1');
        }
    }
}

$balances = credit_balances_for_student($pdo, $studentId);

$branches = $pdo->query("
    SELECT id, branch_code, branch_name FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name
")->fetchAll();

$levels = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE'
    ORDER BY p.name, l.sort_order, l.name
")->fetchAll();

$packages = $pdo->query("
    SELECT pk.id, pk.label, pk.class_count, pk.monthly_price,
           b.branch_name, l.name AS level_name, p.name AS programme_name
    FROM packages pk
    INNER JOIN branches   b ON pk.branch_id = b.id
    INNER JOIN levels     l ON pk.level_id  = l.id
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE pk.status = 'ACTIVE'
    ORDER BY b.branch_name, p.name, l.sort_order, l.name, pk.class_count
")->fetchAll();

$ledger = $pdo->prepare("
    SELECT cl.id, cl.delta, cl.reason, cl.note, cl.created_at,
           ub.full_name AS by_name,
           pk.label AS package_label,
           b.branch_name, l.name AS level_name, p.name AS programme_name
    FROM credit_ledger cl
    LEFT  JOIN users      ub ON cl.created_by = ub.id
    LEFT  JOIN packages   pk ON cl.package_id = pk.id
    INNER JOIN branches   b  ON cl.branch_id  = b.id
    INNER JOIN levels     l  ON cl.level_id   = l.id
    INNER JOIN programmes p  ON l.programme_id = p.id
    WHERE cl.student_id = :s
    ORDER BY cl.id DESC
    LIMIT 200
");
$ledger->execute(['s' => $studentId]);
$ledgerRows = $ledger->fetchAll();

$saved = isset($_GET['saved']);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Credits — <?php echo e($student['full_name']); ?></h1>
    </div>

    <div class="page-content">
        <p><a href="credits.php">&larr; Back to Student Credits</a></p>

        <?php if ($saved): ?>
            <div class="alert-success">Credits updated.</div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <h2><?php echo e($student['full_name']); ?>
                <span class="muted-text">(<?php echo e($student['student_code']); ?>)</span></h2>

            <h3>Current Balances</h3>
            <?php if (empty($balances)): ?>
                <p class="muted-text">No credit history yet. Grant a package or make an adjustment below.</p>
            <?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Branch</th>
                        <th>Programme</th>
                        <th>Level</th>
                        <th>Balance</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($balances as $bal): ?>
                        <tr>
                            <td data-label="Branch"><?php echo e($bal['branch_name']); ?></td>
                            <td data-label="Programme"><?php echo e($bal['programme_name']); ?></td>
                            <td data-label="Level"><?php echo e($bal['level_name']); ?></td>
                            <td data-label="Balance">
                                <strong style="color:<?php echo (int)$bal['balance'] < 0 ? '#b00020' : 'inherit'; ?>">
                                    <?php echo (int)$bal['balance']; ?>
                                </strong>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php if (can('create', 'module_packages')): ?>
        <div class="content-card">
            <h3>Grant a Package</h3>
            <p class="muted-text">Adds the package's class count as credits (a PURCHASE). In Phase 3 this happens automatically when a payment is recorded.</p>
            <?php if (empty($packages)): ?>
                <p class="muted-text">No active packages. <a href="index.php">Set up packages</a> first.</p>
            <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="grant_package">
                <input type="hidden" name="student_id" value="<?php echo e($studentId); ?>">

                <label>Package *</label>
                <select name="package_id" required class="form-control">
                    <option value="">-- Select Package --</option>
                    <?php
                    $currentGroup = null;
                    foreach ($packages as $pk):
                        $group = $pk['branch_name'] . ' · ' . $pk['programme_name'] . ' · ' . $pk['level_name'];
                        if ($group !== $currentGroup):
                            if ($currentGroup !== null) echo '</optgroup>';
                            $currentGroup = $group;
                            echo '<optgroup label="' . e($group) . '">';
                        endif;
                    ?>
                        <option value="<?php echo e($pk['id']); ?>">
                            <?php echo e($pk['label']); ?> — <?php echo (int)$pk['class_count']; ?> credits (RM<?php echo number_format((float)$pk['monthly_price'], 2); ?>)
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentGroup !== null) echo '</optgroup>'; ?>
                </select>

                <label>Note</label>
                <input name="note" class="form-control" placeholder="Optional reference (e.g. June payment)">

                <button type="submit" class="primary-btn">Grant Credits</button>
            </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (can('edit', 'module_packages')): ?>
        <div class="content-card">
            <h3>Manual Adjustment</h3>
            <p class="muted-text">Add or remove credits directly. Use a negative amount to deduct (e.g. a correction or refund).</p>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="action" value="adjust">
                <input type="hidden" name="student_id" value="<?php echo e($studentId); ?>">

                <label>Branch *</label>
                <select name="branch_id" required class="form-control">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?php echo e($br['id']); ?>"><?php echo e($br['branch_name']); ?> (<?php echo e($br['branch_code']); ?>)</option>
                    <?php endforeach; ?>
                </select>

                <label>Level *</label>
                <select name="level_id" required class="form-control">
                    <option value="">-- Select Level --</option>
                    <?php
                    $currentProgramme = null;
                    foreach ($levels as $l):
                        if ($l['programme_name'] !== $currentProgramme):
                            if ($currentProgramme !== null) echo '</optgroup>';
                            $currentProgramme = $l['programme_name'];
                            echo '<optgroup label="' . e($currentProgramme) . '">';
                        endif;
                    ?>
                        <option value="<?php echo e($l['id']); ?>"><?php echo e($l['level_name']); ?></option>
                    <?php endforeach; ?>
                    <?php if ($currentProgramme !== null) echo '</optgroup>'; ?>
                </select>

                <label>Credit Amount * <span class="muted-text">(negative to deduct)</span></label>
                <input type="number" name="delta" step="1" required class="form-control" placeholder="e.g. 4 or -1">

                <label>Reason *</label>
                <select name="reason" required class="form-control">
                    <option value="ADJUSTMENT">Adjustment</option>
                    <option value="REFUND">Refund</option>
                </select>

                <label>Note</label>
                <input name="note" class="form-control" placeholder="Why this adjustment was made">

                <button type="submit" class="primary-btn">Apply Adjustment</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="content-card">
            <h3>Ledger History</h3>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Date</th>
                        <th>Branch</th>
                        <th>Level</th>
                        <th>Change</th>
                        <th>Reason</th>
                        <th>Detail</th>
                        <th>By</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($ledgerRows)): ?>
                        <tr><td data-label="" colspan="7">No ledger entries yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($ledgerRows as $row): ?>
                        <tr>
                            <td data-label="Date"><?php echo e(date('Y-m-d H:i', strtotime($row['created_at']))); ?></td>
                            <td data-label="Branch"><?php echo e($row['branch_name']); ?></td>
                            <td data-label="Level"><?php echo e($row['programme_name'] . ' · ' . $row['level_name']); ?></td>
                            <td data-label="Change">
                                <strong style="color:<?php echo (int)$row['delta'] < 0 ? '#b00020' : '#1a7f37'; ?>">
                                    <?php echo (int)$row['delta'] > 0 ? '+' : ''; ?><?php echo (int)$row['delta']; ?>
                                </strong>
                            </td>
                            <td data-label="Reason"><?php echo e(credit_reason_options()[$row['reason']] ?? $row['reason']); ?></td>
                            <td data-label="Detail">
                                <?php
                                $detail = $row['package_label'] ? 'Package: ' . $row['package_label'] : '';
                                if ($row['note']) {
                                    $detail = $detail ? $detail . ' — ' . $row['note'] : $row['note'];
                                }
                                echo $detail ? e($detail) : '<span class="muted-text">-</span>';
                                ?>
                            </td>
                            <td data-label="By"><?php echo e($row['by_name'] ?? 'System'); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
