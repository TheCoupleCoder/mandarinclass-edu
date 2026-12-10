<?php
/**
 * One student — everything in one place (admin, portal redesign).
 *
 * Every action reuses the existing endpoint and comes back here (return_to):
 *   Change level      → attendance/promote-level.php (same credit-conversion popup)
 *   Enrol / drop      → students/classes.php
 *   Add / correct credits → packages/credit-student.php
 *   Return deposit    → billing/return-deposit.php
 *   Take payment      → billing/sell-package.php?student_id=
 *   Edit details, reset password, deactivate, delete → the existing pages.
 */
$pageTitle = 'Student';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('view', 'module_students');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_packages_schema($pdo);
ensure_credits_schema($pdo);
ensure_student_levels_schema($pdo);
ensure_student_learner_type_column($pdo);
ensure_deposits_schema($pdo);
ensure_package_billing_columns($pdo);
ensure_enrollment_history_table($pdo);

$studentId = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("
    SELECT s.*, u.id AS user_id, u.username, u.full_name, u.email, u.mobile_number, u.gender, u.date_of_birth,
           u.id_number, u.address1, u.address2, u.city, u.state, u.postcode, u.last_login, u.status AS user_status
    FROM students s INNER JOIN users u ON u.id = s.user_id
    WHERE s.id = :id LIMIT 1
");
$stmt->execute(['id' => $studentId]);
$st = $stmt->fetch();
if (!$st) {
    render_error_page('Student not found.', 404);
}
require_student_branch_access($pdo, $studentId);

$tab = $_GET['tab'] ?? 'classes';
if (!in_array($tab, ['classes', 'credits', 'payments', 'attendance', 'details'], true)) {
    $tab = 'classes';
}
$self = 'modules/admin/students/view.php?id=' . $studentId;
$returnTo = static fn(string $t): string => $self . '&tab=' . $t;

$bStmt = $pdo->prepare("SELECT b.id, b.branch_name FROM student_branches sb JOIN branches b ON b.id = sb.branch_id WHERE sb.student_id = :s ORDER BY b.branch_name");
$bStmt->execute(['s' => $studentId]);
$branches = $bStmt->fetchAll();
$branchIds = array_map(fn($b) => (int)$b['id'], $branches);

$level = student_current_level($pdo, $studentId);
$balance = $level ? credit_balance($pdo, $studentId, (int)$level['level_id']) : null;
$owedMap = credit_owed_by_student($pdo);
$owed = $owedMap[$studentId]['owed'] ?? 0;

$levelOptions = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' ORDER BY p.name, l.sort_order, l.name
")->fetchAll();
$canConvertCredits = can_convert_credits_on_promotion();
$priceLow  = $canConvertCredits ? level_prices_map($pdo, 'MIN') : [];
$priceHigh = $canConvertCredits ? level_prices_map($pdo, 'MAX') : [];

// Classes
$cStmt = $pdo->prepare("
    SELECT c.id, c.class_name, c.class_code, COALESCE(c.is_online, 0) AS is_online, b.branch_name, sc.created_at,
           (SELECT GROUP_CONCAT(CONCAT(LEFT(cs.day_of_week, 3), ' ', TIME_FORMAT(cs.start_time, '%l:%i %p')) SEPARATOR ', ')
              FROM class_sessions cs WHERE cs.class_id = c.id AND cs.status = 'ACTIVE') AS sessions
    FROM student_classes sc JOIN classes c ON c.id = sc.class_id JOIN branches b ON b.id = c.branch_id
    WHERE sc.student_id = :s ORDER BY c.class_name
");
$cStmt->execute(['s' => $studentId]);
$myClasses = $cStmt->fetchAll();
$enrolledIds = array_map(fn($c) => (int)$c['id'], $myClasses);
$available = [];
if ($branchIds) {
    $ph = implode(',', array_fill(0, count($branchIds), '?'));
    $aStmt = $pdo->prepare("
        SELECT c.id, c.class_name, b.branch_name, COALESCE(c.is_online, 0) AS is_online,
               (SELECT GROUP_CONCAT(CONCAT(LEFT(cs.day_of_week, 3), ' ', TIME_FORMAT(cs.start_time, '%l:%i %p')) SEPARATOR ', ')
                  FROM class_sessions cs WHERE cs.class_id = c.id AND cs.status = 'ACTIVE') AS sessions
        FROM classes c JOIN branches b ON b.id = c.branch_id
        WHERE c.status = 'ACTIVE' AND c.branch_id IN ($ph) ORDER BY c.class_name
    ");
    $aStmt->execute($branchIds);
    $available = array_values(array_filter($aStmt->fetchAll(), fn($c) => !in_array((int)$c['id'], $enrolledIds, true)));
}

// Credits
$balances = credit_balances_for_student($pdo, $studentId);
$ledgerStmt = $pdo->prepare("
    SELECT cl.created_at, cl.delta, cl.reason, cl.note, l.name AS level_name, u.full_name AS by_name
    FROM credit_ledger cl JOIN levels l ON l.id = cl.level_id LEFT JOIN users u ON u.id = cl.created_by
    WHERE cl.student_id = :s ORDER BY cl.created_at DESC, cl.id DESC LIMIT 15
");
$ledgerStmt->execute(['s' => $studentId]);
$ledger = $ledgerStmt->fetchAll();
$pkgOptions = $pdo->query("
    SELECT pk.id, pk.class_count, pk.monthly_price, l.name AS level_name, p.name AS programme_name
    FROM packages pk JOIN levels l ON l.id = pk.level_id JOIN programmes p ON p.id = l.programme_id
    WHERE pk.status = 'ACTIVE' ORDER BY p.name, l.sort_order, pk.class_count
")->fetchAll();

// Payments
$payStmt = $pdo->prepare("
    SELECT scp.id, scp.amount_due, scp.amount_paid, scp.payment_status, scp.due_date, scp.billing_period_start,
           scp.package_id, scp.item_label, scp.created_at, " . billing_item_columns() . "
    FROM student_class_payments scp " . billing_item_joins() . "
    WHERE scp.student_id = :s ORDER BY scp.created_at DESC, scp.id DESC LIMIT 20
");
$payStmt->execute(['s' => $studentId]);
$bills = $payStmt->fetchAll();
$unpaid = 0.0;
foreach ($bills as $b) {
    if (in_array($b['payment_status'], ['UNPAID', 'PARTIAL'], true)) {
        $unpaid += (float)$b['amount_due'] - (float)$b['amount_paid'];
    }
}
$deposits = student_deposits_for_student($pdo, $studentId);
$heldDeposit = 0.0;
foreach ($deposits as $d) {
    if ($d['status'] === 'HELD') {
        $heldDeposit += (float)$d['amount'];
    }
}

// Attendance
$attStmt = $pdo->prepare("
    SELECT a.attendance_date, a.status, a.remarks, c.class_name, b.branch_name, u.full_name AS teacher
    FROM attendance a JOIN classes c ON c.id = a.class_id JOIN branches b ON b.id = c.branch_id
    LEFT JOIN teachers t ON t.id = a.teacher_id LEFT JOIN users u ON u.id = t.user_id
    WHERE a.student_id = :s ORDER BY a.attendance_date DESC LIMIT 20
");
$attStmt->execute(['s' => $studentId]);
$attendance = $attStmt->fetchAll();

$rm = static fn(float $v): string => 'RM ' . number_format($v, 2);
$statusTag = ['PRESENT' => ['Present', 'rd-tag-ok'], 'LATE' => ['Late', 'rd-tag-warn'], 'ABSENT' => ['Absent', 'rd-tag-bad'], 'MC' => ['MC', 'rd-tag-info'], 'HOLIDAY' => ['Holiday', 'rd-tag-neutral']];
$billTag = ['PAID' => 'rd-tag-ok', 'PARTIAL' => 'rd-tag-warn', 'UNPAID' => 'rd-tag-bad', 'WAIVED' => 'rd-tag-neutral'];
$pageTitle = $st['full_name'];
$avatarHtml = render_avatar(get_user_avatar($pdo, (int)$st['user_id']), $st['full_name'], 'avatar-lg');

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div><a href="index.php" class="rd-back">← Students</a><h1><?php echo e($st['full_name']); ?></h1></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <?php
        // One-time "just created" panel from New student (password shown once).
        $justCreated = $_SESSION['rd_new_student'] ?? null;
        if ($justCreated && (int)$justCreated['student_id'] === $studentId):
            unset($_SESSION['rd_new_student']);
        ?>
            <div class="rd-done" role="status">
                <div class="rd-done-title">&#10003; <?php echo e($st['full_name']); ?> is set up</div>
                <div style="margin-top:8px;line-height:1.7;">Username <strong><?php echo e($justCreated['username']); ?></strong> · temporary password
                    <strong style="font-family:monospace;font-size:16px;"><?php echo e($justCreated['temp_password']); ?></strong>
                    · student code <?php echo e($justCreated['student_code']); ?><br>
                    <?php echo $justCreated['emailed'] ? 'Login details were emailed to ' . e($st['email']) . '.' : '<strong>Email was not sent</strong> — copy the password now and give it to the student. It is not shown again.'; ?></div>
                <div class="rd-row" style="margin-top:14px;">
                    <?php if ($justCreated['pay'] === 'now' && can('create', 'module_billing')): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php?student_id=<?php echo $studentId; ?>&new=1">Take first payment</a><?php endif; ?>
                    <?php if ($justCreated['pay'] === 'bill' && can('create', 'module_billing')): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/billing/first-invoice.php?student_id=<?php echo $studentId; ?>">Create first bill</a><?php endif; ?>
                    <a class="rd-btn rd-btn-ghost" href="new.php">Add another student</a>
                </div>
            </div>
        <?php endif; ?>

        <section class="rd-card rd-stack" style="gap:16px;">
            <div class="rd-row" style="gap:16px 22px;">
                <?php echo $avatarHtml; ?>
                <div class="rd-grow">
                    <div class="rd-row" style="gap:6px 10px;">
                        <span class="rd-muted"><?php echo e($st['student_code']); ?> · <?php echo e(implode(', ', array_column($branches, 'branch_name')) ?: 'No branch'); ?><?php echo $st['mobile_number'] ? ' · ' . e($st['mobile_number']) : ''; ?></span>
                        <?php echo status_pill($st['status']); ?>
                        <?php if ($st['learner_type']): ?><span class="rd-tag <?php echo $st['learner_type'] === 'KID' ? 'rd-tag-warn' : 'rd-tag-info'; ?>"><?php echo e(learner_type_label($st['learner_type'])); ?></span><?php endif; ?>
                        <span class="rd-tag rd-tag-neutral">Level: <?php echo e($level ? $level['programme_name'] . ' · ' . $level['level_name'] : 'not set'); ?></span>
                        <?php if (can('edit', 'module_students')): ?><button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-toggle" data-target="lvlPanel">Change level</button><?php endif; ?>
                    </div>
                </div>
                <div class="rd-row">
                    <?php if (can('create', 'module_billing') && $st['status'] === 'ACTIVE'): ?><a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php?student_id=<?php echo $studentId; ?>">Take payment</a><?php endif; ?>
                    <?php if (can('edit', 'module_students')): ?><a class="rd-btn rd-btn-ghost" href="?id=<?php echo $studentId; ?>&tab=classes#enrol">Enrol in a class</a><?php endif; ?>
                </div>
            </div>

            <?php if (can('edit', 'module_students')): ?>
            <div class="rd-panel level-edit-row" id="lvlPanel" hidden>
                <div class="rd-field" style="flex:1 1 280px;">
                    <label for="lvlSel">New level</label>
                    <select id="lvlSel" class="rd-input level-assign-sel" data-student="<?php echo $studentId; ?>"
                            data-old-level-id="<?php echo $level ? (int)$level['level_id'] : ''; ?>"
                            data-old-level-label="<?php echo $level ? e($level['programme_name'] . ' · ' . $level['level_name']) : ''; ?>"
                            data-old-balance="<?php echo (int)($balance ?? 0); ?>"
                            data-old-price-low="<?php echo ($level && isset($priceLow[(int)$level['level_id']])) ? e($priceLow[(int)$level['level_id']]) : ''; ?>"
                            data-old-price-high="<?php echo ($level && isset($priceHigh[(int)$level['level_id']])) ? e($priceHigh[(int)$level['level_id']]) : ''; ?>">
                        <option value="">— Choose —</option>
                        <?php $prog = null; foreach ($levelOptions as $lo):
                            if ($lo['programme_name'] !== $prog) { if ($prog !== null) echo '</optgroup>'; $prog = $lo['programme_name']; echo '<optgroup label="' . e($prog) . '">'; } ?>
                            <option value="<?php echo (int)$lo['id']; ?>" data-label="<?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?>"
                                    data-price-low="<?php echo isset($priceLow[(int)$lo['id']]) ? e($priceLow[(int)$lo['id']]) : ''; ?>"
                                    data-price-high="<?php echo isset($priceHigh[(int)$lo['id']]) ? e($priceHigh[(int)$lo['id']]) : ''; ?>"
                                    <?php echo ($level && (int)$level['level_id'] === (int)$lo['id']) ? 'selected' : ''; ?>><?php echo e($lo['level_name']); ?></option>
                        <?php endforeach; if ($prog !== null) echo '</optgroup>'; ?>
                    </select>
                </div>
                <div class="rd-muted" style="flex:1 1 260px;">Same level at every branch. If they have credits left, you'll be asked whether to move them to the new level.</div>
                <span class="rd-muted level-assign-status"></span>
            </div>
            <?php endif; ?>

            <div class="rd-tiles">
                <div class="rd-tile"><div class="rd-muted">Credits left</div><div class="rd-tile-v <?php echo ($balance ?? 0) < 0 ? 'rd-neg' : ''; ?>"><?php echo $balance === null ? '—' : (int)$balance; ?></div>
                    <div class="rd-muted rd-small"><?php echo $owed > 0 ? 'Owes ' . e($rm($owed)) : ($level ? 'On ' . e($level['level_name']) : 'Set a level to use credits'); ?></div></div>
                <div class="rd-tile <?php echo $unpaid > 0 ? 'rd-tile-warn' : ''; ?>"><div class="rd-muted">Unpaid bills</div><div class="rd-tile-v"><?php echo e($rm($unpaid)); ?></div></div>
                <div class="rd-tile"><div class="rd-muted">Deposit held</div><div class="rd-tile-v"><?php echo e($rm($heldDeposit)); ?></div></div>
                <div class="rd-tile"><div class="rd-muted">Classes</div><div class="rd-tile-v"><?php echo count($myClasses); ?></div></div>
            </div>
        </section>

        <nav class="rd-tabs" aria-label="Student sections">
            <?php foreach (['classes' => 'Classes', 'credits' => 'Credits', 'payments' => 'Payments', 'attendance' => 'Attendance', 'details' => 'Details & account'] as $k => $lab): ?>
                <a href="?id=<?php echo $studentId; ?>&tab=<?php echo $k; ?>" class="<?php echo $tab === $k ? 'is-on' : ''; ?>" <?php echo $tab === $k ? 'aria-current="page"' : ''; ?>><?php echo $lab; ?></a>
            <?php endforeach; ?>
        </nav>

        <?php if ($tab === 'classes'): ?>
        <section class="rd-card rd-stack" style="gap:14px;">
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:600px;">
                <thead><tr><th>Class</th><th>Where</th><th>When</th><th>Since</th><th></th></tr></thead>
                <tbody>
                <?php if (!$myClasses): ?><tr><td colspan="5" class="rd-muted">Not enrolled in any class yet.</td></tr><?php endif; ?>
                <?php foreach ($myClasses as $c): ?>
                    <tr><td style="font-weight:600;"><?php echo e($c['class_name']); ?></td><td><?php echo e($c['is_online'] ? 'Online' : $c['branch_name']); ?></td><td><?php echo e($c['sessions'] ?: '—'); ?></td><td><?php echo e(friendly_date($c['created_at'])); ?></td>
                        <td class="rd-r"><?php if (can('edit', 'module_students')): ?>
                            <form method="post" action="classes.php" onsubmit="return confirm('Drop <?php echo e(addslashes($st['full_name'])); ?> from <?php echo e(addslashes($c['class_name'])); ?>? Attendance history is kept.');" style="margin:0;">
                                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                <input type="hidden" name="student_id" value="<?php echo $studentId; ?>"><input type="hidden" name="class_id" value="<?php echo (int)$c['id']; ?>">
                                <input type="hidden" name="action" value="drop"><input type="hidden" name="return_to" value="<?php echo e($returnTo('classes')); ?>">
                                <button type="submit" class="rd-btn rd-btn-danger rd-btn-sm">Drop</button>
                            </form>
                        <?php endif; ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if (can('edit', 'module_students')): ?>
            <form method="post" action="classes.php" class="rd-panel" id="enrol">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="student_id" value="<?php echo $studentId; ?>">
                <input type="hidden" name="action" value="enroll"><input type="hidden" name="return_to" value="<?php echo e($returnTo('classes')); ?>">
                <div class="rd-field" style="flex:1 1 320px;">
                    <label for="enc">Enrol in another class</label>
                    <select id="enc" name="class_id" class="rd-input" required>
                        <option value="">Choose a class…</option>
                        <?php foreach ($available as $a): ?><option value="<?php echo (int)$a['id']; ?>"><?php echo e($a['class_name'] . ' · ' . ($a['is_online'] ? 'Online' : $a['branch_name']) . ($a['sessions'] ? ' · ' . $a['sessions'] : '')); ?></option><?php endforeach; ?>
                    </select>
                    <span class="rd-hint">Classes at <?php echo e(implode(', ', array_column($branches, 'branch_name')) ?: 'their branches'); ?>. Timetable clashes are checked.</span>
                </div>
                <button type="submit" class="rd-btn rd-btn-primary">Enrol</button>
            </form>
            <?php endif; ?>
        </section>

        <?php elseif ($tab === 'credits'): ?>
        <section class="rd-card rd-stack" style="gap:16px;">
            <div class="rd-row rd-between">
                <h2 class="rd-h2">Credits by level</h2>
                <?php if (can('edit', 'module_packages') || can('edit', 'module_billing')): ?>
                <div class="rd-row">
                    <button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-toggle" data-target="addCr">Add credits</button>
                    <button type="button" class="rd-btn rd-btn-ghost rd-btn-sm js-toggle" data-target="setCr">Correct balance</button>
                </div>
                <?php endif; ?>
            </div>
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:420px;">
                <thead><tr><th>Programme</th><th>Level</th><th class="rd-r">Balance</th></tr></thead>
                <tbody>
                <?php if (!$balances): ?><tr><td colspan="3" class="rd-muted">No credits recorded yet.</td></tr><?php endif; ?>
                <?php foreach ($balances as $b): ?><tr><td><?php echo e($b['programme_name']); ?></td><td><?php echo e($b['level_name']); ?></td><td class="rd-r <?php echo (int)$b['balance'] < 0 ? 'rd-neg' : ''; ?>"><?php echo (int)$b['balance']; ?></td></tr><?php endforeach; ?>
                </tbody>
            </table></div>

            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/packages/credit-student.php" class="rd-panel" id="addCr" hidden>
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="student_id" value="<?php echo $studentId; ?>"><input type="hidden" name="return_to" value="<?php echo e($returnTo('credits')); ?>">
                <div class="rd-field"><label>How</label>
                    <div class="rd-seg"><button type="button" class="js-crmode" data-mode="grant_package" aria-pressed="true">From a package</button><button type="button" class="js-crmode" data-mode="adjust" aria-pressed="false">Manual amount</button></div></div>
                <input type="hidden" name="action" value="grant_package" class="js-craction">
                <div class="rd-field js-crpkg" style="flex:1 1 260px;"><label for="crp">Package</label>
                    <select id="crp" name="package_id" class="rd-input"><?php foreach ($pkgOptions as $pk): ?><option value="<?php echo (int)$pk['id']; ?>"><?php echo e($pk['programme_name'] . ' · ' . $pk['level_name'] . ' · ' . $pk['class_count'] . ' classes'); ?></option><?php endforeach; ?></select>
                    <span class="rd-hint">Counts as a purchase. Normally added automatically when a payment is recorded.</span></div>
                <div class="rd-field js-crman" hidden><label for="crl">Level</label>
                    <select id="crl" name="level_id" class="rd-input"><?php foreach ($levelOptions as $lo): ?><option value="<?php echo (int)$lo['id']; ?>" <?php echo ($level && (int)$level['level_id'] === (int)$lo['id']) ? 'selected' : ''; ?>><?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?></option><?php endforeach; ?></select></div>
                <div class="rd-field js-crman" hidden><label for="crd">Credits (+/−)</label><input id="crd" name="delta" type="number" class="rd-input" value="1" style="width:110px;"></div>
                <div class="rd-field js-crman" hidden><label for="crr">Reason</label><select id="crr" name="reason" class="rd-input"><option value="ADJUSTMENT">Correction</option><option value="REFUND">Refund</option></select></div>
                <div class="rd-field" style="flex:1 1 220px;"><label for="crn">Note</label><input id="crn" name="note" class="rd-input" placeholder="e.g. Replacement for cancelled class"></div>
                <button type="submit" class="rd-btn rd-btn-primary">Add</button>
            </form>

            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/packages/credit-student.php" class="rd-panel" id="setCr" hidden>
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="student_id" value="<?php echo $studentId; ?>"><input type="hidden" name="action" value="set_balance"><input type="hidden" name="return_to" value="<?php echo e($returnTo('credits')); ?>">
                <div class="rd-field"><label for="sbl">Level</label><select id="sbl" name="level_id" class="rd-input"><?php foreach ($levelOptions as $lo): ?><option value="<?php echo (int)$lo['id']; ?>" <?php echo ($level && (int)$level['level_id'] === (int)$lo['id']) ? 'selected' : ''; ?>><?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?></option><?php endforeach; ?></select></div>
                <div class="rd-field"><label for="sbt">New balance</label><input id="sbt" name="target" type="number" step="1" class="rd-input" required value="<?php echo (int)($balance ?? 0); ?>" style="width:120px;"></div>
                <div class="rd-field"><label for="sbr">Reason</label><select id="sbr" name="reason" class="rd-input"><option value="ADJUSTMENT">Correction</option><option value="REFUND">Refund</option></select></div>
                <div class="rd-field" style="flex:1 1 240px;"><label for="sbn">Why (required)</label><input id="sbn" name="note" class="rd-input" required placeholder="Why the balance is being changed"></div>
                <button type="submit" class="rd-btn rd-btn-primary">Save balance</button>
            </form>

            <h2 class="rd-h2" style="margin-top:6px;">History</h2>
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:600px;">
                <thead><tr><th>Date</th><th>What happened</th><th>Level</th><th class="rd-r">Change</th><th>By</th></tr></thead>
                <tbody>
                <?php if (!$ledger): ?><tr><td colspan="5" class="rd-muted">No history yet.</td></tr><?php endif; ?>
                <?php foreach ($ledger as $l): ?>
                    <tr><td style="white-space:nowrap;"><?php echo e(date('j M Y', strtotime($l['created_at']))); ?></td>
                        <td><?php echo e(credit_reason_options()[$l['reason']] ?? $l['reason']); ?><?php echo $l['note'] ? ' — ' . e($l['note']) : ''; ?></td>
                        <td><?php echo e($l['level_name']); ?></td>
                        <td class="rd-r <?php echo (int)$l['delta'] < 0 ? 'rd-neg' : ''; ?>"><?php echo ((int)$l['delta'] > 0 ? '+' : '') . (int)$l['delta']; ?></td>
                        <td class="rd-muted"><?php echo e($l['by_name'] ?? '—'); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <a href="<?php echo BASE_URL; ?>/modules/admin/packages/credit-student.php?student_id=<?php echo $studentId; ?>" class="rd-small">Full credit history →</a>
        </section>

        <?php elseif ($tab === 'payments'): ?>
        <section class="rd-card rd-stack" style="gap:16px;">
            <div class="rd-row rd-between">
                <h2 class="rd-h2">Bills and payments</h2>
                <?php if (can('create', 'module_billing') && $st['status'] === 'ACTIVE'): ?><a class="rd-btn rd-btn-primary rd-btn-sm" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php?student_id=<?php echo $studentId; ?>">Take payment</a><?php endif; ?>
            </div>
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:640px;">
                <thead><tr><th>Date</th><th>For</th><th class="rd-r">Amount</th><th class="rd-r">Paid</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (!$bills): ?><tr><td colspan="6" class="rd-muted">No bills yet.</td></tr><?php endif; ?>
                <?php foreach ($bills as $b): ?>
                    <tr><td style="white-space:nowrap;"><?php echo e(date('j M Y', strtotime($b['created_at']))); ?></td><td><?php echo e(billing_item_label($b)); ?></td>
                        <td class="rd-r"><?php echo e($rm((float)$b['amount_due'])); ?></td><td class="rd-r"><?php echo e($rm((float)$b['amount_paid'])); ?></td>
                        <td><span class="rd-tag <?php echo $billTag[$b['payment_status']] ?? 'rd-tag-neutral'; ?>"><?php echo e(ucfirst(strtolower($b['payment_status']))); ?></span></td>
                        <td class="rd-r"><a href="<?php echo BASE_URL; ?>/modules/admin/billing/view.php?id=<?php echo (int)$b['id']; ?>">Open</a></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <h2 class="rd-h2">Deposit</h2>
            <?php if (!$deposits): ?><div class="rd-muted">No deposit taken.</div><?php endif; ?>
            <?php foreach ($deposits as $d): ?>
                <div class="rd-panel" style="justify-content:space-between;align-items:center;">
                    <div><div style="font-weight:600;"><?php echo e($rm((float)$d['amount'])); ?> · <?php echo $d['status'] === 'HELD' ? 'held since ' . e(friendly_date($d['collected_at'])) : 'returned ' . e(friendly_date($d['returned_at'])) . ' (' . e($rm((float)$d['returned_amount'])) . ')'; ?></div></div>
                    <?php if ($d['status'] === 'HELD' && can('edit', 'module_billing')): ?><button type="button" class="rd-btn rd-btn-ghost js-toggle" data-target="ret<?php echo (int)$d['id']; ?>">Return deposit</button><?php endif; ?>
                </div>
                <?php if ($d['status'] === 'HELD' && can('edit', 'module_billing')): ?>
                <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/billing/return-deposit.php?id=<?php echo (int)$d['id']; ?>" class="rd-panel" id="ret<?php echo (int)$d['id']; ?>" hidden
                      onsubmit="return confirm('Record this deposit as returned?');">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="return_to" value="<?php echo e($returnTo('payments')); ?>">
                    <div class="rd-field"><label for="ra<?php echo (int)$d['id']; ?>">Amount returned (RM)</label><input id="ra<?php echo (int)$d['id']; ?>" name="returned_amount" type="number" step="0.01" min="0.01" max="<?php echo e($d['amount']); ?>" class="rd-input" value="<?php echo e($d['amount']); ?>" style="width:150px;"></div>
                    <div class="rd-field"><label for="rmth<?php echo (int)$d['id']; ?>">How</label><select id="rmth<?php echo (int)$d['id']; ?>" name="returned_method" class="rd-input"><?php foreach (['CASH' => 'Cash', 'BANK_TRANSFER' => 'Bank transfer', 'ONLINE_TRANSFER' => 'Online transfer', 'CARD' => 'Card', 'E_WALLET' => 'E-wallet', 'OTHER' => 'Other'] as $mv => $ml): ?><option value="<?php echo $mv; ?>"><?php echo $ml; ?></option><?php endforeach; ?></select></div>
                    <div class="rd-field" style="flex:1 1 200px;"><label for="rn<?php echo (int)$d['id']; ?>">Note</label><input id="rn<?php echo (int)$d['id']; ?>" name="note" class="rd-input" placeholder="Optional"></div>
                    <button type="submit" class="rd-btn rd-btn-primary">Confirm return</button>
                </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </section>

        <?php elseif ($tab === 'attendance'): ?>
        <section class="rd-card">
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:600px;">
                <thead><tr><th>Date</th><th>Class</th><th>Teacher</th><th>Status</th><th>Remark</th></tr></thead>
                <tbody>
                <?php if (!$attendance): ?><tr><td colspan="5" class="rd-muted">No attendance yet.</td></tr><?php endif; ?>
                <?php foreach ($attendance as $a): $t = $statusTag[$a['status']] ?? [$a['status'], 'rd-tag-neutral']; ?>
                    <tr><td style="white-space:nowrap;"><?php echo e(date('D j M Y', strtotime($a['attendance_date']))); ?></td><td><?php echo e($a['class_name'] . ' · ' . $a['branch_name']); ?></td><td><?php echo e($a['teacher'] ?? '—'); ?></td>
                        <td><span class="rd-tag <?php echo $t[1]; ?>"><?php echo e($t[0]); ?></span></td><td class="rd-muted"><?php echo e($a['remarks']); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <div class="rd-muted rd-small" style="margin-top:10px;">Latest 20 marks. The full record is on their <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?student_id=<?php echo $studentId; ?>">profile</a> and in Reports › Attendance.</div>
        </section>

        <?php else: ?>
        <section class="rd-card">
            <div class="rd-row rd-between" style="margin-bottom:14px;">
                <h2 class="rd-h2">Details</h2>
                <div class="rd-row">
                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?student_id=<?php echo $studentId; ?>" class="rd-btn rd-btn-ghost rd-btn-sm">Full profile</a>
                    <?php if (can('edit', 'module_students')): ?><a href="<?php echo BASE_URL; ?>/modules/admin/users/edit.php?id=<?php echo (int)$st['user_id']; ?>" class="rd-btn rd-btn-ghost rd-btn-sm">Edit details</a><?php endif; ?>
                </div>
            </div>
            <div class="rd-grid">
                <?php foreach ([
                    'Username' => $st['username'], 'Email' => $st['email'], 'Mobile' => $st['mobile_number'], 'IC / passport' => $st['id_number'],
                    'Date of birth' => friendly_date($st['date_of_birth']), 'Kids / adult' => learner_type_label($st['learner_type']),
                    'Enrolled since' => friendly_date($st['enrollment_date']), 'Last login' => $st['last_login'] ? format_datetime_smart($st['last_login']) : 'Never',
                    'Address' => trim(implode(', ', array_filter([$st['address1'], $st['address2'], trim($st['postcode'] . ' ' . $st['city']), $st['state']]))) ?: '—',
                    'Remarks' => $st['remarks'] ?: '—',
                ] as $k => $v): ?>
                    <div><div class="rd-label" style="color:var(--text-muted);font-size:12px;text-transform:uppercase;letter-spacing:.05em;"><?php echo e($k); ?></div><div style="margin-top:3px;color:var(--text-main);"><?php echo e($v ?: '—'); ?></div></div>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="rd-card rd-stack" style="gap:14px;">
            <h2 class="rd-h2">Account</h2>
            <div class="rd-row">
                <?php if (can('edit', 'module_users') || can('edit', 'module_students')): ?><a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/users/reset-password.php?id=<?php echo (int)$st['user_id']; ?>">Reset password</a><?php endif; ?>
                <?php if (can('edit', 'module_students')): ?>
                <form method="post" action="toggle-status.php" style="margin:0;" onsubmit="return confirm('<?php echo $st['status'] === 'ACTIVE' ? 'Deactivate this student? They can\\\'t log in; all history is kept.' : 'Reactivate this student?'; ?>');">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>"><input type="hidden" name="id" value="<?php echo $studentId; ?>"><input type="hidden" name="return_to" value="<?php echo e($returnTo('details')); ?>">
                    <button type="submit" class="rd-btn <?php echo $st['status'] === 'ACTIVE' ? 'rd-btn-danger' : 'rd-btn-ghost'; ?>"><?php echo $st['status'] === 'ACTIVE' ? 'Deactivate' : 'Reactivate'; ?></button>
                </form>
                <?php endif; ?>
                <?php if (can('delete', 'module_students')): ?><a class="rd-btn rd-btn-danger" href="delete-confirm.php?id=<?php echo $studentId; ?>">Delete</a><?php endif; ?>
            </div>
            <?php if ($heldDeposit > 0 && $st['status'] === 'ACTIVE'): ?><div class="rd-notice">They have a <?php echo e($rm($heldDeposit)); ?> deposit held — return it from the Payments tab if they're leaving.</div><?php endif; ?>
            <div class="rd-muted rd-small">Deactivated students can't log in but all history is kept. Delete is only for accounts created by mistake.</div>
            <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/impersonate.php" class="rd-row" style="border-top:1px solid var(--border-light);padding-top:14px;">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="action" value="start"><input type="hidden" name="username" value="<?php echo e($st['username']); ?>">
                <label for="impPw" class="rd-label">Login as this student</label>
                <input id="impPw" type="password" name="confirm_password" required placeholder="Your password" autocomplete="off" class="rd-input" style="width:auto;">
                <button type="submit" class="rd-btn rd-btn-ghost">Login as</button>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>

<script>window.LEVEL_PROMOTE_CAN_CONVERT = <?php echo $canConvertCredits ? 'true' : 'false'; ?>;</script>
<script src="<?php echo BASE_URL; ?>/assets/js/level-promote.js"></script>
<script>
(function () {
    document.querySelectorAll('.js-toggle').forEach(function (b) {
        b.addEventListener('click', function () { var el = document.getElementById(b.getAttribute('data-target')); el.hidden = !el.hidden; });
    });
    document.querySelectorAll('.js-crmode').forEach(function (b) {
        b.addEventListener('click', function () {
            var manual = b.getAttribute('data-mode') === 'adjust';
            document.querySelectorAll('.js-crmode').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            document.querySelector('.js-craction').value = b.getAttribute('data-mode');
            document.querySelectorAll('.js-crpkg').forEach(function (x) { x.hidden = manual; });
            document.querySelectorAll('.js-crman').forEach(function (x) { x.hidden = !manual; });
        });
    });
    var sel = document.getElementById('lvlSel');
    if (sel) {
        var prev = sel.value;
        sel.addEventListener('change', function () {
            if (!sel.value) { sel.value = prev; return; }
            window.levelPromoteConfirm(sel).then(function (choice) {
                if (!choice) { sel.value = prev; return; }
                var data = { student_id: sel.getAttribute('data-student'), level_id: sel.value };
                if (choice.convert) { data.convert = '1'; data.price_basis = choice.priceBasis || 'low'; }
                sel.disabled = true;
                rdPost('<?php echo BASE_URL; ?>/modules/admin/attendance/promote-level.php', data).then(function (d) {
                    if (d.ok) { rdReloadWithMsg('Level changed.'); }
                    else { sel.disabled = false; sel.value = prev; rdToast(d.error || 'Could not change the level.'); }
                });
            });
        });
    }
})();
</script>
<?php if (audit_can_read()): ?><div class="page-content"><?php audit_history_panel($pdo, 'student', $studentId); ?></div><?php endif; ?>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
