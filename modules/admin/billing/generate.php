<?php
$pageTitle = 'Generate Billing';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('create', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_fee_type_options($pdo); // DDL — outside any transaction

$error   = '';
$success = '';
$createdCount = 0;
$skippedCount = 0;
$lastClassId  = 0;

// Branch admin: only their own branch's classes can be billed.
$classesParams = [];
$classesStmt = $pdo->prepare("
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        b.branch_name,
        COUNT(sc.student_id) AS student_count
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN student_classes sc ON sc.class_id = c.id
    WHERE c.status = 'ACTIVE'
    " . branch_scope_sql('c.branch_id', $classesParams) . "
    GROUP BY c.id, c.class_code, c.class_name, c.fee_type, c.fee_amount, b.branch_name
    ORDER BY b.branch_name, c.class_name
");
$classesStmt->execute($classesParams);
$classes = $classesStmt->fetchAll();

// Active class schedules → "Mon 18:00–19:00, Wed 18:00–19:00" per class, for the preview.
$scheduleByClass = [];
$dayAbbr = ['MONDAY'=>'Mon','TUESDAY'=>'Tue','WEDNESDAY'=>'Wed','THURSDAY'=>'Thu','FRIDAY'=>'Fri','SATURDAY'=>'Sat','SUNDAY'=>'Sun'];
foreach ($pdo->query("
    SELECT class_id, day_of_week, start_time, end_time
    FROM class_sessions
    WHERE status = 'ACTIVE'
    ORDER BY FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time
") as $sx) {
    $day = $dayAbbr[$sx['day_of_week']] ?? ucfirst(strtolower((string)$sx['day_of_week']));
    $scheduleByClass[(int)$sx['class_id']][] = $day . ' ' . substr($sx['start_time'], 0, 5) . '–' . substr($sx['end_time'], 0, 5);
}

// Build a JS-safe lookup: class_id => { branch, code, name, fee_type, fee_amount, student_count, schedule }
$classMap = [];
// Ordered list (branch, then name) + the set of branches, for the Branch → Class
// cascade picker — keeps each class dropdown short even with 100+ classes.
$classList   = [];
$branchNames = [];
foreach ($classes as $cl) {
    $classMap[(int)$cl['id']] = [
        'branch'        => $cl['branch_name'],
        'code'          => $cl['class_code'],
        'name'          => $cl['class_name'],
        'fee_type'      => $cl['fee_type'],
        'fee_amount'    => (float)$cl['fee_amount'],
        'student_count' => (int)$cl['student_count'],
        'schedule'      => isset($scheduleByClass[(int)$cl['id']]) ? implode(', ', $scheduleByClass[(int)$cl['id']]) : '',
    ];
    $branchNames[$cl['branch_name']] = true;
    $classList[] = [
        'id'             => (int)$cl['id'],
        'branch'         => $cl['branch_name'],
        'code'           => $cl['class_code'],
        'name'           => $cl['class_name'],
        'fee_type_label' => fee_type_label($cl['fee_type']),
        'fee_amount'     => (float)$cl['fee_amount'],
        'student_count'  => (int)$cl['student_count'],
    ];
}
$branchNames = array_keys($branchNames);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    $classId     = (int)($_POST['class_id'] ?? 0);
    $periodStart = trim($_POST['billing_period_start'] ?? '');
    $periodEnd   = trim($_POST['billing_period_end']   ?? '');
    $dueDate     = (trim($_POST['due_date'] ?? '') !== '') ? trim($_POST['due_date']) : null;

    $lastClassId = $classId;

    if ($classId <= 0 || $periodStart === '' || $periodEnd === '') {
        $error = 'Please select a class and fill in the billing period.';
    } elseif ($periodStart > $periodEnd) {
        $error = 'Billing period end must be on or after the start date.';
    } else {
        $classStmt = $pdo->prepare("SELECT * FROM classes WHERE id = :id LIMIT 1");
        $classStmt->execute(['id' => $classId]);
        $class = $classStmt->fetch();

        if (!$class) {
            $error = 'Class not found.';
        } elseif (!can_access_branch($class['branch_id'])) {
            $error = 'That class belongs to another branch.';
        } else {
            $studentStmt = $pdo->prepare("
                SELECT s.id AS student_id
                FROM student_classes sc
                INNER JOIN students s ON sc.student_id = s.id
                WHERE sc.class_id = :class_id
            ");
            $studentStmt->execute(['class_id' => $classId]);
            $students = $studentStmt->fetchAll();

            if (empty($students)) {
                $error = 'No students are enrolled in this class.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $existsStmt = $pdo->prepare("
                        SELECT id FROM student_class_payments
                        WHERE student_id          = :student_id
                          AND class_id            = :class_id
                          AND billing_period_start = :start
                          AND billing_period_end   = :end
                        LIMIT 1
                    ");

                    $insertStmt = $pdo->prepare("
                        INSERT INTO student_class_payments (
                            student_id, class_id,
                            billing_period_start, billing_period_end,
                            fee_type, amount_due, amount_paid, payment_status, due_date
                        ) VALUES (
                            :student_id, :class_id,
                            :start, :end,
                            :fee_type, :amount_due, 0.00, 'UNPAID', :due_date
                        )
                    ");

                    foreach ($students as $student) {
                        $existsStmt->execute([
                            'student_id' => $student['student_id'],
                            'class_id'   => $classId,
                            'start'      => $periodStart,
                            'end'        => $periodEnd,
                        ]);

                        if ($existsStmt->fetch()) {
                            $skippedCount++;
                            continue;
                        }

                        $insertStmt->execute([
                            'student_id' => $student['student_id'],
                            'class_id'   => $classId,
                            'start'      => $periodStart,
                            'end'        => $periodEnd,
                            'fee_type'   => $class['fee_type'],
                            'amount_due' => $class['fee_amount'],
                            'due_date'   => $dueDate,
                        ]);

                        $createdCount++;
                    }

                    $pdo->commit();

                    audit_log('GENERATE_BILLING', 'BILLING',
                        "Class {$class['class_code']} | Period {$periodStart}–{$periodEnd} | Created: {$createdCount}, Skipped: {$skippedCount}");

                    $success = "Done! {$createdCount} record(s) created" .
                               ($skippedCount > 0 ? ", {$skippedCount} already existed (skipped)." : '.');

                } catch (PDOException $e) {
                    $pdo->rollBack();
                    $error = 'Database error — billing was not generated. Please try again.';
                }
            }
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Generate Billing</h1>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error" style="margin-bottom:20px;"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert-success" style="margin-bottom:20px;">
                <?php echo e($success); ?>
                <a href="index.php?class_id=<?php echo $lastClassId; ?>" style="margin-left:12px;">View records →</a>
            </div>
        <?php endif; ?>

        <div class="billing-layout">

            <!-- Main form -->
            <div class="content-card">
                <h2 style="margin-top:0;margin-bottom:4px;">New Billing Run</h2>
                <p class="muted-text" style="margin-bottom:24px;">
                    Creates one UNPAID record per enrolled student. Safe to re-run — existing records for the same class + period are skipped.
                </p>

                <form method="post" id="billing-form">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">

                    <!-- Branch (filters the class list) -->
                    <div style="margin-bottom:20px;">
                        <label style="display:block;font-size:12px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;font-weight:600;">
                            Branch <span style="color:var(--danger);">*</span>
                        </label>
                        <select id="branch-select" class="form-control" style="margin-bottom:0;">
                            <option value="">— Select a branch —</option>
                            <?php foreach ($branchNames as $bn): ?>
                                <option value="<?php echo e($bn); ?>"><?php echo e($bn); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Class -->
                    <div style="margin-bottom:20px;">
                        <label style="display:block;font-size:12px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;font-weight:600;">
                            Class <span style="color:var(--danger);">*</span>
                        </label>
                        <select name="class_id" id="class-select" required class="form-control" style="margin-bottom:0;">
                            <option value="">— Select a class —</option>
                            <?php
                            $lastBranch = '';
                            foreach ($classes as $cl):
                                if ($cl['branch_name'] !== $lastBranch):
                                    if ($lastBranch !== '') echo '</optgroup>';
                                    echo '<optgroup label="' . e($cl['branch_name']) . '">';
                                    $lastBranch = $cl['branch_name'];
                                endif;
                            ?>
                                <option value="<?php echo e($cl['id']); ?>"
                                    <?php echo ($lastClassId === (int)$cl['id']) ? 'selected' : ''; ?>>
                                    <?php echo e($cl['class_name']); ?>
                                </option>
                            <?php endforeach; ?>
                            <?php if ($lastBranch !== '') echo '</optgroup>'; ?>
                        </select>
                    </div>

                    <!-- Billing Period -->
                    <div style="margin-bottom:8px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:6px;">
                            <label style="font-size:12px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);font-weight:600;">
                                Billing Period <span style="color:var(--danger);">*</span>
                            </label>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <button type="button" class="period-btn" data-period="last">Last month</button>
                                <button type="button" class="period-btn period-btn-active" data-period="this">This month</button>
                                <button type="button" class="period-btn" data-period="next">Next month</button>
                            </div>
                        </div>
                        <div class="date-pair">
                            <div>
                                <label style="font-size:12px;color:var(--text-muted);display:block;margin-bottom:4px;">Start</label>
                                <input type="date" name="billing_period_start" id="period-start" required
                                       class="form-control" style="margin-bottom:0;"
                                       value="<?php echo e($_POST['billing_period_start'] ?? date('Y-m-01')); ?>">
                            </div>
                            <div>
                                <label style="font-size:12px;color:var(--text-muted);display:block;margin-bottom:4px;">End</label>
                                <input type="date" name="billing_period_end" id="period-end" required
                                       class="form-control" style="margin-bottom:0;"
                                       value="<?php echo e($_POST['billing_period_end'] ?? date('Y-m-t')); ?>">
                            </div>
                        </div>
                    </div>

                    <!-- Due Date -->
                    <div style="margin-bottom:24px;">
                        <label style="display:block;font-size:12px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:6px;font-weight:600;">
                            Due Date <span style="color:var(--text-muted);font-weight:400;text-transform:none;letter-spacing:0;">(optional)</span>
                        </label>
                        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                            <input type="date" name="due_date" id="due-date"
                                   class="form-control" style="margin-bottom:0;max-width:220px;"
                                   value="<?php echo e($_POST['due_date'] ?? ''); ?>">
                            <button type="button" id="set-due-end" style="font-size:13px;color:var(--primary);background:none;border:none;cursor:pointer;padding:0;font-weight:600;">
                                = End of period
                            </button>
                            <button type="button" id="set-due-7" style="font-size:13px;color:var(--primary);background:none;border:none;cursor:pointer;padding:0;font-weight:600;">
                                + 7 days
                            </button>
                        </div>
                    </div>

                    <div style="display:flex;align-items:center;gap:16px;">
                        <button type="submit" class="primary-btn" id="submit-btn">Generate Billing</button>
                        <a href="index.php">Cancel</a>
                    </div>
                </form>
            </div>

            <!-- Right panel: class info + run preview -->
            <div style="display:flex;flex-direction:column;gap:16px;">

                <!-- Class info card -->
                <div class="content-card" id="class-info-card" style="display:none;">
                    <h3 style="margin:0 0 12px;font-size:14px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);">Selected Class</h3>
                    <div id="class-info-name"  style="font-weight:700;font-size:16px;margin-bottom:2px;color:var(--text-main);"></div>
                    <div id="class-info-code"  style="font-size:12px;color:var(--text-muted);margin-bottom:2px;"></div>
                    <div id="class-info-branch" style="font-size:13px;color:var(--text-muted);margin-bottom:10px;"></div>
                    <div id="class-info-schedule" style="font-size:13px;color:var(--text-body);margin-bottom:16px;"></div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                        <div style="background:var(--input-bg);border-radius:10px;padding:12px;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:4px;">Fee</div>
                            <div id="class-info-fee" style="font-weight:700;font-size:18px;color:var(--text-main);"></div>
                            <div id="class-info-fee-type" style="font-size:12px;color:var(--text-muted);"></div>
                        </div>
                        <div style="background:var(--input-bg);border-radius:10px;padding:12px;">
                            <div style="font-size:11px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);margin-bottom:4px;">Students</div>
                            <div id="class-info-students" style="font-weight:700;font-size:18px;color:var(--text-main);"></div>
                            <div style="font-size:12px;color:var(--text-muted);">enrolled</div>
                        </div>
                    </div>
                </div>

                <!-- Preview card -->
                <div class="content-card" id="preview-card" style="display:none;">
                    <h3 style="margin:0 0 12px;font-size:14px;text-transform:uppercase;letter-spacing:0.6px;color:var(--text-muted);">This Run Will Create</h3>
                    <div style="margin-bottom:8px;">
                        <span id="preview-count" style="font-weight:700;font-size:22px;color:var(--text-main);"></span>
                        <span style="font-size:14px;color:var(--text-muted);margin-left:4px;">billing records</span>
                    </div>
                    <div style="margin-bottom:4px;">
                        <span style="font-size:13px;color:var(--text-muted);">Total amount due: </span>
                        <span id="preview-total" style="font-weight:700;font-size:15px;color:var(--text-main);"></span>
                    </div>
                    <div style="margin-bottom:4px;">
                        <span style="font-size:13px;color:var(--text-muted);">Fee per student: </span>
                        <span id="preview-per" style="font-size:13px;color:var(--text-main);font-weight:600;"></span>
                    </div>
                    <div style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border-light);font-size:12px;color:var(--text-muted);">
                        Existing records for this period will be skipped automatically.
                    </div>
                </div>

                <!-- Empty state -->
                <div class="content-card" id="empty-state-card" style="text-align:center;color:var(--text-muted);">
                    <div style="font-size:32px;margin-bottom:8px;">📋</div>
                    <div style="font-size:14px;">Select a class to see a preview</div>
                </div>

            </div>
        </div>

    </div><!-- /.page-content -->

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>

<style>
/* Two columns on desktop; stack to one on smaller screens so the 340px side
   panel doesn't force horizontal overflow / squish the form on mobile. */
.billing-layout {
    display: grid;
    grid-template-columns: 1fr 340px;
    gap: 24px;
    align-items: start;
}
/* Grid children default to min-width:auto; without this, wide content (long
   select labels, date inputs) forces a track wider than the screen → horizontal
   scroll. min-width:0 lets the tracks shrink to the viewport. */
.billing-layout > * { min-width: 0; }

.date-pair {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
.date-pair > div { min-width: 0; }

/* Long option labels in the searchable (Tom Select) control wrap instead of
   widening the control past the viewport. */
.ts-control .item { white-space: normal; overflow-wrap: anywhere; }

@media (max-width: 768px) {
    .billing-layout { grid-template-columns: 1fr; }
    /* Belt-and-braces: no control may exceed its container. */
    .billing-layout input,
    .billing-layout select,
    .billing-layout .ts-wrapper { max-width: 100%; }
}

.period-btn {
    font-size: 12px;
    padding: 4px 10px;
    border: 1.5px solid var(--border);
    border-radius: 20px;
    background: var(--input-bg);
    color: var(--text-body);
    cursor: pointer;
    font-family: 'Inter', Arial, sans-serif;
    font-weight: 500;
    transition: all 0.15s;
}
.period-btn:hover,
.period-btn-active {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
}
</style>

<script>
const CLASS_DATA = <?php echo json_encode($classMap, JSON_HEX_TAG); ?>;
const CLASS_LIST = <?php echo json_encode($classList, JSON_HEX_TAG); ?>;
const INITIAL_CLASS_ID = <?php echo (int)$lastClassId; ?>;

const branchSelect = document.getElementById('branch-select');
const classSelect  = document.getElementById('class-select');
const periodStart  = document.getElementById('period-start');
const periodEnd    = document.getElementById('period-end');
const dueDate      = document.getElementById('due-date');
const classCard    = document.getElementById('class-info-card');
const previewCard  = document.getElementById('preview-card');
const emptyCard    = document.getElementById('empty-state-card');

/* ── Helpers ── */
function fmtMoney(n) {
    return 'RM' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function monthDates(offset) {
    const d = new Date();
    d.setDate(1);
    d.setMonth(d.getMonth() + offset);
    const year  = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const last  = new Date(year, d.getMonth() + 1, 0).getDate();
    return {
        start: `${year}-${month}-01`,
        end:   `${year}-${month}-${String(last).padStart(2, '0')}`
    };
}

/* ── Period quick-select ── */
document.querySelectorAll('.period-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        const offset = btn.dataset.period === 'last' ? -1 : btn.dataset.period === 'next' ? 1 : 0;
        const { start, end } = monthDates(offset);
        periodStart.value = start;
        periodEnd.value   = end;
        document.querySelectorAll('.period-btn').forEach(b => b.classList.remove('period-btn-active'));
        btn.classList.add('period-btn-active');
        updatePreview();
    });
});

/* Remove active state when user manually changes dates */
[periodStart, periodEnd].forEach(inp => {
    inp.addEventListener('change', () => {
        document.querySelectorAll('.period-btn').forEach(b => b.classList.remove('period-btn-active'));
        updatePreview();
    });
});

/* ── Due date shortcuts ── */
document.getElementById('set-due-end').addEventListener('click', () => {
    dueDate.value = periodEnd.value || '';
});
document.getElementById('set-due-7').addEventListener('click', () => {
    const end = periodEnd.value;
    if (!end) return;
    const d = new Date(end);
    d.setDate(d.getDate() + 7);
    dueDate.value = d.toISOString().slice(0, 10);
});

/* ── Class info + preview panel ── */
function updatePreview() {
    const id   = parseInt(classSelect.value, 10);
    const info = CLASS_DATA[id];

    if (!info) {
        classCard.style.display  = 'none';
        previewCard.style.display = 'none';
        emptyCard.style.display  = '';
        return;
    }

    // Class info
    classCard.style.display  = '';
    emptyCard.style.display  = 'none';
    document.getElementById('class-info-name').textContent   = info.name;
    document.getElementById('class-info-code').textContent   = info.code;
    document.getElementById('class-info-branch').textContent = info.branch;
    document.getElementById('class-info-schedule').textContent = info.schedule || 'No sessions scheduled';
    document.getElementById('class-info-fee').textContent    = fmtMoney(info.fee_amount);
    document.getElementById('class-info-fee-type').textContent = info.fee_type.charAt(0) + info.fee_type.slice(1).toLowerCase();
    document.getElementById('class-info-students').textContent = info.student_count;

    // Preview
    if (info.student_count > 0) {
        previewCard.style.display = '';
        const total = info.student_count * info.fee_amount;
        document.getElementById('preview-count').textContent = info.student_count;
        document.getElementById('preview-total').textContent = fmtMoney(total);
        document.getElementById('preview-per').textContent   = fmtMoney(info.fee_amount);
    } else {
        previewCard.style.display = 'none';
    }
}

/* ── Branch → Class cascade (keeps each class dropdown short, even with 100+) ── */
function classLabel(c) {
    // Keep options short — full detail (fee, students, branch) shows in the preview panel.
    return c.name;
}

function populateClasses(branch, selectId) {
    classSelect.innerHTML = '';
    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = branch ? '— Select a class —' : '— Select a branch first —';
    classSelect.appendChild(placeholder);

    CLASS_LIST.filter(c => c.branch === branch).forEach(c => {
        const o = document.createElement('option');
        o.value = c.id;
        o.textContent = classLabel(c);
        if (selectId && c.id === selectId) o.selected = true;
        classSelect.appendChild(o);
    });
}

branchSelect.addEventListener('change', () => {
    populateClasses(branchSelect.value, null);
    updatePreview();
});
classSelect.addEventListener('change', updatePreview);

/* Initial state — after a POST error, jump straight back to the chosen class. */
if (INITIAL_CLASS_ID && CLASS_DATA[INITIAL_CLASS_ID]) {
    branchSelect.value = CLASS_DATA[INITIAL_CLASS_ID].branch;
    populateClasses(branchSelect.value, INITIAL_CLASS_ID);
} else {
    populateClasses('', null);
}
updatePreview(); // run on page load (e.g. after a POST error repopulates the form)

/* ── Initialise period buttons to match the default date ── */
(function () {
    const { start: thisStart, end: thisEnd } = monthDates(0);
    if (periodStart.value === thisStart && periodEnd.value === thisEnd) {
        document.querySelector('[data-period="this"]').classList.add('period-btn-active');
    }
})();
</script>
