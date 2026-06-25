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
    } elseif ($action === 'set_balance') {
        // Inline edit: the admin types the TARGET balance; we store the delta
        // needed to reach it, computed against a FRESH balance so a concurrent
        // change can't make the arithmetic wrong (ledger stores deltas, not totals).
        require_permission('edit', 'module_packages');
        $branchId  = (int)($_POST['branch_id'] ?? 0);
        $levelId   = (int)($_POST['level_id'] ?? 0);
        $rawTarget = $_POST['target'] ?? '';
        $reason    = $_POST['reason'] ?? 'ADJUSTMENT';
        $note      = trim($_POST['note'] ?? '');

        if (!in_array($reason, ['ADJUSTMENT', 'REFUND'], true)) {
            $reason = 'ADJUSTMENT';
        }
        if ($branchId <= 0 || $levelId <= 0) {
            $error = 'Missing branch or level for that balance.';
        } elseif (!is_numeric($rawTarget)) {
            $error = 'Enter a whole number for the new balance.';
        } else {
            $target  = (int)$rawTarget;
            $current = credit_balance($pdo, $studentId, $branchId, $levelId);
            $delta   = $target - $current;
            if ($delta === 0) {
                redirect('modules/admin/packages/credit-student.php?student_id=' . $studentId . '&nochange=1');
            }
            credit_record($pdo, $studentId, $branchId, $levelId, $delta, $reason, ['note' => $note]);
            audit_log('ADJUST_CREDITS', 'PACKAGES',
                'Set balance to ' . $target . ' (delta ' . ($delta > 0 ? '+' : '') . $delta . ', ' . $reason
                . ') for student ID ' . $studentId . ' branch ' . $branchId . ' level ' . $levelId);
            redirect('modules/admin/packages/credit-student.php?student_id=' . $studentId . '&saved=1');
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

// Lowest active package price per (branch, level), to value negative balances as
// money owed — same basis as the Student Credits list.
$priceByBucket = [];
foreach ($pdo->query("
    SELECT branch_id, level_id, MIN(price_per_class) AS price
    FROM packages WHERE status = 'ACTIVE'
    GROUP BY branch_id, level_id
") as $r) {
    $priceByBucket[(int)$r['branch_id'] . '-' . (int)$r['level_id']] = (float)$r['price'];
}

// Per-student owed total: each negative bucket × its lowest active price. Buckets
// with no active package price can't be valued and are tracked separately.
$studentOwed         = 0.0;
$studentOwedUnpriced = 0;
foreach ($balances as $bal) {
    $b = (int)$bal['balance'];
    if ($b < 0) {
        $bkey = (int)$bal['branch_id'] . '-' . (int)$bal['level_id'];
        if (isset($priceByBucket[$bkey])) {
            $studentOwed += (-$b) * $priceByBucket[$bkey];
        } else {
            $studentOwedUnpriced += (-$b);
        }
    }
}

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

$saved    = isset($_GET['saved']);
$nochange = isset($_GET['nochange']);

$canEditCredits  = can('edit', 'module_packages');
$canGrantPackage = can('create', 'module_packages');
$canManualAdjust = $canEditCredits;
$canAddCredits   = $canGrantPackage || $canManualAdjust;
$showMethodTabs  = $canGrantPackage && $canManualAdjust;

// Which "Add credits" method shows on load. Re-activate whichever one errored so
// the admin's input context isn't lost; otherwise prefer a package when available.
// (Inline set_balance errors are surfaced in the banner at the top instead.)
$lastAction = $_POST['action'] ?? '';
if ($error !== '' && $lastAction === 'grant_package') {
    $activeMethod = 'package';
} elseif ($error !== '' && $lastAction === 'adjust') {
    $activeMethod = 'manual';
} elseif ($canGrantPackage && !empty($packages)) {
    $activeMethod = 'package';
} else {
    $activeMethod = 'manual';
}
if (!$canGrantPackage) { $activeMethod = 'manual'; }
if (!$canManualAdjust) { $activeMethod = 'package'; }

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
        <?php if ($nochange): ?>
            <div class="alert-success">No change — the balance was already at that value.</div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <h2><?php echo e($student['full_name']); ?>
                <span class="muted-text">(<?php echo e($student['student_code']); ?>)</span></h2>

            <h3>Current Balances</h3>
            <?php if ($canEditCredits && !empty($balances)): ?>
                <p class="muted-text">Click a balance to set a new value — you'll be asked for a reason and an optional note.</p>
            <?php endif; ?>
            <?php if ($studentOwed > 0 || $studentOwedUnpriced > 0): ?>
                <p style="margin:4px 0 14px;font-size:14px;">
                    <strong style="color:#b00020;">Owes RM<?php echo number_format($studentOwed, 2); ?></strong>
                    <span class="muted-text">for negative credits<?php echo $studentOwedUnpriced > 0
                        ? ' (excludes ' . $studentOwedUnpriced . ' credit' . ($studentOwedUnpriced === 1 ? '' : 's') . ' with no active package price)'
                        : ''; ?>.</span>
                </p>
            <?php endif; ?>
            <?php if (empty($balances)): ?>
                <p class="muted-text">No credit history yet. Add credits below to get started.</p>
            <?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Branch</th>
                        <th>Programme</th>
                        <th>Level</th>
                        <th>Balance</th>
                        <th>Owed (RM)</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($balances as $i => $bal):
                        $balVal = (int)$bal['balance'];
                        $editId = 'credit-edit-' . $i;
                        $rowOwed = null;
                        if ($balVal < 0) {
                            $bkey = (int)$bal['branch_id'] . '-' . (int)$bal['level_id'];
                            $rowOwed = isset($priceByBucket[$bkey]) ? (-$balVal) * $priceByBucket[$bkey] : null;
                        }
                    ?>
                        <tr>
                            <td data-label="Branch"><?php echo e($bal['branch_name']); ?></td>
                            <td data-label="Programme"><?php echo e($bal['programme_name']); ?></td>
                            <td data-label="Level"><?php echo e($bal['level_name']); ?></td>
                            <td data-label="Balance">
                                <?php if ($canEditCredits): ?>
                                    <button type="button" class="credit-edit-toggle"
                                            aria-expanded="false" aria-controls="<?php echo $editId; ?>"
                                            title="Click to edit this balance">
                                        <strong style="color:<?php echo $balVal < 0 ? '#b00020' : 'inherit'; ?>"><?php echo $balVal; ?></strong>
                                        <span class="credit-edit-pencil" aria-hidden="true">&#9998;</span>
                                    </button>
                                <?php else: ?>
                                    <strong style="color:<?php echo $balVal < 0 ? '#b00020' : 'inherit'; ?>"><?php echo $balVal; ?></strong>
                                <?php endif; ?>
                            </td>
                            <td data-label="Owed (RM)">
                                <?php if ($balVal < 0): ?>
                                    <?php if ($rowOwed !== null): ?>
                                        <strong style="color:#b00020;">RM<?php echo number_format($rowOwed, 2); ?></strong>
                                    <?php else: ?>
                                        <span class="muted-text" title="No active package price for this branch/level">no price</span>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="muted-text">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php if ($canEditCredits): ?>
                        <tr class="credit-edit-row" id="<?php echo $editId; ?>" hidden>
                            <td data-label="" colspan="5">
                                <form method="post" class="credit-edit-form">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="action" value="set_balance">
                                    <input type="hidden" name="student_id" value="<?php echo e($studentId); ?>">
                                    <input type="hidden" name="branch_id" value="<?php echo e($bal['branch_id']); ?>">
                                    <input type="hidden" name="level_id" value="<?php echo e($bal['level_id']); ?>">

                                    <div class="credit-edit-fields">
                                        <label>New balance
                                            <input type="number" name="target" step="1" required
                                                   class="form-control" value="<?php echo $balVal; ?>">
                                        </label>
                                        <label>Reason
                                            <select name="reason" class="form-control">
                                                <option value="ADJUSTMENT">Adjustment</option>
                                                <option value="REFUND">Refund</option>
                                            </select>
                                        </label>
                                        <label>Note
                                            <input name="note" class="form-control" placeholder="Why this change was made">
                                        </label>
                                    </div>
                                    <div class="credit-edit-actions">
                                        <button type="submit" class="primary-btn">Save balance</button>
                                        <button type="button" class="credit-edit-cancel">Cancel</button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($canAddCredits): ?>
        <div class="content-card">
            <h3>Add Credits</h3>
            <p class="muted-text">Grant a package (a purchase) or enter a manual amount (a correction). To change an existing balance, click its value above instead.</p>

            <?php if ($showMethodTabs): ?>
            <div class="credit-method" role="radiogroup" aria-label="How to add credits">
                <label class="credit-method-opt">
                    <span class="credit-method-head"><input type="radio" name="credit_method" value="package" <?php echo $activeMethod === 'package' ? 'checked' : ''; ?>> From a package</span>
                    <small>Fixed class count, logged as a purchase</small>
                </label>
                <label class="credit-method-opt">
                    <span class="credit-method-head"><input type="radio" name="credit_method" value="manual" <?php echo $activeMethod === 'manual' ? 'checked' : ''; ?>> Manual amount</span>
                    <small>Any amount, logged as an adjustment / refund</small>
                </label>
            </div>
            <?php endif; ?>

            <?php if ($canGrantPackage): ?>
            <div class="credit-method-panel" data-method="package"<?php echo $activeMethod === 'package' ? '' : ' hidden'; ?>>
                <?php if (empty($packages)): ?>
                    <p class="muted-text">No active packages. <a href="index.php">Set up packages</a> first<?php echo $canManualAdjust ? ', or choose &ldquo;Manual amount&rdquo; above' : ''; ?>.</p>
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
                    <p class="muted-text" style="margin-top:6px;">The package sets the branch, level and credit amount. In Phase 3 this happens automatically when a payment is recorded.</p>

                    <label>Note</label>
                    <input name="note" class="form-control" placeholder="Optional reference (e.g. June payment)">

                    <button type="submit" class="primary-btn">Grant package credits</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php if ($canManualAdjust): ?>
            <div class="credit-method-panel" data-method="manual"<?php echo $activeMethod === 'manual' ? '' : ' hidden'; ?>>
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

                    <button type="submit" class="primary-btn">Add manual credits</button>
                </form>
            </div>
            <?php endif; ?>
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

<style>
.credit-edit-toggle {
    background:none; border:1px dashed transparent; cursor:pointer; font:inherit;
    padding:2px 8px; border-radius:6px; display:inline-flex; align-items:center;
    gap:6px; color:inherit;
}
.credit-edit-toggle:hover, .credit-edit-toggle:focus-visible {
    border-color:#b36633; background:#fff3e8; outline:none;
}
.credit-edit-pencil { font-size:12px; color:#b36633; opacity:.75; }
.credit-edit-row > td { background:#fbf4ec; }
.credit-edit-form { margin:0; padding:6px 2px; }
.credit-edit-fields { display:flex; gap:14px; flex-wrap:wrap; align-items:flex-end; }
.credit-edit-fields label {
    display:flex; flex-direction:column; gap:4px; font-size:13px; font-weight:600; color:#5a463a;
}
.credit-edit-fields .form-control { min-width:160px; }
.credit-edit-fields input[name="target"] { max-width:130px; }
.credit-edit-actions { display:flex; gap:10px; align-items:center; margin-top:12px; }
.credit-edit-cancel {
    background:none; border:none; color:#7a3a12; cursor:pointer; font:inherit;
    text-decoration:underline; padding:6px;
}
.credit-method { display:flex; gap:10px; flex-wrap:wrap; margin:4px 0 18px; }
.credit-method-opt {
    flex:1 1 220px; display:flex; flex-direction:column; gap:3px;
    border:1px solid #e3d3c2; border-radius:10px; padding:10px 14px;
    cursor:pointer; background:#fff;
}
.credit-method-opt.is-active,
.credit-method-opt:has(input:checked) {
    border-color:#b36633; background:#fff3e8; box-shadow:inset 0 0 0 1px #b36633;
}
.credit-method-head { font-weight:600; color:#2c160d; display:flex; align-items:center; gap:6px; }
.credit-method-opt small { color:#7a6657; font-size:12px; }
</style>

<script>
(function () {
    function toggleFor(rowId) {
        return document.querySelector('[aria-controls="' + rowId + '"]');
    }
    function closeRow(row) {
        row.hidden = true;
        var t = toggleFor(row.id);
        if (t) t.setAttribute('aria-expanded', 'false');
    }
    function closeAllRows(except) {
        document.querySelectorAll('.credit-edit-row:not([hidden])').forEach(function (row) {
            if (row !== except) closeRow(row);
        });
    }

    // Inline balance editors — one open at a time.
    document.querySelectorAll('.credit-edit-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var row = document.getElementById(btn.getAttribute('aria-controls'));
            if (!row) return;
            var willOpen = row.hidden;
            closeAllRows(willOpen ? row : null);
            row.hidden = !willOpen;
            btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (willOpen) {
                var input = row.querySelector('input[name="target"]');
                if (input) { input.focus(); input.select(); }
            }
        });
    });
    document.querySelectorAll('.credit-edit-cancel').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var row = btn.closest('.credit-edit-row');
            if (!row) return;
            closeRow(row);
            var t = toggleFor(row.id);
            if (t) t.focus();
        });
    });

    // "Add Credits" — switch between the package and manual panels.
    var methodRadios = document.querySelectorAll('input[name="credit_method"]');
    var methodPanels = document.querySelectorAll('.credit-method-panel');
    function showMethod(method) {
        methodPanels.forEach(function (p) {
            p.hidden = (p.getAttribute('data-method') !== method);
        });
        methodRadios.forEach(function (r) {
            var opt = r.closest('.credit-method-opt');
            if (opt) opt.classList.toggle('is-active', r.value === method);
        });
    }
    methodRadios.forEach(function (r) {
        if (r.checked) { var o = r.closest('.credit-method-opt'); if (o) o.classList.add('is-active'); }
        r.addEventListener('change', function () { if (r.checked) showMethod(r.value); });
    });

    // Escape closes any open inline balance editor.
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeAllRows(null);
    });
})();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
