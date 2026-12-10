<?php
/**
 * Demo student intake — fabricated students enrolled Jan 2025 → today.
 *
 * Creates N students (default 300) spread across the branches that actually
 * have active classes, assigned to real classes and levels from this database.
 * Written as a script rather than a .sql file because every foreign key has to
 * be looked up first — branch ids, class ids and level ids differ per install,
 * so a static dump would silently attach students to the wrong centre.
 *
 * EVERY ROW IT CREATES IS TAGGED, so it can be removed exactly:
 *   users.username     demo_*
 *   users.email        *@demo.mandarinclass.invalid
 *   students.student_code  DEMO****
 *   students.remarks   contains [DEMO DATA]
 *
 * The email domain is deliberately a .invalid one (RFC 2606, reserved and
 * guaranteed never to resolve). This app sends real email through Zoho SMTP,
 * and 300 fabricated students with plausible addresses would otherwise be 300
 * strangers receiving payment notices the first time someone runs a batch.
 *
 * Usage (from the project root):
 *   php database/seeds/2026-08-19_demo_students.php --dry-run
 *   php database/seeds/2026-08-19_demo_students.php --confirm
 *   php database/seeds/2026-08-19_demo_students.php --confirm --count=500
 *   php database/seeds/2026-08-19_demo_students.php --rollback --confirm
 *
 * Refuses to touch a non-local database unless --force is also given, since a
 * production run would put 300 fake students in front of the client.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This seeder is CLI-only.\n");
}

require_once __DIR__ . '/../../config/app.php';
require_once __DIR__ . '/../../config/database.php';

/* --------------------------------------------------------------- options -- */

$opts = [
    'confirm'  => false,
    'rollback' => false,
    'dry-run'  => false,
    'force'    => false,
    'count'    => 300,
    'seed'     => 20250119,
];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $key = $m[1];
        if (!array_key_exists($key, $opts)) {
            exit("Unknown option: $arg\n");
        }
        $opts[$key] = isset($m[2]) ? $m[2] : true;
    } else {
        exit("Unexpected argument: $arg\n");
    }
}

$count = max(1, (int)$opts['count']);

// Deterministic: the same seed produces the same 300 students, so a re-run
// after a rollback reproduces the identical dataset rather than a new one.
mt_srand((int)$opts['seed']);

$isLocal = stripos(BASE_URL, 'localhost') !== false || stripos(BASE_URL, '127.0.0.1') !== false;
if (!$isLocal && !$opts['force']) {
    exit("BASE_URL (" . BASE_URL . ") does not look local. Refusing to seed demo data.\n"
        . "Re-run with --force if you really mean to.\n");
}

$pdo = (new Database())->connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const DEMO_EMAIL_DOMAIN = 'demo.mandarinclass.invalid';
const DEMO_MARKER       = '[DEMO DATA]';

/* -------------------------------------------------------------- rollback -- */

if ($opts['rollback']) {
    $ids = $pdo->query("
        SELECT s.id AS student_id, u.id AS user_id
        FROM students s
        INNER JOIN users u ON s.user_id = u.id
        WHERE u.email LIKE '%@" . DEMO_EMAIL_DOMAIN . "'
    ")->fetchAll(PDO::FETCH_ASSOC);

    if (!$ids) {
        exit("No demo students found — nothing to roll back.\n");
    }

    printf("Found %d demo students.\n", count($ids));
    if (!$opts['confirm']) {
        exit("Dry run. Re-run with --rollback --confirm to delete them.\n");
    }

    $studentIds = array_column($ids, 'student_id');
    $userIds    = array_column($ids, 'user_id');
    $sIn = implode(',', array_map('intval', $studentIds));
    $uIn = implode(',', array_map('intval', $userIds));

    $pdo->beginTransaction();
    try {
        // Anything the companion billing/attendance seeder hung off these
        // students goes first — deleting the students alone would leave those
        // rows pointing at ids that no longer exist.
        $n = $pdo->exec("DELETE FROM payment_transactions
                         WHERE student_class_payment_id IN
                               (SELECT id FROM student_class_payments WHERE student_id IN ($sIn))");
        printf("  %-28s %d rows\n", 'payment_transactions', $n);

        foreach (['attendance', 'class_session_bookings', 'student_deposits', 'student_class_payments'] as $t) {
            $n = $pdo->exec("DELETE FROM $t WHERE student_id IN ($sIn)");
            printf("  %-28s %d rows\n", $t, $n);
        }

        // Children first — these tables have no ON DELETE CASCADE to rely on.
        foreach (['student_enrollment_history', 'student_levels', 'student_classes', 'student_branches'] as $t) {
            $n = $pdo->exec("DELETE FROM $t WHERE student_id IN ($sIn)");
            printf("  %-28s %d rows\n", $t, $n);
        }
        printf("  %-28s %d rows\n", 'students', $pdo->exec("DELETE FROM students WHERE id IN ($sIn)"));
        printf("  %-28s %d rows\n", 'users', $pdo->exec("DELETE FROM users WHERE id IN ($uIn)"));
        $pdo->commit();
        echo "Rollback complete.\n";
    } catch (Throwable $e) {
        $pdo->rollBack();
        exit("Rollback failed, nothing deleted: " . $e->getMessage() . "\n");
    }
    exit(0);
}

/* ------------------------------------------------------ reference data ---- */

// Only branches that actually have active classes — seeding students into a
// centre with nothing to attend produces a roster that looks broken.
$branches = $pdo->query("
    SELECT b.id, b.branch_name, b.city, b.state
    FROM branches b
    WHERE b.status = 'ACTIVE'
      AND EXISTS (SELECT 1 FROM classes c WHERE c.branch_id = b.id AND c.status = 'ACTIVE')
    ORDER BY b.id
")->fetchAll(PDO::FETCH_ASSOC);

if (!$branches) {
    exit("No active branch has any active class — seed classes first.\n");
}

$classesByBranch = [];
foreach ($pdo->query("
    SELECT id, class_name, branch_id, capacity, is_online
    FROM classes WHERE status = 'ACTIVE' ORDER BY branch_id, id
")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $classesByBranch[(int)$c['branch_id']][] = $c;
}

$levels = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name, p.audience
    FROM levels l
    INNER JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' AND p.status = 'ACTIVE'
    ORDER BY p.id, l.sort_order, l.id
")->fetchAll(PDO::FETCH_ASSOC);

$childLevels = array_values(array_filter($levels, fn($l) => $l['audience'] === 'CHILDREN'));
$adultLevels = array_values(array_filter($levels, fn($l) => $l['audience'] === 'ADULTS'));
$anyLevels   = $levels;

// An admin to credit the level assignment to, matching what the UI would write.
// Main roles live in user_roles since the permission redesign (phase 5);
// older databases still have users.role.
$hasRoleCol = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
$hasHomeRoles = (bool)$pdo->query("SHOW TABLES LIKE 'user_roles'")->fetch()
    && (bool)$pdo->query("SHOW COLUMNS FROM user_roles LIKE 'is_home'")->fetch();
$createdBy = (int)($pdo->query($hasHomeRoles ? "
    SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id AND ur.is_home = 1 JOIN roles r ON r.id = ur.role_id
    WHERE r.legacy_role IN ('SUPER_ADMIN','ADMIN') ORDER BY FIELD(r.legacy_role,'ADMIN','SUPER_ADMIN') LIMIT 1
" : "
    SELECT id FROM users WHERE role IN ('SUPER_ADMIN','ADMIN') ORDER BY FIELD(role,'ADMIN','SUPER_ADMIN') LIMIT 1
")->fetchColumn() ?: 0) ?: null;

/* ------------------------------------------------------------- name pool -- */

// Malaysian mix: Chinese, Malay and Indian names, since that is who actually
// studies at a KL Mandarin centre.
//
// Pools are split by gender and the student's gender is DERIVED from the name
// picked, never rolled separately. Malay patronymics (bin/binti) and Indian
// ones (a/l "son of" / a/p "daughter of") must agree with the given name — a
// roster showing "Balqis Aleeya bin Rahman" is instantly wrong to any Malaysian
// reader and gives the whole demo away.
$chineseSurnames = ['Tan','Lim','Lee','Ng','Wong','Chan','Cheah','Goh','Ong','Teo','Yeo','Low','Koh','Chin','Foo','Ho','Kwok','Loh','Sim','Toh','Chua','Yap','Neo','Seah','Lau'];

$chineseGivenM = ['Wei Jie','Xiao Ming','Zi Xuan','Jun Hao','Zhi Hao','Chee Keong','Boon Hock','Yong Sheng','Cheng Yu','Hao Ran','Zi Yang','Kok Wai'];
$chineseGivenF = ['Jia Hui','Kai Xin','Yi Ling','Mei Ling','Shu Fen','Wen Xin','Hui Ying','Siew Lan','Li Wen','Xin Yi','Jing Yi','Pei Shan','Rui En','Xin Ru'];
$chineseNamesM = ['伟杰','小明','子轩','俊豪','志豪','永盛','承宇','浩然','子扬'];
$chineseNamesF = ['家慧','凯欣','怡玲','美玲','淑芬','文欣','慧英','丽雯','欣怡','静怡','佩珊','睿恩'];

$malayGivenM   = ['Muhammad Aiman','Ahmad Danial','Muhammad Haziq','Amirul Hakim','Muhammad Irfan','Adam Rayyan','Zafran Hakimi'];
$malayGivenF   = ['Nur Aisyah','Siti Nurhaliza','Nurul Izzah','Farah Adlina','Nur Syafiqah','Alya Sofea','Balqis Aleeya'];
$malayFather   = ['Abdullah','Ismail','Rahman','Yusof','Hassan','Ibrahim'];

$indianGivenM  = ['Arjun','Ravi','Suresh','Vikram','Dinesh','Karthik'];
$indianGivenF  = ['Priya','Kavitha','Meena','Anitha','Shanti','Divya'];
$indianFather  = ['Muthusamy','Krishnan','Subramaniam','Rajendran','Ganesan'];

$cityByState = [
    'W.P. Kuala Lumpur' => ['Kuala Lumpur','Setapak','Cheras','Wangsa Maju'],
    'Selangor'          => ['Kajang','Petaling Jaya','Puchong','Shah Alam','Subang Jaya','Ampang'],
];

$streets = ['Jalan Melawati','Jalan SS25','Jalan Prima','Jalan Bukit','Jalan Damai','Jalan Cempaka','Jalan Anggerik','Jalan Kenari','Jalan Seri','Jalan Mutiara'];

function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }

/* ------------------------------------------------- intake distribution ---- */

// Enrolment dates run Jan 2025 → today, weighted by month. A language centre
// does not take a flat 15 students a month: January and the mid-year school
// break are heavy, the Dec holidays and Ramadan/Raya period are light. A flat
// spread would make the new-student report's trend chart a meaningless line.
$monthWeight = [1 => 2.4, 2 => 1.2, 3 => 1.3, 4 => 1.0, 5 => 1.2, 6 => 1.8,
                7 => 1.6, 8 => 1.1, 9 => 1.2, 10 => 1.0, 11 => 0.8, 12 => 0.6];

$startMonth = new DateTimeImmutable('2025-01-01');
$today      = new DateTimeImmutable(date('Y-m-d'));

$months = [];
$cursor = $startMonth;
while ($cursor <= $today) {
    $months[] = $cursor;
    $cursor = $cursor->modify('+1 month');
}

$weights = array_map(fn(DateTimeImmutable $m) => $monthWeight[(int)$m->format('n')], $months);
$weightTotal = array_sum($weights);

// Hand out the requested count across months in proportion to the weights.
$perMonth = [];
$allocated = 0;
foreach ($months as $i => $m) {
    $n = (int)floor($count * $weights[$i] / $weightTotal);
    $perMonth[$i] = $n;
    $allocated += $n;
}
// Rounding leftovers go to the heaviest months.
$order = $weights;
arsort($order);
foreach (array_keys($order) as $i) {
    if ($allocated >= $count) break;
    $perMonth[$i]++;
    $allocated++;
}

/* ------------------------------------------------------------- generate --- */

$existingCodes = array_flip($pdo->query("SELECT student_code FROM students")->fetchAll(PDO::FETCH_COLUMN));
$existingUsers = array_flip($pdo->query("SELECT username FROM users")->fetchAll(PDO::FETCH_COLUMN));

$demoPassword = 'demo1234';
$passwordHash = password_hash($demoPassword, PASSWORD_DEFAULT);

$rows = [];
$serial = 0;

foreach ($months as $i => $month) {
    $daysInMonth = (int)$month->format('t');

    for ($k = 0; $k < $perMonth[$i]; $k++) {
        $day = mt_rand(1, $daysInMonth);
        $enrolled = $month->setDate((int)$month->format('Y'), (int)$month->format('n'), $day);
        if ($enrolled > $today) {
            $enrolled = $today;
        }

        // Ethnic mix roughly reflecting a KL Mandarin centre's intake. Gender is
        // chosen first, then every part of the name is drawn to agree with it.
        $isMale = mt_rand(0, 1) === 1;
        $gender = $isMale ? 'MALE' : 'FEMALE';

        $roll = mt_rand(1, 100);
        if ($roll <= 62) {
            $name    = pick($chineseSurnames) . ' ' . pick($isMale ? $chineseGivenM : $chineseGivenF);
            $chinese = pick($isMale ? $chineseNamesM : $chineseNamesF);
        } elseif ($roll <= 85) {
            $name    = pick($isMale ? $malayGivenM : $malayGivenF)
                . ($isMale ? ' bin ' : ' binti ') . pick($malayFather);
            $chinese = '';
        } else {
            $name    = pick($isMale ? $indianGivenM : $indianGivenF)
                . ($isMale ? ' a/l ' : ' a/p ') . pick($indianFather);
            $chinese = '';
        }

        // Roughly 55% children, matching a centre that runs both streams.
        $isChild = mt_rand(1, 100) <= 55;
        $age     = $isChild ? mt_rand(6, 17) : mt_rand(18, 55);
        $dob     = $enrolled->modify("-$age years")->modify('-' . mt_rand(0, 364) . ' days');

        $levelPool = $isChild ? ($childLevels ?: $anyLevels) : ($adultLevels ?: $anyLevels);
        $level     = $levelPool ? pick($levelPool) : null;

        $branch  = pick($branches);
        $classes = $classesByBranch[(int)$branch['id']] ?? [];
        $class   = $classes ? pick($classes) : null;

        // A minority take a second class at the same centre.
        $secondClass = null;
        if ($class && count($classes) > 1 && mt_rand(1, 100) <= 12) {
            do { $secondClass = pick($classes); } while ((int)$secondClass['id'] === (int)$class['id']);
        }

        // Churn rises with age of the cohort: someone who joined in early 2025
        // is far more likely to have left than a July 2026 joiner.
        $monthsSince = (int)$enrolled->diff($today)->format('%a') / 30.44;
        $leaveChance = min(45, (int)round($monthsSince * 2.2));
        $isActive    = mt_rand(1, 100) > $leaveChance;

        $endedAt = null;
        $wasDropped = false;
        if (!$isActive) {
            // Left somewhere between 2 months after joining and today.
            $span = max(1, (int)$enrolled->diff($today)->format('%a') - 60);
            $endedAt = $enrolled->modify('+' . mt_rand(60, 60 + $span) . ' days');
            if ($endedAt > $today) {
                $endedAt = $today;
            }

            // Two real-world endings, both represented. Dropping the class
            // (modules/admin/students/classes.php) deletes the student_classes
            // row AND closes the history span via close_enrollment_period();
            // simply flipping the status (students/toggle-status.php) touches
            // neither. Admins do both, so seed both — and never the impossible
            // in-between of a closed span on a still-enrolled student.
            $wasDropped = mt_rand(1, 100) <= 60;
        }

        $serial++;
        $code = sprintf('DEMO%04d', $serial);
        while (isset($existingCodes[$code])) {
            $serial++;
            $code = sprintf('DEMO%04d', $serial);
        }
        $existingCodes[$code] = true;

        $username = 'demo_' . strtolower(preg_replace('/[^a-z0-9]/i', '', explode(' ', $name)[0])) . $serial;
        while (isset($existingUsers[$username])) {
            $username .= 'x';
        }
        $existingUsers[$username] = true;

        $state = pick(array_keys($cityByState));

        $rows[] = [
            'username'      => $username,
            'email'         => strtolower($username) . '@' . DEMO_EMAIL_DOMAIN,
            'full_name'     => $name . ($chinese !== '' ? ' ' . $chinese : ''),
            'gender'        => $gender,
            'date_of_birth' => $dob->format('Y-m-d'),
            'mobile_number' => '+6011-' . mt_rand(2000, 2999) . ' ' . str_pad((string)mt_rand(0, 9999), 4, '0', STR_PAD_LEFT),
            'address1'      => mt_rand(1, 200) . ', ' . pick($streets),
            'city'          => pick($cityByState[$state]),
            'state'         => $state,
            'postcode'      => (string)mt_rand(40000, 68999),
            'student_code'  => $code,
            'enrolled'      => $enrolled->format('Y-m-d'),
            'status'        => $isActive ? 'ACTIVE' : 'INACTIVE',
            'ended_at'      => $endedAt ? $endedAt->format('Y-m-d') : null,
            'was_dropped'   => $wasDropped,
            'branch_id'     => (int)$branch['id'],
            'class_id'      => $class ? (int)$class['id'] : null,
            'class2_id'     => $secondClass ? (int)$secondClass['id'] : null,
            'level_id'      => $level ? (int)$level['id'] : null,
            'is_child'      => $isChild,
        ];
    }
}

/* ---------------------------------------------------------------- report -- */

echo "Database : " . BASE_URL . ($isLocal ? " (local)" : " (NON-LOCAL — forced)") . "\n";
echo "Branches : " . count($branches) . " with active classes\n";
echo "Levels   : " . count($levels) . " active\n";
echo "Planned  : " . count($rows) . " students, "
    . $months[0]->format('M Y') . " → " . $today->format('M Y') . "\n\n";

$byYearMonth = [];
$activeCount = 0;
foreach ($rows as $r) {
    $byYearMonth[substr($r['enrolled'], 0, 7)] = ($byYearMonth[substr($r['enrolled'], 0, 7)] ?? 0) + 1;
    if ($r['status'] === 'ACTIVE') $activeCount++;
}
ksort($byYearMonth);
foreach ($byYearMonth as $ym => $n) {
    printf("  %s  %-3d %s\n", $ym, $n, str_repeat('#', (int)ceil($n / 1.5)));
}
printf("\n  active %d / inactive %d\n\n", $activeCount, count($rows) - $activeCount);

if ($opts['dry-run'] || !$opts['confirm']) {
    echo $opts['dry-run']
        ? "Dry run — nothing written.\n"
        : "Nothing written. Re-run with --confirm to insert.\n";
    exit(0);
}

/* ---------------------------------------------------------------- insert -- */

$userStmt = $pdo->prepare("
    INSERT INTO users (username, email, password_hash, full_name, gender, date_of_birth,
                       mobile_number, address1, city, state, postcode, country, " . ($hasRoleCol ? "role, " : "") . "status, created_at)
    VALUES (:username, :email, :hash, :full_name, :gender, :dob,
            :mobile, :address1, :city, :state, :postcode, 'Malaysia', " . ($hasRoleCol ? "'STUDENT', " : "") . ":status, :created_at)
");
$homeRoleStmt = $hasHomeRoles ? $pdo->prepare("
    INSERT IGNORE INTO user_roles (user_id, role_id, is_home) SELECT :uid, id, 1 FROM roles WHERE role_key = 'student'
") : null;
$studentStmt = $pdo->prepare("
    INSERT INTO students (user_id, student_code, enrollment_date, status, remarks, created_at)
    VALUES (:user_id, :code, :enrolled, :status, :remarks, :created_at)
");
$branchStmt  = $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)");
$classStmt   = $pdo->prepare("INSERT INTO student_classes  (student_id, class_id)  VALUES (:s, :c)");
$levelStmt   = $pdo->prepare("
    INSERT INTO student_levels (student_id, level_id, status, started_at, ended_at, note, created_by)
    VALUES (:s, :l, :status, :started, :ended, :note, :by)
");
$historyStmt = $pdo->prepare("
    INSERT INTO student_enrollment_history (student_id, class_id, start_date, end_date)
    VALUES (:s, :c, :start, :end)
");

$pdo->beginTransaction();
try {
    $inserted = 0;
    foreach ($rows as $r) {
        $userStmt->execute([
            'username'   => $r['username'],
            'email'      => $r['email'],
            'hash'       => $passwordHash,
            'full_name'  => $r['full_name'],
            'gender'     => $r['gender'],
            'dob'        => $r['date_of_birth'],
            'mobile'     => $r['mobile_number'],
            'address1'   => $r['address1'],
            'city'       => $r['city'],
            'state'      => $r['state'],
            'postcode'   => $r['postcode'],
            // An inactive student keeps an inactive login, same as the UI does.
            'status'     => $r['status'],
            'created_at' => $r['enrolled'] . ' 09:00:00',
        ]);
        $userId = (int)$pdo->lastInsertId();
        if ($homeRoleStmt) {
            $homeRoleStmt->execute(['uid' => $userId]);
        }

        $studentStmt->execute([
            'user_id'    => $userId,
            'code'       => $r['student_code'],
            'enrolled'   => $r['enrolled'],
            'status'     => $r['status'],
            'remarks'    => DEMO_MARKER . ' seeded intake ' . $r['enrolled']
                . ($r['is_child'] ? ' · children' : ' · adult'),
            'created_at' => $r['enrolled'] . ' 09:00:00',
        ]);
        $studentId = (int)$pdo->lastInsertId();

        $branchStmt->execute(['s' => $studentId, 'b' => $r['branch_id']]);

        foreach (array_filter([$r['class_id'], $r['class2_id']]) as $classId) {
            // A dropped student keeps the history row but loses the live
            // enrolment — exactly what the drop action leaves behind.
            if (!$r['was_dropped']) {
                $classStmt->execute(['s' => $studentId, 'c' => $classId]);
            }
            $historyStmt->execute([
                's'     => $studentId,
                'c'     => $classId,
                'start' => $r['enrolled'] . ' 09:00:00',
                'end'   => $r['was_dropped'] && $r['ended_at'] ? $r['ended_at'] . ' 18:00:00' : null,
            ]);
        }

        if ($r['level_id']) {
            // Always ACTIVE. Nothing in the app ends a level when a student is
            // deactivated — assign_student_level() only ends the previous row on
            // a PROMOTION. Seeding ENDED here would invent a state the app never
            // creates and would inflate the student report's "no level set".
            $levelStmt->execute([
                's'       => $studentId,
                'l'       => $r['level_id'],
                'status'  => 'ACTIVE',
                'started' => $r['enrolled'],
                'ended'   => null,
                'note'    => DEMO_MARKER . ' initial placement',
                'by'      => $createdBy,
            ]);
        }

        $inserted++;
    }

    $pdo->commit();
    printf("Inserted %d demo students.\n", $inserted);
    printf("Login for any of them: username as listed, password '%s'.\n", $demoPassword);
    echo "Remove them all with: php database/seeds/2026-08-19_demo_students.php --rollback --confirm\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    exit("Insert failed, transaction rolled back — no partial data: " . $e->getMessage() . "\n");
}
