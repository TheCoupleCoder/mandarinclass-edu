<?php
/**
 * Demo billing + attendance for the seeded students.
 *
 * Companion to 2026-08-19_demo_students.php — it only ever touches students
 * created by that script (student_code LIKE 'DEMO%'), so it can be re-run and
 * rolled back without going near real records.
 *
 * What it generates, per student, from their enrolment month until they left
 * (or today):
 *
 *   Billing   Registration + refundable deposit + course materials at sign-up,
 *             then one monthly tuition invoice priced from the package that
 *             matches their level. Payment status is weighted by age: old
 *             months are settled, the current month is often still open, and a
 *             slice is left overdue so the billing KPIs have something to show.
 *             Paid and part-paid invoices get real payment_transactions rows.
 *             Deposits are recorded as HELD, and returned (sometimes short) for
 *             students who have left.
 *
 *   Attendance One row per weekly session between those dates, with a booking
 *             row to match, a teacher drawn from the class's own branch, and a
 *             realistic status mix.
 *
 * A NOTE ON DATES: every active class in this database carries
 * start_date = 2026-07-17, because the classes were set up recently — but the
 * students enrol from Jan 2025. Attendance is still generated across the full
 * enrolment history, since only get_missing_attendance() reads classes.start_date
 * and it merely limits how far back it hunts for gaps (it cannot invent false
 * ones). Pass --align-class-dates to pull each class's start_date back to its
 * earliest generated attendance; the original values are restored on rollback.
 *
 * Usage:
 *   php database/seeds/2026-08-19_demo_billing_attendance.php --dry-run
 *   php database/seeds/2026-08-19_demo_billing_attendance.php --confirm
 *   php database/seeds/2026-08-19_demo_billing_attendance.php --confirm --align-class-dates
 *   php database/seeds/2026-08-19_demo_billing_attendance.php --rollback --confirm
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This seeder is CLI-only.\n");
}

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';

$opts = [
    'confirm'            => false,
    'rollback'           => false,
    'dry-run'            => false,
    'force'              => false,
    'align-class-dates'  => false,
    'seed'               => 20250819,
];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        if (!array_key_exists($m[1], $opts)) {
            exit("Unknown option: $arg\n");
        }
        $opts[$m[1]] = isset($m[2]) ? $m[2] : true;
    } else {
        exit("Unexpected argument: $arg\n");
    }
}

mt_srand((int)$opts['seed']);

$isLocal = stripos(BASE_URL, 'localhost') !== false || stripos(BASE_URL, '127.0.0.1') !== false;
if (!$isLocal && !$opts['force']) {
    exit("BASE_URL (" . BASE_URL . ") does not look local. Refusing to seed demo data.\n"
        . "Re-run with --force if you really mean to.\n");
}

$pdo = (new Database())->connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const DEMO_MARKER = '[DEMO DATA]';

/** Demo students only — everything below is scoped to these ids. */
$demoStudents = $pdo->query("
    SELECT s.id, s.enrollment_date, s.status, s.remarks
    FROM students s
    WHERE s.student_code LIKE 'DEMO%'
    ORDER BY s.id
")->fetchAll(PDO::FETCH_ASSOC);

if (!$demoStudents) {
    exit("No demo students found. Run 2026-08-19_demo_students.php first.\n");
}

$demoIds = array_column($demoStudents, 'id');
$idList  = implode(',', array_map('intval', $demoIds));

/* -------------------------------------------------------------- rollback -- */

if ($opts['rollback']) {
    printf("Demo students: %d\n", count($demoIds));

    $counts = [
        'attendance'             => $pdo->query("SELECT COUNT(*) FROM attendance WHERE student_id IN ($idList)")->fetchColumn(),
        'class_session_bookings' => $pdo->query("SELECT COUNT(*) FROM class_session_bookings WHERE student_id IN ($idList)")->fetchColumn(),
        'student_deposits'       => $pdo->query("SELECT COUNT(*) FROM student_deposits WHERE student_id IN ($idList)")->fetchColumn(),
        'payment_transactions'   => $pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE student_class_payment_id IN (SELECT id FROM student_class_payments WHERE student_id IN ($idList))")->fetchColumn(),
        'student_class_payments' => $pdo->query("SELECT COUNT(*) FROM student_class_payments WHERE student_id IN ($idList)")->fetchColumn(),
    ];
    foreach ($counts as $t => $n) {
        printf("  %-24s %d rows\n", $t, $n);
    }

    if (!$opts['confirm']) {
        exit("\nDry run. Re-run with --rollback --confirm to delete.\n");
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM attendance WHERE student_id IN ($idList)");
        $pdo->exec("DELETE FROM class_session_bookings WHERE student_id IN ($idList)");
        $pdo->exec("DELETE FROM student_deposits WHERE student_id IN ($idList)");
        $pdo->exec("DELETE FROM payment_transactions WHERE student_class_payment_id IN (SELECT id FROM student_class_payments WHERE student_id IN ($idList))");
        $pdo->exec("DELETE FROM student_class_payments WHERE student_id IN ($idList)");

        // Restore any class start_date this seeder moved. --align-class-dates
        // stashes the original value in demo_class_start_dates before writing,
        // so a rollback puts every class back exactly as it was found and drops
        // the helper table behind it.
        if ((int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'demo_class_start_dates'")->fetchColumn() > 0) {
            $restored = 0;
            foreach ($pdo->query("SELECT class_id, original_start_date FROM demo_class_start_dates") as $row) {
                $stmt = $pdo->prepare("UPDATE classes SET start_date = :d WHERE id = :id");
                $stmt->execute(['d' => $row['original_start_date'], 'id' => $row['class_id']]);
                $restored++;
            }
            $pdo->exec("DROP TABLE demo_class_start_dates");
            printf("  %-24s %d classes restored\n", 'classes.start_date', $restored);
        }

        $pdo->commit();
        echo "Rollback complete.\n";
    } catch (Throwable $e) {
        $pdo->rollBack();
        exit("Rollback failed, nothing deleted: " . $e->getMessage() . "\n");
    }
    exit(0);
}

/* --------------------------------------------------------- already there -- */

$existingInvoices = (int)$pdo->query("SELECT COUNT(*) FROM student_class_payments WHERE student_id IN ($idList)")->fetchColumn();
$existingMarks    = (int)$pdo->query("SELECT COUNT(*) FROM attendance WHERE student_id IN ($idList)")->fetchColumn();
if (($existingInvoices || $existingMarks) && !$opts['dry-run']) {
    exit("Demo students already have $existingInvoices invoices and $existingMarks attendance rows.\n"
        . "Roll back first: --rollback --confirm\n");
}

/* ------------------------------------------------------ reference data ---- */

$today = new DateTimeImmutable(date('Y-m-d'));

// Package tiers per level, to price the monthly tuition line.
$packagesByLevel = [];
foreach ($pdo->query("
    SELECT id, level_id, label, class_count, price_per_class, monthly_price, requires_deposit
    FROM packages WHERE status = 'ACTIVE' ORDER BY level_id, class_count
")->fetchAll(PDO::FETCH_ASSOC) as $pk) {
    $packagesByLevel[(int)$pk['level_id']][] = $pk;
}

$feeCatalog = [];
foreach ($pdo->query("SELECT id, name, category, amount FROM fee_catalog WHERE status = 'ACTIVE'")->fetchAll(PDO::FETCH_ASSOC) as $f) {
    $feeCatalog[$f['category']][] = $f;
}

// Weekly sessions per class, and the branch each class sits in.
$sessionsByClass = [];
$classBranch     = [];
foreach ($pdo->query("
    SELECT cs.id AS class_session_id, cs.day_of_week, cs.class_id, c.branch_id
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    WHERE cs.status = 'ACTIVE' AND c.status = 'ACTIVE'
")->fetchAll(PDO::FETCH_ASSOC) as $s) {
    $sessionsByClass[(int)$s['class_id']][] = $s;
    $classBranch[(int)$s['class_id']] = (int)$s['branch_id'];
}

// Teachers available at each branch. classes.teacher_id is NULL across the
// board here, so the teacher credited on each mark comes from the branch roster
// instead — attendance.teacher_id is the column the teacher report actually
// reads, and leaving it NULL would show every teacher as idle.
$teachersByBranch = [];
foreach ($pdo->query("
    SELECT tb.branch_id, tb.teacher_id
    FROM teacher_branches tb
    INNER JOIN teachers t ON t.id = tb.teacher_id AND t.status = 'ACTIVE'
")->fetchAll(PDO::FETCH_ASSOC) as $t) {
    $teachersByBranch[(int)$t['branch_id']][] = (int)$t['teacher_id'];
}

// One teacher per class for the whole run — a class whose teacher changes every
// week would make the utilisation report meaningless.
$teacherForClass = [];
foreach (array_keys($sessionsByClass) as $classId) {
    $pool = $teachersByBranch[$classBranch[$classId] ?? 0] ?? [];
    $teacherForClass[$classId] = $pool ? $pool[array_rand($pool)] : null;
}

// Main roles live in user_roles since the permission redesign (phase 5).
$adminId = (int)($pdo->query((bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch() ? "
    SELECT id FROM users WHERE role IN ('SUPER_ADMIN','ADMIN')
    ORDER BY FIELD(role,'ADMIN','SUPER_ADMIN') LIMIT 1
" : "
    SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id AND ur.is_home = 1 JOIN roles r ON r.id = ur.role_id
    WHERE r.legacy_role IN ('SUPER_ADMIN','ADMIN') ORDER BY FIELD(r.legacy_role,'ADMIN','SUPER_ADMIN') LIMIT 1
")->fetchColumn() ?: 0) ?: null;

// Each student's classes and current level.
$classesByStudent = [];
foreach ($pdo->query("SELECT student_id, class_id FROM student_classes WHERE student_id IN ($idList)")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $classesByStudent[(int)$r['student_id']][] = (int)$r['class_id'];
}
// Students dropped from their class keep only a history row — attendance must
// still cover the period they actually attended, so read the history too.
$historyByStudent = [];
foreach ($pdo->query("
    SELECT student_id, class_id, start_date, end_date
    FROM student_enrollment_history WHERE student_id IN ($idList)
")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $historyByStudent[(int)$r['student_id']][] = $r;
}

$levelByStudent = [];
foreach ($pdo->query("
    SELECT student_id, level_id FROM student_levels WHERE student_id IN ($idList) AND status = 'ACTIVE'
")->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $levelByStudent[(int)$r['student_id']] = (int)$r['level_id'];
}

$DAY_NUM = ['MONDAY' => 1, 'TUESDAY' => 2, 'WEDNESDAY' => 3, 'THURSDAY' => 4, 'FRIDAY' => 5, 'SATURDAY' => 6, 'SUNDAY' => 7];

function pickOne(array $a) { return $a[array_rand($a)]; }

/* -------------------------------------------------------------- generate -- */

$invoices    = [];  // each: [row..., 'transactions' => [], 'deposit' => []]
$attendance  = [];
$bookings    = [];
$earliestPerClass = [];

$statusTally  = ['PAID' => 0, 'PARTIAL' => 0, 'UNPAID' => 0, 'WAIVED' => 0];
$markTally    = ['PRESENT' => 0, 'ABSENT' => 0, 'LATE' => 0, 'MC' => 0, 'HOLIDAY' => 0];

foreach ($demoStudents as $st) {
    $studentId = (int)$st['id'];
    $joined    = new DateTimeImmutable($st['enrollment_date']);
    $levelId   = $levelByStudent[$studentId] ?? null;

    // When they stopped: the closed history span, else today.
    $left = null;
    foreach ($historyByStudent[$studentId] ?? [] as $h) {
        if (!empty($h['end_date'])) {
            $end = new DateTimeImmutable(substr($h['end_date'], 0, 10));
            $left = $left === null || $end > $left ? $end : $left;
        }
    }
    // An inactive student who was never formally dropped still stops paying.
    if ($left === null && $st['status'] === 'INACTIVE') {
        $left = $joined->modify('+' . mt_rand(3, 14) . ' months');
        if ($left > $today) {
            $left = $today;
        }
    }
    $lastActive = $left ?? $today;

    $package = ($levelId && !empty($packagesByLevel[$levelId]))
        ? pickOne($packagesByLevel[$levelId])
        : null;

    /* ---- one-time sign-up charges ------------------------------------- */

    $signupDay = $joined;

    // Registration — everyone pays it, and it is always settled on the day.
    if (!empty($feeCatalog['REGISTRATION'])) {
        $fee = $feeCatalog['REGISTRATION'][0];
        $invoices[] = makeInvoice($studentId, null, null, $levelId, $fee['name'], (int)$fee['id'],
            $signupDay, $signupDay, 'ONE_TIME', (float)$fee['amount'], 'PAID', $signupDay, null);
        $statusTally['PAID']++;
    }

    // Materials — matched to the programme the level belongs to.
    if (!empty($feeCatalog['MATERIALS'])) {
        $isOdonata = str_contains((string)$st['remarks'], 'children');
        $material  = null;
        foreach ($feeCatalog['MATERIALS'] as $m) {
            if ($isOdonata && str_contains($m['name'], 'Odonata')) { $material = $m; break; }
            if (!$isOdonata && str_contains($m['name'], 'Great Wall')) { $material = $m; break; }
        }
        $material = $material ?? $feeCatalog['MATERIALS'][0];
        $invoices[] = makeInvoice($studentId, null, null, $levelId, $material['name'], (int)$material['id'],
            $signupDay, $signupDay, 'ONE_TIME', (float)$material['amount'], 'PAID', $signupDay, null);
        $statusTally['PAID']++;
    }

    // Deposit — only for packages that require one, mirroring the real rule.
    $depositTaken = false;
    if (!empty($feeCatalog['DEPOSIT']) && (!$package || (int)$package['requires_deposit'] === 1)) {
        $fee = $feeCatalog['DEPOSIT'][0];
        $amount = (float)$fee['amount'];

        // Returned once the student has left, and occasionally short — that
        // difference is what the deposit report's "Retained" column exists for.
        $deposit = ['amount' => $amount, 'collected_at' => $signupDay->format('Y-m-d')];
        if ($left !== null && mt_rand(1, 100) <= 65) {
            $returnedOn = $left->modify('+' . mt_rand(7, 60) . ' days');
            if ($returnedOn > $today) {
                $returnedOn = $today;
            }
            $short = mt_rand(1, 100) <= 25 ? (float)pickOne([20, 30, 50]) : 0.0;
            $deposit['returned_at']     = $returnedOn->format('Y-m-d');
            $deposit['returned_amount'] = max(0, $amount - $short);
            $deposit['returned_method'] = pickOne(['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER']);
            $deposit['note']            = $short > 0 ? 'Partial return — outstanding balance offset' : 'Returned in full on withdrawal';
        }

        $invoices[] = makeInvoice($studentId, null, null, $levelId, $fee['name'], (int)$fee['id'],
            $signupDay, $signupDay, 'ONE_TIME', $amount, 'PAID', $signupDay, $deposit);
        $statusTally['PAID']++;
        $depositTaken = true;
    }

    /* ---- monthly tuition ---------------------------------------------- */

    if ($package) {
        $month = $joined->modify('first day of this month');
        $stop  = $lastActive->modify('first day of this month');

        while ($month <= $stop) {
            $periodStart = $month;
            $periodEnd   = $month->modify('last day of this month');
            // Due at the end of the month being billed, not a week in. With a
            // due date early in the month, every open invoice is overdue the
            // moment the month is a few weeks old, and the billing report's
            // Overdue card ends up identical to Outstanding — carrying no
            // information. Month-end keeps the current month legitimately
            // "outstanding but not yet due".
            $dueDate     = $periodEnd;
            $amount      = (float)$package['monthly_price'];

            // Age of the invoice drives how likely it is to be settled.
            $monthsOld = ((int)$today->format('Y') * 12 + (int)$today->format('n'))
                       - ((int)$month->format('Y') * 12 + (int)$month->format('n'));

            $roll = mt_rand(1, 100);
            if ($monthsOld <= 0) {
                // This month: often still open.
                $status = $roll <= 45 ? 'PAID' : ($roll <= 70 ? 'UNPAID' : ($roll <= 88 ? 'PARTIAL' : 'UNPAID'));
            } elseif ($monthsOld === 1) {
                $status = $roll <= 82 ? 'PAID' : ($roll <= 92 ? 'PARTIAL' : 'UNPAID');
            } else {
                // Older: nearly all closed, a small tail of bad debt and waivers.
                $status = $roll <= 93 ? 'PAID' : ($roll <= 96 ? 'UNPAID' : ($roll <= 98 ? 'PARTIAL' : 'WAIVED'));
            }

            $paid = 0.0;
            $txns = [];
            if ($status === 'PAID') {
                $paid = $amount;
                $payDate = $dueDate->modify(mt_rand(-6, 9) . ' days');
                if ($payDate > $today) { $payDate = $today; }
                $txns[] = ['date' => $payDate->format('Y-m-d'), 'amount' => $amount];
            } elseif ($status === 'PARTIAL') {
                $paid = round($amount * (mt_rand(30, 70) / 100), 2);
                $payDate = $dueDate->modify(mt_rand(-3, 12) . ' days');
                if ($payDate > $today) { $payDate = $today; }
                $txns[] = ['date' => $payDate->format('Y-m-d'), 'amount' => $paid];
            }

            $inv = makeInvoice($studentId, null, (int)$package['id'], $levelId, null, null,
                $periodStart, $periodEnd, 'MONTHLY', $amount, $status, null, null);
            $inv['amount_paid'] = $paid;
            $inv['due_date']    = $dueDate->format('Y-m-d');
            $inv['transactions'] = $txns;
            $invoices[] = $inv;
            $statusTally[$status]++;

            $month = $month->modify('+1 month');
        }
    }

    /* ---- attendance ---------------------------------------------------- */

    // Cover every class the student has ever been attached to, live or dropped.
    $spans = [];
    foreach ($historyByStudent[$studentId] ?? [] as $h) {
        $spans[] = [
            'class_id' => (int)$h['class_id'],
            'from'     => new DateTimeImmutable(substr($h['start_date'], 0, 10)),
            'to'       => !empty($h['end_date']) ? new DateTimeImmutable(substr($h['end_date'], 0, 10)) : $lastActive,
        ];
    }
    if (!$spans) {
        foreach ($classesByStudent[$studentId] ?? [] as $cid) {
            $spans[] = ['class_id' => $cid, 'from' => $joined, 'to' => $lastActive];
        }
    }

    foreach ($spans as $span) {
        $classId = $span['class_id'];
        $teacherId = $teacherForClass[$classId] ?? null;

        foreach ($sessionsByClass[$classId] ?? [] as $session) {
            $dow = $DAY_NUM[$session['day_of_week']] ?? null;
            if (!$dow) {
                continue;
            }

            // First occurrence of that weekday on or after the span start.
            $cursor = $span['from'];
            $shift  = ($dow - (int)$cursor->format('N') + 7) % 7;
            $cursor = $cursor->modify("+$shift days");

            $end = $span['to'] < $today ? $span['to'] : $today;

            while ($cursor <= $end) {
                $date = $cursor->format('Y-m-d');

                $roll = mt_rand(1, 100);
                $status = $roll <= 82 ? 'PRESENT'
                    : ($roll <= 88 ? 'LATE'
                    : ($roll <= 95 ? 'ABSENT'
                    : ($roll <= 99 ? 'MC' : 'HOLIDAY')));

                $attendance[] = [
                    'class_id'         => $classId,
                    'class_session_id' => (int)$session['class_session_id'],
                    'student_id'       => $studentId,
                    'attendance_date'  => $date,
                    'status'           => $status,
                    'teacher_id'       => $teacherId,
                    'level_id'         => $levelId,
                    'remarks'          => $status === 'MC' ? 'Medical certificate submitted' : null,
                ];
                $markTally[$status]++;

                // A booking to match, so the attendance report's integrity check
                // stays clean — bar a small slice left unbooked on purpose, which
                // is exactly the "marked without a booking" case it hunts for.
                if (mt_rand(1, 100) > 3) {
                    $bookings[] = [
                        'class_session_id' => (int)$session['class_session_id'],
                        'session_date'     => $date,
                        'student_id'       => $studentId,
                        'booked_by'        => $adminId,
                    ];
                }

                if (!isset($earliestPerClass[$classId]) || $date < $earliestPerClass[$classId]) {
                    $earliestPerClass[$classId] = $date;
                }

                $cursor = $cursor->modify('+7 days');
            }
        }
    }
}

function makeInvoice(int $studentId, ?int $classId, ?int $packageId, ?int $levelId, ?string $label,
                     ?int $feeCatalogId, DateTimeImmutable $start, DateTimeImmutable $end,
                     string $feeType, float $amount, string $status, ?DateTimeImmutable $paidOn, ?array $deposit): array
{
    return [
        'student_id'   => $studentId,
        'class_id'     => $classId,
        'package_id'   => $packageId,
        'level_id'     => $levelId,
        'item_label'   => $label,
        'fee_catalog_id' => $feeCatalogId,
        'period_start' => $start->format('Y-m-d'),
        'period_end'   => $end->format('Y-m-d'),
        'fee_type'     => $feeType,
        'amount_due'   => $amount,
        'amount_paid'  => $status === 'PAID' ? $amount : 0.0,
        'status'       => $status,
        'due_date'     => null,
        'transactions' => $status === 'PAID' && $paidOn
            ? [['date' => $paidOn->format('Y-m-d'), 'amount' => $amount]]
            : [],
        'deposit'      => $deposit,
    ];
}

/* ---------------------------------------------------------------- report -- */

$txnCount = 0;
$depCount = 0;
foreach ($invoices as $inv) {
    $txnCount += count($inv['transactions']);
    if (!empty($inv['deposit'])) { $depCount++; }
}

echo "Database   : " . BASE_URL . ($isLocal ? " (local)" : " (NON-LOCAL — forced)") . "\n";
echo "Students   : " . count($demoStudents) . " demo students\n\n";
printf("Invoices   : %d  (%s)\n", count($invoices),
    implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($statusTally), $statusTally)));
printf("Payments   : %d transactions\n", $txnCount);
printf("Deposits   : %d\n", $depCount);
printf("Attendance : %d marks  (%s)\n", count($attendance),
    implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($markTally), $markTally)));
printf("Bookings   : %d\n\n", count($bookings));

if ($opts['dry-run'] || !$opts['confirm']) {
    echo $opts['dry-run'] ? "Dry run — nothing written.\n" : "Nothing written. Re-run with --confirm to insert.\n";
    exit(0);
}

/* ---------------------------------------------------------------- insert -- */

/** Multi-row insert in chunks — 17k single-row round trips is minutes, this is seconds. */
function bulkInsert(PDO $pdo, string $table, array $columns, array $rows, int $chunk = 400): int
{
    if (!$rows) {
        return 0;
    }
    $colSql = '`' . implode('`,`', $columns) . '`';
    $one    = '(' . rtrim(str_repeat('?,', count($columns)), ',') . ')';
    $total  = 0;

    foreach (array_chunk($rows, $chunk) as $batch) {
        $sql = "INSERT INTO $table ($colSql) VALUES " . implode(',', array_fill(0, count($batch), $one));
        $flat = [];
        foreach ($batch as $r) {
            foreach ($columns as $c) {
                $flat[] = $r[$c] ?? null;
            }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($flat);
        $total += $stmt->rowCount();
    }
    return $total;
}

$pdo->beginTransaction();
try {
    // Invoices go in one at a time: each needs its own id for the transaction
    // and deposit rows that hang off it.
    $invStmt = $pdo->prepare("
        INSERT INTO student_class_payments
            (student_id, class_id, package_id, subscription_id, level_id, item_label, fee_catalog_id,
             billing_period_start, billing_period_end, fee_type, amount_due, amount_paid,
             payment_status, due_date, remarks, created_at, updated_at)
        VALUES
            (:student_id, :class_id, :package_id, NULL, :level_id, :item_label, :fee_catalog_id,
             :start, :end, :fee_type, :amount_due, :amount_paid,
             :status, :due_date, :remarks, :created_at, :updated_at)
    ");
    // Named placeholders are never reused above: config/database.php turns
    // ATTR_EMULATE_PREPARES off, and real prepared statements reject a name
    // bound twice with HY093.
    $txnStmt = $pdo->prepare("
        INSERT INTO payment_transactions
            (student_class_payment_id, payment_date, amount, payment_method, reference_no, created_at)
        VALUES (:scp, :date, :amount, :method, :ref, :created_at)
    ");
    $depStmt = $pdo->prepare("
        INSERT INTO student_deposits
            (student_id, student_class_payment_id, amount, status, collected_at,
             returned_at, returned_amount, returned_method, note, created_by, returned_by, created_at, updated_at)
        VALUES (:student_id, :scp, :amount, :status, :collected_at,
                :returned_at, :returned_amount, :returned_method, :note, :by, :returned_by, :created_at, :updated_at)
    ");

    $methods = ['CASH', 'BANK_TRANSFER', 'ONLINE_TRANSFER', 'CARD', 'E_WALLET'];
    $invCount = 0;

    foreach ($invoices as $inv) {
        $invStmt->execute([
            'student_id'     => $inv['student_id'],
            'class_id'       => $inv['class_id'],
            'package_id'     => $inv['package_id'],
            'level_id'       => $inv['level_id'],
            'item_label'     => $inv['item_label'],
            'fee_catalog_id' => $inv['fee_catalog_id'],
            'start'          => $inv['period_start'],
            'end'            => $inv['period_end'],
            'fee_type'       => $inv['fee_type'],
            'amount_due'     => $inv['amount_due'],
            'amount_paid'    => $inv['amount_paid'],
            'status'         => $inv['status'],
            'due_date'       => $inv['due_date'],
            'remarks'        => DEMO_MARKER,
            'created_at'     => $inv['period_start'] . ' 09:30:00',
            'updated_at'     => $inv['period_start'] . ' 09:30:00',
        ]);
        $scpId = (int)$pdo->lastInsertId();
        $invCount++;

        foreach ($inv['transactions'] as $t) {
            $method = $methods[array_rand($methods)];
            $ref = match ($method) {
                'CASH'            => 'RCPT-' . str_replace('-', '', $t['date']) . '-' . mt_rand(100, 999),
                'ONLINE_TRANSFER' => 'FPX' . mt_rand(10000000, 99999999),
                'BANK_TRANSFER'   => 'TXN' . mt_rand(100000000, 999999999),
                default           => 'REF' . mt_rand(1000000, 9999999),
            };
            $txnStmt->execute([
                'scp'        => $scpId,
                'date'       => $t['date'],
                'amount'     => $t['amount'],
                'method'     => $method,
                'ref'        => $ref,
                'created_at' => $t['date'] . ' 11:00:00',
            ]);
        }

        if (!empty($inv['deposit'])) {
            $d = $inv['deposit'];
            $returned = isset($d['returned_at']);
            $depStmt->execute([
                'student_id'      => $inv['student_id'],
                'scp'             => $scpId,
                'amount'          => $d['amount'],
                'status'          => $returned ? 'RETURNED' : 'HELD',
                'collected_at'    => $d['collected_at'],
                'returned_at'     => $d['returned_at']     ?? null,
                'returned_amount' => $d['returned_amount'] ?? null,
                'returned_method' => $d['returned_method'] ?? null,
                'note'            => $d['note'] ?? '',
                'by'              => $adminId,
                'returned_by'     => $returned ? $adminId : null,
                'created_at'      => $d['collected_at'] . ' 12:00:00',
                'updated_at'      => $d['collected_at'] . ' 12:00:00',
            ]);
        }
    }

    $marks = bulkInsert($pdo, 'attendance',
        ['class_id', 'class_session_id', 'student_id', 'attendance_date', 'status', 'teacher_id', 'level_id', 'remarks'],
        $attendance);

    $booked = bulkInsert($pdo, 'class_session_bookings',
        ['class_session_id', 'session_date', 'student_id', 'status', 'booked_by'],
        array_map(fn($b) => $b + ['status' => 'BOOKED'], $bookings));

    // Optional: pull class start dates back so they precede their attendance.
    $aligned = 0;
    if ($opts['align-class-dates'] && $earliestPerClass) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS demo_class_start_dates (
                class_id INT PRIMARY KEY,
                original_start_date DATE NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $saveStmt = $pdo->prepare("INSERT IGNORE INTO demo_class_start_dates (class_id, original_start_date)
                                   SELECT id, start_date FROM classes WHERE id = :id");
        $moveStmt = $pdo->prepare("UPDATE classes SET start_date = :d
                                   WHERE id = :id AND (start_date IS NULL OR start_date > :d2)");
        foreach ($earliestPerClass as $classId => $earliest) {
            $saveStmt->execute(['id' => $classId]);
            $moveStmt->execute(['d' => $earliest, 'id' => $classId, 'd2' => $earliest]);
            $aligned += $moveStmt->rowCount();
        }
    }

    $pdo->commit();

    printf("Inserted %d invoices, %d payments, %d deposits, %d attendance marks, %d bookings.\n",
        $invCount, $txnCount, $depCount, $marks, $booked);
    if ($opts['align-class-dates']) {
        printf("Moved %d class start_dates back (originals kept in demo_class_start_dates).\n", $aligned);
    }
    echo "Remove it all with: php database/seeds/2026-08-19_demo_billing_attendance.php --rollback --confirm\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    exit("Insert failed, transaction rolled back — no partial data: " . $e->getMessage() . "\n");
}
