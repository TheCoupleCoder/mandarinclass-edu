<?php
/**
 * Teaching helpers for the redesigned teacher/admin portal:
 *   - teacher check-in / check-out per class occurrence (teacher_session_clock)
 *   - optional arrival / leave times on a student's attendance mark
 *   - occurrence listing (which class runs on which date, who is teaching it)
 *
 * A teacher's own time is recorded separately from student attendance on
 * purpose: a class may run 8–10 pm while students arrive or leave at different
 * times, and the teacher's hours must not follow the students'.
 *
 * Required from functions.php. Every ensure_* below is idempotent and runs on
 * page load (the same self-healing pattern the rest of the app uses); the SQL
 * file database/migrations/2026-10-12_teacher_clock.sql does the same once.
 */

/* =========================
   Schema
========================= */

function ensure_teacher_clock_table(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS teacher_session_clock (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT          NOT NULL,
            session_date     DATE         NOT NULL,
            teacher_id       INT          NOT NULL,
            check_in         DATETIME     NULL,
            check_out        DATETIME     NULL,
            status           ENUM('TAUGHT','COVERED','NOT_HELD') NOT NULL DEFAULT 'TAUGHT',
            covered_by       INT          NULL,
            edited_late      TINYINT(1)   NOT NULL DEFAULT 0,
            note             VARCHAR(255) NOT NULL DEFAULT '',
            updated_by       INT          NULL,
            created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_clock (class_session_id, session_date, teacher_id),
            INDEX idx_clock_teacher_date (teacher_id, session_date),
            INDEX idx_clock_date (session_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    ensure_teacher_clock_location_schema($pdo);
}

/**
 * Clock-in location check + change history. Idempotent; runs once per request.
 * Mirrors database/migrations/2026-11-03_teacher_clock_location_history.sql.
 *
 *   branches.latitude / longitude / geofence_m — where the branch is, and how
 *       close (metres) a teacher must be to clock in or out there.
 *   branches.location_check — 1 (default): teachers' location is checked at
 *       check-in / check-out and recorded on time edits; 0: no location is
 *       asked for at that branch (times are tagged NO_CHECK / MANUAL).
 *   teacher_session_clock.check_in_source / check_out_source — how each time
 *       got there: LOCATION (verified on site), ONLINE (online class, no check),
 *       UNVERIFIED (branch has no coordinates yet), MANUAL (typed in by the
 *       teacher), ADMIN (entered by the office).
 *   teacher_session_clock_history — one row per change, never updated or
 *       deleted: old/new values, who, when, from where. Refused clock-ins
 *       (too far away) are logged too, as IN_DENIED / OUT_DENIED.
 */
function ensure_teacher_clock_location_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $branchCols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches'
    ")->fetchAll(PDO::FETCH_COLUMN);
    $add = [];
    if (!in_array('latitude', $branchCols, true))   $add[] = "ADD COLUMN latitude DECIMAL(10,7) NULL";
    if (!in_array('longitude', $branchCols, true))  $add[] = "ADD COLUMN longitude DECIMAL(10,7) NULL";
    if (!in_array('geofence_m', $branchCols, true)) $add[] = "ADD COLUMN geofence_m INT NOT NULL DEFAULT 150";
    if (!in_array('location_check', $branchCols, true)) $add[] = "ADD COLUMN location_check TINYINT(1) NOT NULL DEFAULT 1";
    if ($add) {
        $pdo->exec("ALTER TABLE branches " . implode(', ', $add));
    }

    $clockCols = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_session_clock'
    ")->fetchAll(PDO::FETCH_COLUMN);
    $add = [];
    if (!in_array('check_in_source', $clockCols, true))  $add[] = "ADD COLUMN check_in_source VARCHAR(12) NULL";
    if (!in_array('check_out_source', $clockCols, true)) $add[] = "ADD COLUMN check_out_source VARCHAR(12) NULL";
    if ($add) {
        $pdo->exec("ALTER TABLE teacher_session_clock " . implode(', ', $add));
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS teacher_session_clock_history (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            class_session_id INT          NOT NULL,
            session_date     DATE         NOT NULL,
            teacher_id       INT          NOT NULL,
            action           VARCHAR(20)  NOT NULL,
            source           VARCHAR(12)  NULL,
            old_check_in     DATETIME     NULL,
            new_check_in     DATETIME     NULL,
            old_check_out    DATETIME     NULL,
            new_check_out    DATETIME     NULL,
            old_status       VARCHAR(10)  NULL,
            new_status       VARCHAR(10)  NULL,
            old_covered_by   INT          NULL,
            new_covered_by   INT          NULL,
            branch_id        INT          NULL,
            latitude         DECIMAL(10,7) NULL,
            longitude        DECIMAL(10,7) NULL,
            accuracy_m       INT          NULL,
            distance_m       INT          NULL,
            note             VARCHAR(255) NOT NULL DEFAULT '',
            changed_by       INT          NULL,
            changed_role     VARCHAR(20)  NULL,
            ip_address       VARCHAR(45)  NOT NULL DEFAULT '',
            user_agent       VARCHAR(255) NOT NULL DEFAULT '',
            created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_tch_occ (class_session_id, session_date),
            INDEX idx_tch_teacher_date (teacher_id, session_date),
            INDEX idx_tch_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Appends one row to the clock history. $old / $new are clock rows (or []),
 * $meta: action, source, branch_id, latitude, longitude, accuracy_m,
 * distance_m, note. Never throws — a history failure must not lose the clock.
 */
function teacher_clock_history_add(PDO $pdo, int $classSessionId, string $date, int $teacherId, array $old, array $new, array $meta): void
{
    try {
        ensure_teacher_clock_location_schema($pdo);
        $pdo->prepare("
            INSERT INTO teacher_session_clock_history
                (class_session_id, session_date, teacher_id, action, source,
                 old_check_in, new_check_in, old_check_out, new_check_out,
                 old_status, new_status, old_covered_by, new_covered_by,
                 branch_id, latitude, longitude, accuracy_m, distance_m, note,
                 changed_by, changed_role, ip_address, user_agent)
            VALUES
                (:s, :d, :t, :action, :source,
                 :oci, :nci, :oco, :nco,
                 :ost, :nst, :ocb, :ncb,
                 :branch, :lat, :lng, :acc, :dist, :note,
                 :by, :role, :ip, :ua)
        ")->execute([
            's' => $classSessionId, 'd' => $date, 't' => $teacherId,
            'action' => strtoupper((string)($meta['action'] ?? 'SAVE')),
            'source' => $meta['source'] ?? null,
            'oci' => $old['check_in'] ?? null,   'nci' => $new['check_in'] ?? null,
            'oco' => $old['check_out'] ?? null,  'nco' => $new['check_out'] ?? null,
            'ost' => $old['status'] ?? null,     'nst' => $new['status'] ?? null,
            'ocb' => $old['covered_by'] ?? null, 'ncb' => $new['covered_by'] ?? null,
            'branch' => $meta['branch_id'] ?? null,
            'lat'  => $meta['latitude'] ?? null,
            'lng'  => $meta['longitude'] ?? null,
            'acc'  => isset($meta['accuracy_m']) ? (int)round((float)$meta['accuracy_m']) : null,
            'dist' => isset($meta['distance_m']) ? (int)round((float)$meta['distance_m']) : null,
            'note' => mb_substr((string)($meta['note'] ?? ''), 0, 255),
            'by'   => $_SESSION['user_id'] ?? null,
            'role' => $_SESSION['role'] ?? null,
            'ip'   => function_exists('client_ip') ? client_ip() : ($_SERVER['REMOTE_ADDR'] ?? ''),
            'ua'   => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);
    } catch (Throwable $e) {
        error_log('teacher_clock_history_add failed: ' . $e->getMessage());
    }
}

/** Great-circle distance in metres between two lat/lng points (haversine). */
function geo_distance_m(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/** "85 m" / "1.2 km". */
function fmt_distance_m(float $m): string
{
    return $m < 1000 ? (int)round($m) . ' m' : number_format($m / 1000, 1) . ' km';
}

/** A reading worse than this (metres) is refused as too imprecise to judge. */
function teacher_clock_max_accuracy_m(): int
{
    return 150;
}

/** Human label for a clock source, for tags in the portal. */
function teacher_clock_source_label(?string $source): string
{
    return [
        'LOCATION'   => 'Location checked',
        'ONLINE'     => 'Online class',
        'UNVERIFIED' => 'Branch location not set',
        'MANUAL'     => 'Typed in',
        'ADMIN'      => 'Entered by office',
        'NO_CHECK'   => 'Location check off',
    ][(string)$source] ?? '';
}

/** Adds optional arrived/left times to attendance marks. Idempotent. */
function ensure_attendance_time_columns(PDO $pdo): void
{
    $existing = $pdo->query("
        SELECT LOWER(COLUMN_NAME) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
    ")->fetchAll(PDO::FETCH_COLUMN);
    $clauses = [];
    if (!in_array('arrived_time', $existing, true)) {
        $clauses[] = "ADD COLUMN arrived_time TIME NULL";
    }
    if (!in_array('left_time', $existing, true)) {
        $clauses[] = "ADD COLUMN left_time TIME NULL";
    }
    if ($clauses) {
        $pdo->exec("ALTER TABLE attendance " . implode(', ', $clauses));
    }
}

/* =========================
   Small utilities
========================= */

/** teachers.id for a user, or null. */
function teacher_id_for_user(PDO $pdo, int $userId): ?int
{
    $stmt = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :u LIMIT 1");
    $stmt->execute(['u' => $userId]);
    $id = $stmt->fetchColumn();
    return $id ? (int)$id : null;
}

/** Branch ids a teacher is assigned to. */
function teacher_branch_ids(PDO $pdo, int $teacherId): array
{
    $stmt = $pdo->prepare("SELECT branch_id FROM teacher_branches WHERE teacher_id = :t");
    $stmt->execute(['t' => $teacherId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** "8:00 pm" from "20:00:00" / "20:00" / a DATETIME. */
function fmt_time12(?string $t): string
{
    if ($t === null || $t === '') {
        return '—';
    }
    $ts = strtotime(strlen($t) <= 8 ? '2000-01-01 ' . $t : $t);
    return $ts ? strtolower(date('g:i a', $ts)) : '—';
}

/** Minutes between two DATETIME/TIME strings (0 if either is missing or order is wrong). */
function minutes_between(?string $from, ?string $to): int
{
    if (!$from || !$to) {
        return 0;
    }
    $a = strtotime(strlen($from) <= 8 ? '2000-01-01 ' . $from : $from);
    $b = strtotime(strlen($to) <= 8 ? '2000-01-01 ' . $to : $to);
    return ($a && $b && $b > $a) ? (int)round(($b - $a) / 60) : 0;
}

/** "2.1 h" style. */
function fmt_hours(int $minutes): string
{
    return rtrim(rtrim(number_format($minutes / 60, 1), '0'), '.') . ' h';
}

/* =========================
   Occurrences
========================= */

/**
 * Every scheduled occurrence (one weekly session on one date) between $start and
 * $end, for active classes/sessions, honouring each class's start/end dates and
 * skipping dates marked "not held". Optional $branchIds limits the branches
 * (null = all). Each row carries the effective teachers (explicit claims or
 * assignments — class_session_teacher_assignments, several when co-teaching;
 * for an online class with none, its owner) and the class's usual teacher.
 *
 * Returns rows sorted by date then start time:
 *   class_session_id, date, day_of_week, start_time, end_time, class_id,
 *   class_name, class_code, branch_id, branch_name, is_online, meeting_link,
 *   capacity, usual_teacher_id, usual_teacher_name,
 *   teachers (list of teacher_id + full_name), teacher_ids (int[]),
 *   teacher_id (first teacher or null), teacher_name ("Amy and Ben" or null),
 *   teacher_limit, teacher_room (co-teacher places still free)
 */
function teaching_occurrences(PDO $pdo, string $start, string $end, ?array $branchIds = null): array
{
    ensure_class_session_teacher_assignments_table($pdo);
    ensure_class_session_cancellations_table($pdo);
    ensure_online_class_columns($pdo);

    $params = [];
    $branchSql = '';
    if ($branchIds !== null) {
        if (!$branchIds) {
            return [];
        }
        $ph = [];
        foreach (array_values($branchIds) as $i => $b) {
            $ph[] = ':b' . $i;
            $params['b' . $i] = (int)$b;
        }
        $branchSql = ' AND c.branch_id IN (' . implode(',', $ph) . ')';
    }

    $stmt = $pdo->prepare("
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_name, c.class_code, c.branch_id, b.branch_name,
               COALESCE(c.is_online, 0) AS is_online, c.meeting_link, c.capacity,
               c.start_date, c.end_date, c.teacher_id AS usual_teacher_id,
               ut.full_name AS usual_teacher_name
        FROM class_sessions cs
        INNER JOIN classes c  ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t  ON c.teacher_id = t.id
        LEFT JOIN users ut    ON t.user_id = ut.id
        WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' $branchSql
    ");
    $stmt->execute($params);
    $sessions = $stmt->fetchAll();
    if (!$sessions) {
        return [];
    }

    $cancel = [];
    $cStmt = $pdo->prepare("SELECT class_session_id, session_date FROM class_session_cancellations WHERE session_date BETWEEN :s AND :e");
    $cStmt->execute(['s' => $start, 'e' => $end]);
    foreach ($cStmt->fetchAll() as $r) {
        $cancel[$r['class_session_id'] . '|' . $r['session_date']] = true;
    }

    $byDow = [];
    foreach ($sessions as $s) {
        $byDow[$s['day_of_week']][] = $s;
    }

    $out = [];
    $cursor = new DateTime($start);
    $stop = new DateTime($end);
    while ($cursor <= $stop) {
        $date = $cursor->format('Y-m-d');
        $dow = strtoupper($cursor->format('l'));
        foreach ($byDow[$dow] ?? [] as $s) {
            if (!empty($s['start_date']) && $date < $s['start_date']) {
                continue;
            }
            if (!empty($s['end_date']) && $date > $s['end_date']) {
                continue;
            }
            if (isset($cancel[$s['class_session_id'] . '|' . $date])) {
                continue;
            }
            $row = $s;
            $row['date'] = $date;
            $out[] = $row;
        }
        $cursor->modify('+1 day');
    }

    $ids = array_values(array_unique(array_map(fn($r) => (int)$r['class_session_id'], $out)));
    $who = get_session_teachers_for_range($pdo, $ids, $start, $end);
    $maxTeachers = max_teachers_per_class($pdo);
    foreach ($out as &$r) {
        $k = $r['class_session_id'] . '|' . $r['date'];
        $list = array_map(fn($t) => ['teacher_id' => (int)$t['teacher_id'], 'full_name' => $t['full_name']], $who[$k] ?? []);
        // An online class is run by the teacher who created it — nobody "signs
        // up" for their own online class, so with no explicit assignment for the
        // date it falls to the owner. (In-person classes stay open until claimed.)
        if (!$list && (int)$r['is_online'] === 1 && !empty($r['usual_teacher_id'])) {
            $list = [['teacher_id' => (int)$r['usual_teacher_id'], 'full_name' => $r['usual_teacher_name']]];
        }
        $r['teachers']      = $list;
        $r['teacher_ids']   = array_map(fn($t) => $t['teacher_id'], $list);
        $r['teacher_id']    = $list ? $list[0]['teacher_id'] : null;   // first teacher; null = nobody yet
        $r['teacher_name']  = $list ? session_teacher_names($list) : null;
        $r['teacher_limit'] = (int)$r['is_online'] === 1 ? 1 : $maxTeachers;
        $r['teacher_room']  = max(0, $r['teacher_limit'] - count($list)); // co-teacher places left
    }
    unset($r);

    usort($out, fn($a, $b) => strcmp($a['date'] . $a['start_time'], $b['date'] . $b['start_time']));
    return $out;
}

/**
 * Booked-student counts for occurrences, using the register's per-date rule
 * (see get_session_date_student_counts()). Keyed "class_session_id|date".
 */
function occurrence_student_counts(PDO $pdo, array $occurrences): array
{
    if (!$occurrences) {
        return [];
    }
    $list = array_map(fn($o) => [
        'class_session_id' => (int)$o['class_session_id'],
        'class_id'         => (int)$o['class_id'],
        'date'             => $o['date'],
    ], $occurrences);
    return get_session_date_student_counts($pdo, $list);
}

/* =========================
   Teacher clock (own attendance)
========================= */

function teacher_clock_get(PDO $pdo, int $classSessionId, string $date, int $teacherId): ?array
{
    ensure_teacher_clock_table($pdo);
    $stmt = $pdo->prepare("
        SELECT * FROM teacher_session_clock
        WHERE class_session_id = :s AND session_date = :d AND teacher_id = :t LIMIT 1
    ");
    $stmt->execute(['s' => $classSessionId, 'd' => $date, 't' => $teacherId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Clock rows keyed "class_session_id|date" for one teacher in a date range.
 */
function teacher_clock_map(PDO $pdo, int $teacherId, string $start, string $end): array
{
    ensure_teacher_clock_table($pdo);
    $stmt = $pdo->prepare("
        SELECT * FROM teacher_session_clock
        WHERE teacher_id = :t AND session_date BETWEEN :s AND :e
    ");
    $stmt->execute(['t' => $teacherId, 's' => $start, 'e' => $end]);
    $map = [];
    foreach ($stmt->fetchAll() as $r) {
        $map[$r['class_session_id'] . '|' . $r['session_date']] = $r;
    }
    return $map;
}

/**
 * Upserts a teacher's clock row. $fields may hold check_in / check_out
 * (DATETIME strings or null), status, covered_by, note. $editedLate flags a
 * change made after the class day, so the office can see it was corrected.
 *
 * Every save is also written to teacher_session_clock_history. $meta describes
 * the change for that log (see teacher_clock_history_add()); its `source` is
 * stamped on whichever of check_in / check_out this save changed. Without a
 * source, the change is ADMIN when an admin made it and MANUAL otherwise.
 */
function teacher_clock_save(PDO $pdo, int $classSessionId, string $date, int $teacherId, array $fields, bool $editedLate = false, array $meta = []): void
{
    ensure_teacher_clock_table($pdo);
    $current = teacher_clock_get($pdo, $classSessionId, $date, $teacherId) ?? [];
    $source = $meta['source'] ?? (is_admin_role() ? 'ADMIN' : 'MANUAL');
    $row = [
        'check_in'   => array_key_exists('check_in', $fields) ? $fields['check_in'] : ($current['check_in'] ?? null),
        'check_out'  => array_key_exists('check_out', $fields) ? $fields['check_out'] : ($current['check_out'] ?? null),
        'status'     => $fields['status'] ?? ($current['status'] ?? 'TAUGHT'),
        'covered_by' => array_key_exists('covered_by', $fields) ? $fields['covered_by'] : ($current['covered_by'] ?? null),
        'note'       => $fields['note'] ?? ($current['note'] ?? ''),
        'edited'     => ($editedLate || !empty($current['edited_late'])) ? 1 : 0,
    ];

    // A time keeps its source until the time itself changes; a cleared time
    // has no source.
    $sourceFor = static function (string $col) use ($row, $current, $source) {
        if ($row[$col] === null) {
            return null;
        }
        return ($row[$col] === ($current[$col] ?? null)) ? ($current[$col . '_source'] ?? null) : $source;
    };
    $row['check_in_source']  = $sourceFor('check_in');
    $row['check_out_source'] = $sourceFor('check_out');

    $pdo->prepare("
        INSERT INTO teacher_session_clock
            (class_session_id, session_date, teacher_id, check_in, check_out, status, covered_by, edited_late, note, updated_by,
             check_in_source, check_out_source)
        VALUES (:s, :d, :t, :ci, :co, :st, :cb, :ed, :note, :ub, :cis, :cos)
        ON DUPLICATE KEY UPDATE check_in = VALUES(check_in), check_out = VALUES(check_out),
            status = VALUES(status), covered_by = VALUES(covered_by), edited_late = VALUES(edited_late),
            note = VALUES(note), updated_by = VALUES(updated_by),
            check_in_source = VALUES(check_in_source), check_out_source = VALUES(check_out_source)
    ")->execute([
        's' => $classSessionId, 'd' => $date, 't' => $teacherId,
        'ci' => $row['check_in'], 'co' => $row['check_out'], 'st' => $row['status'],
        'cb' => $row['covered_by'], 'ed' => $row['edited'], 'note' => $row['note'],
        'ub' => $_SESSION['user_id'] ?? null,
        'cis' => $row['check_in_source'], 'cos' => $row['check_out_source'],
    ]);

    teacher_clock_history_add($pdo, $classSessionId, $date, $teacherId, $current, $row, $meta + ['source' => $source]);
}

/** Minutes recorded on a clock row (TAUGHT with both times), else 0. */
function teacher_clock_minutes(?array $clock): int
{
    if (!$clock || ($clock['status'] ?? 'TAUGHT') !== 'TAUGHT') {
        return 0;
    }
    return minutes_between($clock['check_in'] ?? null, $clock['check_out'] ?? null);
}

/**
 * A teacher's hours log for a range: every occurrence they were assigned to or
 * clocked, with scheduled times, check in/out, minutes and a status key:
 * ok | live | missing | noclock | late | edited | covered | notheld | notyet.
 * Newest first. Used by "My hours", the admin Teachers page and the report.
 */
function teacher_hours_log(PDO $pdo, int $teacherId, string $start, string $end, ?array $branchIds = null): array
{
    ensure_teacher_clock_table($pdo);
    ensure_class_session_teacher_assignments_table($pdo);

    $stmt = $pdo->prepare("
        SELECT x.class_session_id, x.session_date
        FROM (
            SELECT class_session_id, session_date FROM class_session_teacher_assignments
            WHERE teacher_id = :t1 AND session_date BETWEEN :s1 AND :e1
            UNION
            SELECT class_session_id, session_date FROM teacher_session_clock
            WHERE teacher_id = :t2 AND session_date BETWEEN :s2 AND :e2
        ) x
    ");
    $stmt->execute(['t1' => $teacherId, 's1' => $start, 'e1' => $end, 't2' => $teacherId, 's2' => $start, 'e2' => $end]);
    $keys = $stmt->fetchAll();
    if (!$keys) {
        return [];
    }
    $ids = array_values(array_unique(array_map(fn($k) => (int)$k['class_session_id'], $keys)));
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $sStmt = $pdo->prepare("
        SELECT cs.id, cs.start_time, cs.end_time, c.class_name, c.class_code,
               COALESCE(c.is_online, 0) AS is_online, b.branch_name, c.branch_id
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE cs.id IN ($ph)
    ");
    $sStmt->execute($ids);
    $sess = [];
    // $branchIds (office reports): only classes at these branches. A teacher
    // who also works at other branches must not show those classes there.
    $keepBranch = $branchIds === null ? null : array_map('intval', $branchIds);
    foreach ($sStmt->fetchAll() as $r) {
        if ($keepBranch !== null && !in_array((int)$r['branch_id'], $keepBranch, true)) {
            continue;
        }
        $sess[(int)$r['id']] = $r;
    }
    $clocks = teacher_clock_map($pdo, $teacherId, $start, $end);
    $today = app_today();
    $nowTime = date('H:i:s', app_now());

    $rows = [];
    foreach ($keys as $k) {
        $sid = (int)$k['class_session_id'];
        $d = $k['session_date'];
        if (!isset($sess[$sid])) {
            continue;
        }
        $s = $sess[$sid];
        $c = $clocks[$sid . '|' . $d] ?? null;
        $mins = teacher_clock_minutes($c);
        $status = 'notyet';
        if ($c && $c['status'] === 'COVERED') {
            $status = 'covered';
        } elseif ($c && $c['status'] === 'NOT_HELD') {
            $status = 'notheld';
        } elseif ($c && $c['check_in'] && !$c['check_out']) {
            $status = ($d === $today) ? 'live' : 'missing';
        } elseif ($c && $c['check_in'] && $c['check_out']) {
            $late = minutes_between(substr($d . ' ' . $s['start_time'], 0, 19), $c['check_in']) > 10;
            $status = !empty($c['edited_late']) ? 'edited' : ($late ? 'late' : 'ok');
        } elseif ($d < $today || ($d === $today && $s['end_time'] < $nowTime)) {
            $status = 'noclock';
        }
        $rows[] = [
            'class_session_id' => $sid,
            'date'             => $d,
            'class_name'       => $s['class_name'],
            'branch_name'      => $s['branch_name'],
            'is_online'        => (int)$s['is_online'] === 1,
            'start_time'       => $s['start_time'],
            'end_time'         => $s['end_time'],
            'check_in'         => $c['check_in'] ?? null,
            'check_out'        => $c['check_out'] ?? null,
            'minutes'          => $mins,
            'status'           => $status,
            'clock'            => $c,
        ];
    }
    usort($rows, fn($a, $b) => strcmp($b['date'] . $b['start_time'], $a['date'] . $a['start_time']));
    return $rows;
}

/** Label + tag class for a teacher_hours_log status key. */
function teacher_hours_status(string $key): array
{
    return [
        'ok'      => ['Recorded', 'rd-tag rd-tag-ok'],
        'live'    => ['Teaching now', 'rd-tag rd-tag-ok'],
        'missing' => ['No check-out', 'rd-tag rd-tag-warn'],
        'noclock' => ['Not checked in', 'rd-tag rd-tag-warn'],
        'late'    => ['Late start', 'rd-tag rd-tag-warn'],
        'edited'  => ['Edited', 'rd-tag rd-tag-info'],
        'covered' => ['Covered by another teacher', 'rd-tag rd-tag-neutral'],
        'notheld' => ['Not held', 'rd-tag rd-tag-neutral'],
        'notyet'  => ['Coming up', 'rd-tag rd-tag-neutral'],
    ][$key] ?? ['—', 'rd-tag rd-tag-neutral'];
}

/* =========================
   Class session sync
========================= */

/**
 * Saves a class's weekly sessions from a form, diffing instead of
 * wipe-and-recreate: a session that is kept (same day + times) keeps its id, so
 * its attendance stays attached; a dropped session is set INACTIVE, never
 * deleted. $sessions is normalizeSessions() output. Caller owns the transaction.
 */
function sync_class_sessions(PDO $pdo, int $classId, array $sessions): void
{
    $existing = $pdo->prepare("SELECT id, day_of_week, start_time, end_time FROM class_sessions WHERE class_id = :c");
    $existing->execute(['c' => $classId]);
    $sigToId = [];
    foreach ($existing->fetchAll() as $row) {
        $sig = $row['day_of_week'] . '|' . substr($row['start_time'], 0, 5) . '|' . substr($row['end_time'], 0, 5);
        $sigToId[$sig] = $sigToId[$sig] ?? (int)$row['id'];
    }
    $reuse = $pdo->prepare("UPDATE class_sessions SET status = 'ACTIVE' WHERE id = :id");
    $insert = $pdo->prepare("
        INSERT INTO class_sessions (class_id, day_of_week, start_time, end_time, status)
        VALUES (:c, :d, :s, :e, 'ACTIVE')
    ");
    $keep = [];
    foreach ($sessions as $s) {
        $sig = $s['day_of_week'] . '|' . substr($s['start_time'], 0, 5) . '|' . substr($s['end_time'], 0, 5);
        if (isset($sigToId[$sig])) {
            $reuse->execute(['id' => $sigToId[$sig]]);
            $keep[] = $sigToId[$sig];
        } else {
            $insert->execute(['c' => $classId, 'd' => $s['day_of_week'], 's' => $s['start_time'], 'e' => $s['end_time']]);
            $sigToId[$sig] = (int)$pdo->lastInsertId();
            $keep[] = $sigToId[$sig];
        }
    }
    if ($keep) {
        $ph = implode(',', array_fill(0, count($keep), '?'));
        $pdo->prepare("UPDATE class_sessions SET status = 'INACTIVE' WHERE class_id = ? AND status = 'ACTIVE' AND id NOT IN ($ph)")
            ->execute(array_merge([$classId], $keep));
    }
}

/** First error in a set of weekly sessions, or ''. */
function class_sessions_error(array $sessions): string
{
    $days = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];
    if (!$sessions) {
        return 'Add at least one weekly session.';
    }
    foreach ($sessions as $s) {
        if (!in_array($s['day_of_week'], $days, true) || $s['start_time'] === '' || $s['end_time'] === '') {
            return 'Complete the day and times for every weekly session.';
        }
        if ($s['start_time'] >= $s['end_time']) {
            return 'Each session must end after it starts.';
        }
    }
    return '';
}

/* =========================
   Return-to after a form post
========================= */

/**
 * Where to go after a form post: the posted `return_to` when it is one of the
 * app's own admin pages (so the new student page can post to existing
 * endpoints and come back), else $default. Only relative module paths with a
 * plain query string are accepted — never an external URL.
 */
function rd_return_or(string $default): string
{
    $r = (string)($_POST['return_to'] ?? $_GET['return_to'] ?? '');
    if ($r !== '' && preg_match('#^modules/admin/[a-z0-9\-/]+\.php(\?[A-Za-z0-9_=&%\-\.]*)?$#', $r)) {
        return $r;
    }
    return $default;
}

/**
 * Teacher places on one class date, from a teaching_occurrences() row:
 * "1 of 3 teachers", so a teacher can see how many places are left. A class
 * limited to one teacher (online) reads "1 of 1 teacher" / "0 of 1 teacher".
 */
function n_teachers(array $o): string
{
    $taken = count($o['teachers'] ?? []);
    $limit = (int)($o['teacher_limit'] ?? 0);
    if ($limit <= 0) {
        return $taken . ($taken === 1 ? ' teacher' : ' teachers');
    }
    return $taken . ' of ' . $limit . ($limit === 1 ? ' teacher' : ' teachers');
}

/** "1 student" / "3 students". */
function n_students(int $n): string
{
    return $n . ($n === 1 ? ' student' : ' students');
}
