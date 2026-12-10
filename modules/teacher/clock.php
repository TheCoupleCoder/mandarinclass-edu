<?php
/**
 * AJAX endpoint: a teacher's own check-in / check-out for one class occurrence
 * (class_session_id + date). Returns JSON.
 *
 *   action=context  — what the clock-in screen needs: whether a location check
 *                     applies, and the branch's position and radius (no write)
 *   action=in   — check in now
 *   action=out  — check out now
 *   action=set  — save both times: check_in=HH:MM, check_out=HH:MM (either may be blank)
 *   action=covered  — another teacher covered this class: covered_by=<teacher id>
 *                     (the occurrence is handed over to them)
 *   action=taught   — undo "covered": back to normal (TAUGHT, times kept)
 *
 * LOCATION CHECK. When a TEACHER clocks in or out of an in-person class, the
 * request must carry latitude / longitude / accuracy from the device, and the
 * server — not the browser — checks it is within the branch's geofence_m
 * (default 150 m). Too far away is refused and logged as IN_DENIED /
 * OUT_DENIED in teacher_session_clock_history. The time is always the
 * server's clock; a teacher cannot choose it here. Online classes skip the
 * check. A branch with no coordinates yet is allowed through but marked
 * UNVERIFIED, so the office can see which clock-ins were not checked.
 *
 * TEACHER EDITS RECORD THE LOCATION. A teacher checks in once and out once per
 * class through the geofence. They may then change those times (action=set)
 * from anywhere, but only with the device location attached: it is saved with
 * the change (tagged MANUAL, with distance from the branch) for the office.
 * They cannot re-stamp a check in / out, or hand a class they have checked in
 * to over to another teacher. Admin corrections (action=set) need no location
 * and are marked ADMIN. Every change is in the history.
 *
 * Teachers act on their own record; an admin may pass teacher_id to correct a
 * teacher's record. A teacher checking in to an occurrence nobody holds yet is
 * signed up for it (same as marking attendance does); one held by another
 * teacher is refused. Corrections made after the class day are flagged
 * edited_late so the office can see them.
 */
require_once __DIR__ . '/../../includes/auth.php';
require_login();
header('Content-Type: application/json');

function clock_fail(int $code, string $msg, array $extra = []): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg] + $extra);
    exit;
}

$isTeacher = current_user_role() === ROLE_TEACHER;
if (!$isTeacher && !is_admin_role()) {
    clock_fail(403, 'You do not have access to teaching records.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    clock_fail(405, 'Method not allowed.');
}
enforce_csrf_protection();
if (!$isTeacher) {
    require_permission('create', 'module_attendance');
    // New permission rules (once Attendance is switched over): office staff
    // changing a teacher's times need "Edit other teachers' check-in times".
    if (!access_tick('attendance.edit_times')) {
        clock_fail(403, 'You can\'t change teachers\' check-in times.');
    }
}

require_once __DIR__ . '/../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo); // also adds the location / history schema
ensure_class_session_teacher_assignments_table($pdo);
ensure_class_session_teacher_log_table($pdo);

$action         = $_POST['action'] ?? '';
$classSessionId = (int)($_POST['class_session_id'] ?? 0);
$date           = $_POST['date'] ?? '';
if ($classSessionId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
    clock_fail(422, 'Invalid request.');
}

$sStmt = $pdo->prepare("
    SELECT cs.id, cs.day_of_week, cs.start_time, cs.end_time, c.branch_id, c.class_name, c.is_online,
           c.start_date, c.end_date,
           b.branch_name, b.latitude, b.longitude, b.geofence_m, COALESCE(b.location_check, 1) AS location_check
    FROM class_sessions cs INNER JOIN classes c ON cs.class_id = c.id
    LEFT JOIN branches b ON b.id = c.branch_id
    WHERE cs.id = :s LIMIT 1
");
$sStmt->execute(['s' => $classSessionId]);
$session = $sStmt->fetch();
if (!$session) {
    clock_fail(404, 'Class not found.');
}
require_branch_access($session['branch_id']);

if ($isTeacher) {
    $teacherId = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
    if (!$teacherId) {
        clock_fail(403, 'Teacher profile not found.');
    }
    if (!teacher_can_teach_branch($pdo, $teacherId, (int)$session['branch_id'])) {
        clock_fail(403, 'You are not assigned to this class\'s branch.');
    }
} else {
    $teacherId = (int)($_POST['teacher_id'] ?? 0);
    $holders = get_session_teachers($pdo, $classSessionId, $date);
    if ($teacherId <= 0 && count($holders) === 1) {
        $teacherId = (int)$holders[0]['teacher_id'];
    }
    if ($teacherId <= 0) {
        clock_fail(422, 'Choose who taught this class first.');
    }
}

$isOnline     = !empty($session['is_online']);
$branchHasGeo = $session['latitude'] !== null && $session['longitude'] !== null;
$radius       = max(20, (int)($session['geofence_m'] ?? 150));
$locCheckOn   = (int)$session['location_check'] === 1; // Branch → "Check teachers' location"
$needsGeo     = $isTeacher && !$isOnline && $locCheckOn; // applies to action in / out
$needsGeoEdit = $isTeacher && ($isOnline || $locCheckOn); // a teacher's time edit records where they were

if ($action === 'context') {
    // For the check-out sheet: when they checked in, and how long so far.
    $ctxClock = teacher_clock_get($pdo, $classSessionId, $date, $teacherId);
    $ctxIn    = $ctxClock['check_in'] ?? null;
    echo json_encode([
        'checked_in_at'  => $ctxIn ? fmt_time12($ctxIn) : '',
        'minutes_so_far' => $ctxIn && empty($ctxClock['check_out']) ? max(0, minutes_between($ctxIn, date('Y-m-d H:i:s', app_now()))) : 0,
        'ok'             => true,
        'needs_location' => $needsGeo,
        'needs_location_edit' => $needsGeoEdit,
        'branch'         => [
            'name'    => (string)($session['branch_name'] ?? ''),
            'lat'     => $branchHasGeo ? (float)$session['latitude'] : null,
            'lng'     => $branchHasGeo ? (float)$session['longitude'] : null,
            'radius'  => $radius,
            'has_geo' => $branchHasGeo,
        ],
        'max_accuracy'   => teacher_clock_max_accuracy_m(),
        'class_name'     => (string)$session['class_name'],
    ]);
    exit;
}

$today = app_today();
if ($date > $today && in_array($action, ['in', 'out', 'set'], true)) {
    clock_fail(409, 'You can\'t record times for a class that hasn\'t happened yet.');
}
if ($isTeacher && $date !== $today && in_array($action, ['in', 'out'], true)) {
    clock_fail(409, 'Check in and out on the day of the class. To correct an earlier day, use Fix / Edit times.');
}
$editedLate = $date < $today;

// Who holds the occurrence? Co-teaching: up to session_teacher_limit()
// teachers. A teacher may record a class they are down for, or one that still
// has a free place (checking in then adds them).
$holders  = get_session_teachers($pdo, $classSessionId, $date);
$limit    = session_teacher_limit($pdo, $classSessionId);
$isHolder = session_has_teacher($holders, $teacherId);
$hasRoom  = count($holders) < $limit;
$fullMsg  = $limit === 1
    ? session_teacher_names($holders) . ' is teaching this class.'
    : 'This class already has ' . $limit . ' teachers (' . session_teacher_names($holders) . ').';
if ($isTeacher && !$isHolder && !$hasRoom && $action !== 'taught') {
    clock_fail(409, $fullMsg);
}
// Only the teacher who is down for a class date can hand it to someone else
// (the office uses Assign teachers for anything more).
if ($isTeacher && $action === 'covered' && !$isHolder) {
    clock_fail(403, 'You can only hand over a class you are down to teach.');
}
// Signing up by checking in or by saving times needs a date the class really
// runs on: its weekday, inside the class's dates, and not cancelled.
if ($isTeacher && !$isHolder && in_array($action, ['in', 'set'], true)) {
    $runs = strtoupper(date('l', strtotime($date))) === strtoupper((string)$session['day_of_week'])
        && (empty($session['start_date']) || $date >= $session['start_date'])
        && (empty($session['end_date']) || $date <= $session['end_date']);
    if ($runs) {
        $cx = $pdo->prepare("SELECT 1 FROM class_session_cancellations WHERE class_session_id = :s AND session_date = :d LIMIT 1");
        $cx->execute(['s' => $classSessionId, 'd' => $date]);
        $runs = !$cx->fetchColumn();
    }
    if (!$runs) {
        clock_fail(409, 'This class does not run on that date.');
    }
}

$current = teacher_clock_get($pdo, $classSessionId, $date, $teacherId);
$meta    = ['action' => $action, 'branch_id' => (int)$session['branch_id']];

/* ------------------------------------------- teacher edits: location recorded -- */
// Check in / out happen once each, through the geofence. To change a time
// afterwards a teacher uses action=set, which is allowed from anywhere but
// must carry the device's location: the coordinates (and distance from the
// branch) are saved with the change in the history, tagged MANUAL.
if ($isTeacher) {
    if ($action === 'in' && $current && $current['check_in']) {
        clock_fail(409, 'You already checked in at ' . fmt_time12($current['check_in']) . '. To change it, use Edit times.', ['code' => 'ALREADY_IN']);
    }
    if ($action === 'out' && $current && $current['check_out']) {
        clock_fail(409, 'You already checked out at ' . fmt_time12($current['check_out']) . '. To change it, use Edit times.', ['code' => 'ALREADY_OUT']);
    }
    if ($action === 'covered' && $current && ($current['check_in'] || $current['check_out'])) {
        clock_fail(409, 'You have already checked in to this class, so it can\'t be handed to another teacher from here. Ask the office.', ['code' => 'ALREADY_IN']);
    }
    if ($action === 'set' && !$needsGeoEdit) {
        $meta += ['source' => 'MANUAL', 'note' => 'Edited by teacher (location check off for this branch)'];
    } elseif ($action === 'set') {
        $lat = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $acc = filter_var($_POST['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            clock_fail(422, 'We need your location to save a time change. Allow location access for this site and try again.', ['code' => 'NO_LOCATION']);
        }
        $meta += [
            'source'     => 'MANUAL',
            'latitude'   => $lat,
            'longitude'  => $lng,
            'accuracy_m' => ($acc === false || $acc < 0) ? null : $acc,
            'note'       => 'Edited by teacher',
        ];
        if ($branchHasGeo) {
            $meta['distance_m'] = geo_distance_m($lat, $lng, (float)$session['latitude'], (float)$session['longitude']);
        }
    }
}

/* ------------------------------------------------- location check -------- */

if (in_array($action, ['in', 'out'], true) && $isTeacher) {
    if ($action === 'out' && (!$current || !$current['check_in'])) {
        clock_fail(409, 'Check in first.');
    }

    if ($isOnline) {
        $meta['source'] = 'ONLINE';
    } elseif (!$needsGeo) {
        $meta['source'] = 'NO_CHECK';
        $meta['note']   = 'Location check off for this branch';
    } else {
        $lat = filter_var($_POST['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($_POST['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $acc = filter_var($_POST['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            clock_fail(422, 'We need your location to check ' . $action . '. Allow location access for this site and try again.', ['code' => 'NO_LOCATION']);
        }
        $acc = ($acc === false || $acc < 0) ? null : $acc;

        $meta += ['latitude' => $lat, 'longitude' => $lng, 'accuracy_m' => $acc];

        if ($acc === null || $acc > teacher_clock_max_accuracy_m()) {
            clock_fail(422, 'Your location reading is not precise enough'
                . ($acc !== null ? ' (±' . (int)round($acc) . ' m)' : '')
                . '. Turn on precise location / GPS, step near a window, and try again.', ['code' => 'IMPRECISE']);
        }

        if ($branchHasGeo) {
            $dist = geo_distance_m($lat, $lng, (float)$session['latitude'], (float)$session['longitude']);
            $meta['distance_m'] = $dist;
            if ($dist > $radius) {
                teacher_clock_history_add($pdo, $classSessionId, $date, $teacherId, $current ?? [], $current ?? [],
                    ['action' => strtoupper($action) . '_DENIED', 'source' => 'LOCATION', 'note' => 'Outside ' . $radius . ' m geofence'] + $meta);
                clock_fail(403, 'You are ' . fmt_distance_m($dist) . ' from ' . $session['branch_name']
                    . '. You need to be within ' . $radius . ' m of the branch to check ' . $action . '.',
                    ['code' => 'TOO_FAR', 'distance_m' => (int)round($dist)]);
            }
            $meta['source'] = 'LOCATION';
        } else {
            $meta['source'] = 'UNVERIFIED';
            $meta['note']   = 'Branch has no coordinates set';
        }
    }
}

// Only after the location check passes may checking in sign them up.
if ($isTeacher && !$isHolder && in_array($action, ['in', 'set'], true)) {
    add_session_teacher($pdo, $classSessionId, $date, $teacherId);
    $isHolder = true;
}

$toDateTime = static function (string $hhmm) use ($date): ?string {
    $hhmm = trim($hhmm);
    if ($hhmm === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $hhmm)) {
        clock_fail(422, 'Use a time like 19:55.');
    }
    return $date . ' ' . $hhmm . ':00';
};

$nowHm = date('H:i', app_now());
$message = 'Saved.';

// A teacher's clock in/out is always the server's time; only the office may
// pass ?time= to record a different one.
$stampAt = static function () use ($isTeacher, $toDateTime, $nowHm): ?string {
    return $toDateTime($isTeacher ? $nowHm : ($_POST['time'] ?? $nowHm));
};

switch ($action) {
    case 'in':
        $at = $stampAt();
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_in' => $at, 'status' => 'TAUGHT', 'covered_by' => null], $editedLate, $meta);
        $message = 'Checked in at ' . fmt_time12($at) . ' for ' . $session['class_name'] . '.';
        break;

    case 'out':
        if (!$current || !$current['check_in']) {
            clock_fail(409, 'Check in first.');
        }
        $at = $stampAt();
        if ($at <= $current['check_in']) {
            clock_fail(422, 'Check-out must be after check-in.');
        }
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_out' => $at], $editedLate, $meta);
        $mins = minutes_between($current['check_in'], $at);
        $message = 'Checked out at ' . fmt_time12($at) . '. ' . fmt_hours($mins) . ' recorded for ' . $session['class_name'] . '.';
        break;

    case 'set':
        $in  = $toDateTime($_POST['check_in'] ?? '');
        $out = $toDateTime($_POST['check_out'] ?? '');
        if ($in && $out && $out <= $in) {
            clock_fail(422, 'Check-out must be after check-in.');
        }
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['check_in' => $in, 'check_out' => $out, 'status' => 'TAUGHT', 'covered_by' => null], $editedLate, $meta);
        $message = ($in && $out) ? fmt_hours(minutes_between($in, $out)) . ' recorded.' : 'Times saved.';
        if ($editedLate) {
            $message .= ' Marked "Edited" for the office.';
        }
        if ($needsGeoEdit) {
            $message .= ' Your location was saved with the change.';
        }
        break;

    case 'covered':
        $coverId = (int)($_POST['covered_by'] ?? 0);
        if ($coverId <= 0 || $coverId === $teacherId) {
            clock_fail(422, 'Choose the teacher who covered.');
        }
        if (!teacher_can_teach_branch($pdo, $coverId, (int)$session['branch_id'])) {
            clock_fail(422, 'That teacher is not assigned to this branch.');
        }
        // Only this teacher hands over; co-teachers stay on the class.
        if (!session_has_teacher($holders, $coverId) && count($holders) - ($isHolder ? 1 : 0) >= $limit) {
            clock_fail(409, $fullMsg);
        }
        replace_session_teacher($pdo, $classSessionId, $date, $teacherId, $coverId);
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['status' => 'COVERED', 'covered_by' => $coverId, 'check_in' => null, 'check_out' => null], $editedLate, $meta);
        $n = $pdo->prepare("SELECT u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :t");
        $n->execute(['t' => $coverId]);
        $coverName = $n->fetchColumn() ?: '';
        $message = 'Saved — ' . ($coverName ?: 'the other teacher') . ' is now down as teaching this class instead.';
        break;

    case 'taught':
        if (!$isHolder) {
            if (!$hasRoom) {
                clock_fail(409, $fullMsg . ' Remove one first.');
            }
            add_session_teacher($pdo, $classSessionId, $date, $teacherId);
        }
        teacher_clock_save($pdo, $classSessionId, $date, $teacherId, ['status' => 'TAUGHT', 'covered_by' => null], $editedLate, $meta);
        $message = 'Back to: you taught this class.';
        break;

    default:
        clock_fail(422, 'Unknown action.');
}

$after = teacher_clock_get($pdo, $classSessionId, $date, $teacherId);

// Activity log: who, which class and date, and the before → after times.
$teacherNameOf = static function (?int $id) use ($pdo): string {
    if (!$id) {
        return '';
    }
    $q = $pdo->prepare("SELECT u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :t");
    $q->execute(['t' => $id]);
    return (string)($q->fetchColumn() ?: ('Teacher #' . $id));
};
$clockTime = static fn($v) => fmt_time12((string)$v);
$auditChanges = audit_changes($current ?? [], $after ?? [], [
    'check_in'  => ['Check-in', $clockTime],
    'check_out' => ['Check-out', $clockTime],
    'status'    => ['Status', 'audit_words'],
]);
if ((int)($current['covered_by'] ?? 0) !== (int)($after['covered_by'] ?? 0)) {
    $auditChanges[] = ['Covered by',
        $teacherNameOf((int)($current['covered_by'] ?? 0)) ?: '—',
        ($action === 'covered' ? ($coverName ?? '') : $teacherNameOf((int)($after['covered_by'] ?? 0))) ?: '—'];
}
$classDay  = $session['class_name'] . ', ' . date('D j M Y', strtotime($date));
$auditText = [
    'in'      => 'Checked in at ' . fmt_time12($after['check_in'] ?? null) . ' for ' . $classDay,
    'out'     => 'Checked out at ' . fmt_time12($after['check_out'] ?? null) . ' for ' . $classDay,
    'set'     => 'Changed the check-in / check-out times for ' . $classDay,
    'covered' => 'Recorded that ' . (($coverName ?? '') ?: 'another teacher') . ' covered ' . $classDay,
    'taught'  => 'Recorded ' . $classDay . ' as taught (no longer covered)',
][$action] ?? ucfirst($action) . ' for ' . $classDay;
if (!$isTeacher) {
    $auditText = 'For ' . $teacherNameOf($teacherId) . ': ' . lcfirst($auditText) . ' (done by the office)';
}
if ($editedLate) {
    $auditText .= ' — an edit of an earlier day';
}
if (isset($meta['distance_m'])) {
    $auditText .= ' · ' . (int)round($meta['distance_m']) . ' m from the branch';
}
audit_log('TEACHER_CLOCK', 'ATTENDANCE', $auditText, [
    'entity'  => ['teacher', $teacherId],
    'branch'  => (int)$session['branch_id'],
    'changes' => $auditChanges,
]);

echo json_encode([
    'ok'        => true,
    'message'   => $message,
    'check_in'  => $after['check_in'] ? substr($after['check_in'], 11, 5) : '',
    'check_out' => $after['check_out'] ? substr($after['check_out'], 11, 5) : '',
    'hours'     => fmt_hours(teacher_clock_minutes($after)),
]);
