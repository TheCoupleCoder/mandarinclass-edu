<?php
/**
 * One-day attendance (portal redesign) — shown at the top of
 * modules/admin/attendance/view.php for the opened occurrence ($regSelectedDate).
 *
 *   1. Teaching time — the teacher's OWN check-in / check-out for this class
 *      (teacher_session_clock), kept apart from the students: a student who
 *      arrives late or leaves early never changes the teacher's hours.
 *      "Another teacher covered" hands the class over; "Class not held" uses the
 *      existing not-held flow (cancel-session.php), so no credits are used.
 *   2. Students — one tap per status (cell-save.php, credits as before),
 *      "Mark everyone else present", optional arrived / left time + remark
 *      (detail-save.php), remove from this date only (cancel-booking.php), and
 *      the walk-in / replacement search.
 *
 * Expects view.php's scope: $pdo, $session, $classSessionId, $register,
 * $regSelectedDate, $isTeacher, $teacher, $canTakeAttendance, $classActive,
 * $occTeachers, $occTeacherLimit, $branchTeachers, $studentLevelName, $creditByStudent.
 *
 * Co-teaching: a class date may have up to $occTeacherLimit teachers. Each one
 * clocks their own time; an admin picks whose time to look at (?teacher=).
 */

ensure_attendance_time_columns($pdo);
ensure_teacher_clock_table($pdo);

$dayDate   = $regSelectedDate;
$dayTs     = strtotime($dayDate);
$todayDate = app_today();
$myTid     = $isTeacher ? (int)$teacher['id'] : 0;
$canMark   = $canTakeAttendance && $classActive;

// Times for this date (a makeup class keeps its own start/end).
$dayCol = null;
foreach ($register['dates'] as $c) {
    if ($c['date'] === $dayDate) {
        $dayCol = $c;
        break;
    }
}
$dayStart = $dayCol['start_time'] ?? $session['start_time'];
$dayEnd   = $dayCol['end_time'] ?? $session['end_time'];
$dayNotHeld = !empty($dayCol['is_cancelled']);
$dayIsMakeup = !empty($dayCol['is_replacement']);

$onlineStmt = $pdo->prepare("
    SELECT COALESCE(c.is_online, 0) AS is_online, c.meeting_link, COALESCE(b.location_check, 1) AS location_check
    FROM classes c LEFT JOIN branches b ON b.id = c.branch_id
    WHERE c.id = (SELECT class_id FROM class_sessions WHERE id = :s)
");
$onlineStmt->execute(['s' => $classSessionId]);
$classExtra = $onlineStmt->fetch() ?: ['is_online' => 0, 'meeting_link' => null, 'location_check' => 1];
$isOnlineClass = (int)$classExtra['is_online'] === 1;

// Marks for this date, read by DATE() so a DATETIME column matches either way.
$marksStmt = $pdo->prepare("
    SELECT student_id, status, remarks, arrived_time, left_time
    FROM attendance
    WHERE class_session_id = :s AND DATE(attendance_date) = :d
");
$marksStmt->execute(['s' => $classSessionId, 'd' => $dayDate]);
$dayMarks = [];
foreach ($marksStmt->fetchAll() as $m) {
    $dayMarks[(int)$m['student_id']] = $m;
}

$dayStudents = [];
foreach ($register['students'] as $st) {
    $sid = (int)$st['id'];
    $booked = !empty($register['enrolled'][$sid][$dayDate]);
    if (!$booked && !isset($dayMarks[$sid])) {
        continue;
    }
    $dayStudents[] = $st + ['booked' => $booked];
}
$markedCount = 0;
foreach ($dayStudents as $st) {
    if (isset($dayMarks[(int)$st['id']])) {
        $markedCount++;
    }
}

// Whose teaching time does this page show? A teacher sees their own; an admin
// sees the co-teacher picked with ?teacher= (default: the first one).
$occRoom = max(0, $occTeacherLimit - count($occTeachers));
if ($isTeacher) {
    $clockTid = $myTid;
} else {
    $pickTid  = (int)($_GET['teacher'] ?? 0);
    $clockTid = session_has_teacher($occTeachers, $pickTid) ? $pickTid : (int)($occTeachers[0]['teacher_id'] ?? 0);
}
$clock      = $clockTid > 0 ? teacher_clock_get($pdo, $classSessionId, $dayDate, $clockTid) : null;
$clockState = $clock['status'] ?? 'TAUGHT';
$amHolder   = $isTeacher && session_has_teacher($occTeachers, $myTid);
$coTeachers = array_values(array_filter($occTeachers, fn($t) => (int)$t['teacher_id'] !== $myTid));
$heldByOther = $isTeacher && !$amHolder && $occTeachers;
if ($dayNotHeld) {
    $clockState = 'NOT_HELD';
}
$clockMins = teacher_clock_minutes($clock);
$lateStart = $clock && $clock['check_in'] && minutes_between($dayDate . ' ' . $dayStart, $clock['check_in']) > 10;
$isFuture  = $dayDate > $todayDate;

// Teacher's other classes today, as quick switch pills.
$pills = [];
if ($isTeacher) {
    $pStmt = $pdo->prepare("
        SELECT csta.class_session_id, cs.start_time, c.class_name
        FROM class_session_teacher_assignments csta
        JOIN class_sessions cs ON cs.id = csta.class_session_id
        JOIN classes c ON c.id = cs.class_id
        WHERE csta.teacher_id = :t AND csta.session_date = :d
        ORDER BY cs.start_time
    ");
    $pStmt->execute(['t' => $myTid, 'd' => $dayDate]);
    $pills = $pStmt->fetchAll();
} else {
    $pills = array_map(fn($o) => ['class_session_id' => $o['class_session_id'], 'start_time' => $o['start_time'], 'class_name' => $o['class_name']],
        teaching_occurrences($pdo, $dayDate, $dayDate, [(int)$session['branch_id']]));
}

$statusLabels = ['PRESENT' => 'Present', 'LATE' => 'Late', 'ABSENT' => 'Absent', 'MC' => 'MC', 'HOLIDAY' => 'Holiday'];
$dayUrl = static fn(int $sid, string $d): string => BASE_URL . '/modules/admin/attendance/view.php?class_session_id=' . $sid . '&date=' . urlencode($d);
?>
<div class="rd-stack" id="day-attendance" style="margin-bottom:22px;">
    <div class="rd-row rd-between" style="align-items:flex-end;">
        <div class="rd-pills" role="group" aria-label="<?php echo $isTeacher ? 'Your classes on this day' : 'Classes at this branch on this day'; ?>">
            <?php foreach ($pills as $p): ?>
                <a class="rd-pill <?php echo (int)$p['class_session_id'] === $classSessionId ? 'is-on' : ''; ?>"
                   href="<?php echo e($dayUrl((int)$p['class_session_id'], $dayDate)); ?>"><?php echo e($p['class_name']); ?> <span class="rd-pill-sub">· <?php echo e(fmt_time12($p['start_time'])); ?></span></a>
            <?php endforeach; ?>
        </div>
        <div class="rd-field">
            <label for="dayPick">Another date</label>
            <input id="dayPick" class="rd-input" type="date" value="<?php echo e($dayDate); ?>" style="width:auto;"
                   onchange="if(this.value){window.location.href='<?php echo e(BASE_URL . '/modules/admin/attendance/view.php?class_session_id=' . $classSessionId . '&date='); ?>'+this.value;}">
        </div>
    </div>

    <div class="rd-card" style="padding:18px 22px;">
        <div class="rd-title" style="font-size:20px;"><?php echo e($session['class_name']); ?>
            <?php echo $isOnlineClass ? '<span class="rd-tag rd-tag-online">Online</span>' : '<span class="rd-tag rd-tag-inperson">In-person</span>'; ?>
            <?php if ($dayIsMakeup): ?><span class="rd-tag rd-tag-info">Replacement class</span><?php endif; ?>
        </div>
        <div class="rd-muted" style="margin-top:4px;"><?php echo e(date('l, j M Y', $dayTs)); ?> · <?php echo e(fmt_time12($dayStart)); ?> – <?php echo e(fmt_time12($dayEnd)); ?> · <?php echo e($isOnlineClass ? 'Online' : $session['branch_name']); ?> · <?php echo e(n_students(count($dayStudents))); ?>
            <?php if ($isOnlineClass && !empty($classExtra['meeting_link'])): ?> · <a href="<?php echo e($classExtra['meeting_link']); ?>" target="_blank" rel="noopener">Open meeting link</a><?php endif; ?>
        </div>
    </div>

    <!-- 1. TEACHING TIME -->
    <section class="rd-card" aria-labelledby="ttT">
        <h2 class="rd-h2" id="ttT">1. <?php echo $isTeacher ? 'Your teaching time' : 'Teaching time'; ?></h2>
        <div class="rd-sub"><?php echo $isTeacher ? 'This is your own attendance, used for your hours.' : 'The teacher\'s own check-in and check-out, used for their hours.'; ?>
            It's separate from the students below: students who arrive late or leave early don't change the teacher's hours.</div>

        <?php if (!$isTeacher): ?>
            <div class="rd-row" style="margin-top:14px;align-items:center;gap:8px;">
                <span class="rd-label" style="margin:0;">Teachers <span class="rd-muted rd-small">(<?php echo count($occTeachers); ?> of <?php echo (int)$occTeacherLimit; ?>)</span></span>
                <?php if (!$occTeachers): ?><span class="rd-tag rd-tag-warn">No teacher yet</span><?php endif; ?>
                <?php foreach ($occTeachers as $ot): ?>
                    <span class="rd-tag rd-tag-neutral" style="gap:6px;"><?php echo e($ot['full_name']); ?>
                        <?php if ($canMark): ?><button type="button" class="rd-link rd-link-red js-trem" data-teacher="<?php echo (int)$ot['teacher_id']; ?>" data-name="<?php echo e($ot['full_name']); ?>" title="Remove from this date" aria-label="Remove <?php echo e($ot['full_name']); ?>">✕</button><?php endif; ?></span>
                <?php endforeach; ?>
                <?php if ($canMark && $occRoom > 0): ?>
                    <span class="rd-row" style="gap:8px;flex-wrap:nowrap;">
                        <select id="occTeacherSel" class="rd-input" style="width:auto;min-width:200px;" aria-label="Choose a teacher to add">
                            <option value=""><?php echo $occTeachers ? 'Choose another teacher…' : 'Choose teacher…'; ?></option>
                            <?php foreach ($branchTeachers as $bt): if (session_has_teacher($occTeachers, (int)$bt['id'])) continue; ?>
                                <option value="<?php echo (int)$bt['id']; ?>"><?php echo e($bt['full_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <!-- Shown once a teacher is picked; adds them. The picker then comes back for the next one while there's room. -->
                        <button type="button" id="occTeacherAdd" class="rd-btn rd-btn-primary" style="display:none;">+ Add</button>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (count($occTeachers) > 1): ?>
                <div class="rd-pills" style="margin-top:10px;" role="group" aria-label="Whose teaching time">
                    <?php foreach ($occTeachers as $ot): ?>
                        <a class="rd-pill <?php echo (int)$ot['teacher_id'] === $clockTid ? 'is-on' : ''; ?>"
                           href="<?php echo e($dayUrl($classSessionId, $dayDate) . '&teacher=' . (int)$ot['teacher_id']); ?>"><?php echo e($ot['full_name']); ?><span class="rd-pill-sub">· time</span></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        <?php elseif ($heldByOther && $clockState !== 'COVERED'): ?>
            <div class="rd-notice" style="margin-top:14px;">
                <?php if ($occRoom > 0): ?>
                    <?php echo e(session_teacher_names($occTeachers)); ?> <?php echo count($occTeachers) === 1 ? 'is' : 'are'; ?> teaching this class. Check in to co-teach with them (<?php echo (int)$occRoom; ?> place<?php echo $occRoom === 1 ? '' : 's'; ?> left).
                <?php else: ?>
                    This class already has <?php echo (int)$occTeacherLimit; ?> teacher<?php echo $occTeacherLimit === 1 ? '' : 's'; ?>: <?php echo e(session_teacher_names($occTeachers)); ?>. You can still mark students.
                <?php endif; ?>
            </div>
        <?php elseif ($amHolder && $coTeachers): ?>
            <div class="rd-muted" style="margin-top:14px;">Co-teaching with <?php echo e(session_teacher_names($coTeachers)); ?>. Each teacher checks in and out for their own hours.</div>
        <?php endif; ?>

        <?php if ($dayNotHeld): ?>
            <div class="rd-panel" style="margin-top:14px;display:block;">
                <strong>Class not held</strong> — <?php echo e(session_cancellation_label((string)$dayCol['cancel_reason'])); ?>.
                No hours are recorded and no student credits are used. A replacement class can be scheduled under
                <a href="#all-dates" onclick="document.getElementById('all-dates').open=true;">Classes not held</a>.
            </div>
        <?php else: ?>
            <div class="rd-pills" style="margin-top:14px;" role="group" aria-label="What happened">
                <button type="button" class="rd-pill js-tmode" data-mode="TAUGHT" aria-pressed="<?php echo $clockState === 'TAUGHT' ? 'true' : 'false'; ?>"><?php echo $isTeacher ? 'I taught this class' : 'Class was taught'; ?></button>
                <?php // Once a teacher has checked in, handing the class over (which clears their times) is office-only. ?>
                <?php if (!$isTeacher || !$clock || (!$clock['check_in'] && !$clock['check_out'])): ?>
                <button type="button" class="rd-pill js-tmode" data-mode="COVERED" aria-pressed="<?php echo $clockState === 'COVERED' ? 'true' : 'false'; ?>">Another teacher covered</button>
                <?php endif; ?>
                <button type="button" class="rd-pill js-tmode" data-mode="NOT_HELD" aria-pressed="false">Class not held</button>
            </div>

            <div class="rd-panel js-tpanel" data-panel="TAUGHT" style="margin-top:14px;" <?php echo $clockState !== 'TAUGHT' ? 'hidden' : ''; ?>>
                <?php if ($clockTid <= 0): ?>
                    <div class="rd-muted">Choose the teacher above to record their times.</div>
                <?php elseif ($isFuture): ?>
                    <div class="rd-muted">This class hasn't happened yet. Check-in opens on the day.</div>
                <?php else: ?>
                    <?php
                    // Teachers check in / out on the day through the location check
                    // (rdClock); the "Now" shortcut stays for the office only.
                    $geoClock = $isTeacher && $dayDate === $todayDate;
                    $srcTag = static function (?string $src): string {
                        $label = teacher_clock_source_label($src);
                        if ($label === '') return '';
                        $cls = $src === 'LOCATION' || $src === 'ONLINE' ? 'rd-tag-ok' : ($src === 'MANUAL' || $src === 'UNVERIFIED' ? 'rd-tag-warn' : 'rd-tag-info');
                        return ' <span class="rd-tag ' . $cls . '">' . e($label) . '</span>';
                    };
                    ?>
                    <?php if ($geoClock && (!$clock || !$clock['check_in'] || !$clock['check_out'])): ?>
                        <div style="flex-basis:100%;">
                            <?php if (!$clock || !$clock['check_in']): ?>
                                <button type="button" class="rd-btn rd-btn-green js-geo-clock" data-action="in">📍 Check in</button>
                            <?php else: ?>
                                <button type="button" class="rd-btn rd-btn-green js-geo-clock" data-action="out">📍 Check out</button>
                            <?php endif; ?>
                            <?php if (!$isOnlineClass && (int)$classExtra['location_check'] === 1): ?><span class="rd-muted rd-small" style="margin-left:8px;">Checks your location at the branch first.</span><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($isTeacher): ?>
                        <!-- Teachers see their times read-only; "Edit times" opens the boxes,
                             and saving records their current location (rdClock 'set'). -->
                        <div class="rd-field">
                            <div class="rd-label">Checked in<?php echo $clock ? $srcTag($clock['check_in_source'] ?? null) : ''; ?></div>
                            <div class="rd-big js-tview"><?php echo e($clock && $clock['check_in'] ? fmt_time12($clock['check_in']) : '—'); ?></div>
                            <input id="tIn" class="rd-input js-tedit" type="time" style="width:auto;" hidden value="<?php echo e($clock && $clock['check_in'] ? substr($clock['check_in'], 11, 5) : substr($dayStart, 0, 5)); ?>" aria-label="Check-in time">
                        </div>
                        <div class="rd-field">
                            <div class="rd-label">Checked out<?php echo $clock ? $srcTag($clock['check_out_source'] ?? null) : ''; ?></div>
                            <div class="rd-big js-tview"><?php echo e($clock && $clock['check_out'] ? fmt_time12($clock['check_out']) : '—'); ?></div>
                            <input id="tOut" class="rd-input js-tedit" type="time" style="width:auto;" hidden value="<?php echo e($clock && $clock['check_out'] ? substr($clock['check_out'], 11, 5) : substr($dayEnd, 0, 5)); ?>" aria-label="Check-out time">
                        </div>
                    <?php else: ?>
                        <div class="rd-field">
                            <label for="tIn">Checked in<?php echo $clock ? $srcTag($clock['check_in_source'] ?? null) : ''; ?></label>
                            <div class="rd-row" style="gap:6px;"><input id="tIn" class="rd-input" type="time" style="width:auto;" value="<?php echo e($clock && $clock['check_in'] ? substr($clock['check_in'], 11, 5) : ''); ?>"><?php if ($dayDate === $todayDate): ?><button type="button" class="rd-btn rd-btn-ghost js-now" data-for="tIn">Now</button><?php endif; ?></div>
                        </div>
                        <div class="rd-field">
                            <label for="tOut">Checked out<?php echo $clock ? $srcTag($clock['check_out_source'] ?? null) : ''; ?></label>
                            <div class="rd-row" style="gap:6px;"><input id="tOut" class="rd-input" type="time" style="width:auto;" value="<?php echo e($clock && $clock['check_out'] ? substr($clock['check_out'], 11, 5) : ''); ?>"><?php if ($dayDate === $todayDate): ?><button type="button" class="rd-btn rd-btn-ghost js-now" data-for="tOut">Now</button><?php endif; ?></div>
                        </div>
                    <?php endif; ?>
                    <div style="flex:1 1 150px;">
                        <div class="rd-muted">Hours recorded</div>
                        <div class="rd-big js-hours"><?php echo $clockMins > 0 ? e(fmt_hours($clockMins)) : '—'; ?></div>
                    </div>
                    <?php if (!$isTeacher): ?>
                        <button type="button" class="rd-btn rd-btn-primary js-tsave">Save times</button>
                    <?php else: ?>
                        <button type="button" class="rd-btn rd-btn-ghost js-tedit-open">Edit times</button>
                        <button type="button" class="rd-btn rd-btn-primary js-tedit-save" hidden>📍 Save change</button>
                        <button type="button" class="rd-btn rd-btn-ghost js-tedit-cancel" hidden>Cancel</button>
                    <?php endif; ?>
                    <div class="rd-muted" style="flex-basis:100%;">Scheduled <?php echo e(fmt_time12($dayStart)); ?> – <?php echo e(fmt_time12($dayEnd)); ?>.
                        <?php if ($lateStart): ?>Checked in more than 10 minutes after the start time.<?php endif; ?>
                        <?php if (!empty($clock['edited_late'])): ?><span class="rd-tag rd-tag-info">Edited after the day</span><?php endif; ?>
                        <?php if ($isTeacher): ?>
                            <?php if ($isOnlineClass || (int)$classExtra['location_check'] === 1): ?>Saving a time change records your current location for the office.<?php endif; ?>
                        <?php elseif ($dayDate < $todayDate): ?>Changes made after the class day show as "Edited".<?php endif; ?></div>
                <?php endif; ?>
            </div>

            <div class="rd-panel js-tpanel" data-panel="COVERED" style="margin-top:14px;" <?php echo $clockState !== 'COVERED' ? 'hidden' : ''; ?>>
                <div class="rd-field">
                    <label for="coverSel">Who taught instead?</label>
                    <select id="coverSel" class="rd-input" style="min-width:220px;">
                        <option value="">Choose teacher…</option>
                        <?php foreach ($branchTeachers as $bt): if ((int)$bt['id'] === $clockTid) continue; ?>
                            <option value="<?php echo (int)$bt['id']; ?>" <?php echo ($clock && (int)$clock['covered_by'] === (int)$bt['id']) ? 'selected' : ''; ?>><?php echo e($bt['full_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="button" class="rd-btn rd-btn-primary js-cover">Save</button>
                <div class="rd-muted" style="flex:1 1 240px;">The hours go to that teacher. You can still mark the students below.</div>
            </div>

            <div class="rd-panel js-tpanel" data-panel="NOT_HELD" style="margin-top:14px;" hidden>
                <?php if ($dayIsMakeup): ?>
                    <div class="rd-muted">This is a replacement class — it can't be marked as not held. Undo it from the original date under "Classes not held".</div>
                <?php else: ?>
                <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/attendance/cancel-session.php" class="rd-row" style="align-items:flex-end;"
                      onsubmit="return confirm('Mark this class as NOT held on <?php echo e(date('j M', $dayTs)); ?>? Any attendance recorded for that date will be cleared and no credits are used.');">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="class_session_id" value="<?php echo (int)$classSessionId; ?>">
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="attendance_date" value="<?php echo e($dayDate); ?>">
                    <div class="rd-field"><label for="nhReason">Reason</label>
                        <select id="nhReason" name="reason" class="rd-input" style="width:auto;"><option value="HOLIDAY">Public holiday</option><option value="CANCELLED">Class cancelled</option><option value="OTHER">Other</option></select></div>
                    <div class="rd-field"><label for="nhNote">Note (optional)</label><input id="nhNote" name="note" maxlength="255" class="rd-input"></div>
                    <button type="submit" class="rd-btn rd-btn-primary">Mark as not held</button>
                    <div class="rd-muted" style="flex-basis:100%;">No hours are recorded and no student credits are used. You can then schedule a replacement class.</div>
                </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- 2. STUDENTS -->
    <section class="rd-card" aria-labelledby="stT" <?php echo $dayNotHeld ? 'style="opacity:.55"' : ''; ?>>
        <div class="rd-row rd-between">
            <div>
                <h2 class="rd-h2" id="stT">2. Students</h2>
                <div class="rd-sub"><span class="js-progress"><?php echo $markedCount; ?> of <?php echo count($dayStudents); ?></span> marked · saves as you tap</div>
            </div>
            <?php if ($canMark && !$dayNotHeld && $dayStudents): ?>
                <button type="button" class="rd-btn rd-btn-green js-allpresent">Mark everyone else present</button>
            <?php endif; ?>
        </div>

        <?php if (!$dayStudents): ?>
            <div class="rd-muted" style="padding:16px 0 4px;">No students are booked for this date yet.</div>
        <?php endif; ?>

        <?php foreach ($dayStudents as $st):
            $sid = (int)$st['id'];
            $mk = $dayMarks[$sid] ?? null;
            $cur = $mk['status'] ?? '';
            $bal = $creditByStudent[$sid] ?? null;
            $canThis = $canMark && !$dayNotHeld && !empty($st['is_active_member']) && $st['booked'];
        ?>
            <div class="rd-list-row js-stu" data-student="<?php echo $sid; ?>" data-status="<?php echo e($cur); ?>">
                <div class="rd-grow">
                    <div class="rd-title"><?php echo e($st['full_name']); ?>
                        <span class="rd-tag rd-tag-neutral"><?php echo e($studentLevelName[$sid] ?? 'No level'); ?></span>
                        <?php if (empty($st['is_enrolled_member'])): ?><span class="rd-tag rd-tag-info">Walk-in</span><?php endif; ?>
                    </div>
                    <div class="rd-row" style="gap:4px 12px;margin-top:3px;">
                        <?php if ($bal !== null): ?><span class="js-cred <?php echo $bal <= 0 ? 'rd-cred-low' : 'rd-cred'; ?>"><?php echo (int)$bal; ?> credit<?php echo (int)$bal === 1 ? '' : 's'; ?> left</span><?php else: ?><span class="rd-cred-low">No level set — no credit used</span><?php endif; ?>
                        <span class="rd-muted rd-small js-timetext"><?php
                            if ($mk && ($mk['arrived_time'] || $mk['left_time'])) {
                                echo 'Attended ' . e(fmt_time12($mk['arrived_time'] ?: $dayStart)) . '–' . e(fmt_time12($mk['left_time'] ?: $dayEnd));
                            }
                            if ($mk && $mk['remarks'] !== '' && $mk['remarks'] !== null) {
                                echo ' · “' . e($mk['remarks']) . '”';
                            } ?></span>
                    </div>
                </div>
                <div class="rd-mark" role="group" aria-label="Attendance for <?php echo e($st['full_name']); ?>">
                    <?php foreach ($statusLabels as $code => $label): ?>
                        <button type="button" class="js-mark <?php echo $cur === $code ? 'on-' . $code : ''; ?>" data-status="<?php echo $code; ?>"
                                aria-pressed="<?php echo $cur === $code ? 'true' : 'false'; ?>" <?php echo $canThis ? '' : 'disabled'; ?>><?php echo $label; ?></button>
                    <?php endforeach; ?>
                </div>
                <?php if ($canMark): ?>
                    <button type="button" class="rd-link rd-link-red js-remove" title="Added by mistake? Remove from this date only">Remove</button>
                <?php endif; ?>
                <?php if ($canMark && !$dayNotHeld): ?>
                    <button type="button" class="rd-link js-more" aria-expanded="false">Time &amp; remark</button>
                    <div class="rd-panel js-detail" hidden style="flex-basis:100%;">
                        <div class="rd-field"><label for="ar<?php echo $sid; ?>">Arrived</label><input id="ar<?php echo $sid; ?>" class="rd-input js-arr" type="time" style="width:auto;" value="<?php echo e($mk && $mk['arrived_time'] ? substr($mk['arrived_time'], 0, 5) : ''); ?>"></div>
                        <div class="rd-field"><label for="lf<?php echo $sid; ?>">Left</label><input id="lf<?php echo $sid; ?>" class="rd-input js-left" type="time" style="width:auto;" value="<?php echo e($mk && $mk['left_time'] ? substr($mk['left_time'], 0, 5) : ''); ?>"></div>
                        <div class="rd-field" style="flex:1 1 220px;"><label for="rm<?php echo $sid; ?>">Remark</label><input id="rm<?php echo $sid; ?>" class="rd-input js-rem" type="text" maxlength="500" placeholder="e.g. left early for an exam" value="<?php echo e($mk['remarks'] ?? ''); ?>"></div>
                        <button type="button" class="rd-btn rd-btn-primary js-dsave">Save</button>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?php if ($canMark && !$dayNotHeld): ?>
            <div style="border-top:1px solid var(--border-light);padding-top:14px;margin-top:4px;">
                <?php require __DIR__ . '/attendance_walkin.php'; ?>
            </div>
        <?php endif; ?>

        <div class="rd-muted rd-small" style="margin-top:12px;background:var(--rd-neutral-bg);border-radius:10px;padding:10px 12px;">
            Present and Late use 1 credit. Absent, MC and Holiday use none. Arrival / leave times are optional and only for the record.
        </div>
    </section>
</div>

<script>
(function () {
    var SID = <?php echo (int)$classSessionId; ?>, DAY = '<?php echo e($dayDate); ?>';
    var CLOCK = '<?php echo BASE_URL; ?>/modules/teacher/clock.php';
    var CELL = '<?php echo BASE_URL; ?>/modules/admin/attendance/cell-save.php';
    var DETAIL = '<?php echo BASE_URL; ?>/modules/admin/attendance/detail-save.php';
    var REMOVE = '<?php echo BASE_URL; ?>/modules/admin/attendance/cancel-booking.php';
    var SETT = '<?php echo BASE_URL; ?>/modules/admin/attendance/set-teacher.php';
    var RELT = '<?php echo BASE_URL; ?>/modules/admin/attendance/release-teacher.php';
    var IS_TEACHER = <?php echo $isTeacher ? 'true' : 'false'; ?>;
    var CLOCK_TID = <?php echo (int)$clockTid; ?>;
    var LABELS = <?php echo json_encode($statusLabels); ?>;
    var total = <?php echo count($dayStudents); ?>;

    function clockData(extra) {
        var d = { class_session_id: SID, date: DAY };
        if (!IS_TEACHER) { d.teacher_id = CLOCK_TID; }
        Object.keys(extra).forEach(function (k) { d[k] = extra[k]; });
        return d;
    }

    // Teaching-time mode pills.
    document.querySelectorAll('.js-tmode').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.js-tmode').forEach(function (x) { x.setAttribute('aria-pressed', 'false'); });
            b.setAttribute('aria-pressed', 'true');
            document.querySelectorAll('.js-tpanel').forEach(function (p) { p.hidden = p.getAttribute('data-panel') !== b.getAttribute('data-mode'); });
            if (b.getAttribute('data-mode') === 'TAUGHT' && <?php echo $clockState === 'COVERED' ? 'true' : 'false'; ?>) {
                rdPost(CLOCK, clockData({ action: 'taught' })).then(function (r) { if (r.ok) { rdToast(r.message); rdReloadSoon(900); } else { rdToast(r.error); } });
            }
        });
    });
    document.querySelectorAll('.js-now').forEach(function (b) {
        b.addEventListener('click', function () {
            var d = new Date();
            document.getElementById(b.getAttribute('data-for')).value = ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
        });
    });
    document.querySelectorAll('.js-geo-clock').forEach(function (b) {
        b.addEventListener('click', function () {
            b.disabled = true;
            rdClock(b.getAttribute('data-action'), SID, DAY).then(function (r) {
                b.disabled = false;
                if (r && r.ok) { rdReloadWithMsg(r.message); }
            });
        });
    });
    // Teacher: Edit times → time boxes → Save change (location sheet, recorded only).
    var teOpen = document.querySelector('.js-tedit-open');
    if (teOpen) {
        var teSave = document.querySelector('.js-tedit-save'), teCancel = document.querySelector('.js-tedit-cancel');
        var toggleEdit = function (on) {
            document.querySelectorAll('.js-tview').forEach(function (v) { v.hidden = on; });
            document.querySelectorAll('.js-tedit').forEach(function (i) { i.hidden = !on; });
            teOpen.hidden = on; teSave.hidden = !on; teCancel.hidden = !on;
        };
        teOpen.addEventListener('click', function () { toggleEdit(true); document.getElementById('tIn').focus(); });
        teCancel.addEventListener('click', function () { toggleEdit(false); });
        teSave.addEventListener('click', function () {
            var ci = document.getElementById('tIn').value, co = document.getElementById('tOut').value;
            if (ci && co && co <= ci) { rdToast('Check-out must be after check-in.'); return; }
            teSave.disabled = true;
            rdClock('set', SID, DAY, { check_in: ci, check_out: co }).then(function (r) {
                teSave.disabled = false;
                if (r && r.ok) { rdReloadWithMsg(r.message); }
            });
        });
    }
    var ts = document.querySelector('.js-tsave');
    if (ts) {
        ts.addEventListener('click', function () {
            ts.disabled = true;
            rdPost(CLOCK, clockData({ action: 'set', check_in: document.getElementById('tIn').value, check_out: document.getElementById('tOut').value }))
                .then(function (r) {
                    ts.disabled = false;
                    if (!r.ok) { rdToast(r.error || 'Could not save.'); return; }
                    document.querySelector('.js-hours').textContent = r.check_out ? r.hours : '—';
                    rdToast(r.message);
                });
        });
    }
    var cv = document.querySelector('.js-cover');
    if (cv) {
        cv.addEventListener('click', function () {
            var who = document.getElementById('coverSel').value;
            if (!who) { rdToast('Choose the teacher who covered.'); return; }
            cv.disabled = true;
            rdPost(CLOCK, clockData({ action: 'covered', covered_by: who })).then(function (r) {
                cv.disabled = false;
                if (r.ok) { rdToast(r.message); rdReloadSoon(1200); } else { rdToast(r.error || 'Could not save.'); }
            });
        });
    }
    // Pick a teacher, then press Add (several teachers can share a class date).
    var ot = document.getElementById('occTeacherSel'), otAdd = document.getElementById('occTeacherAdd');
    if (ot && otAdd) {
        ot.addEventListener('change', function () { otAdd.style.display = ot.value ? '' : 'none'; });
        otAdd.addEventListener('click', function () {
            if (!ot.value) { return; }
            ot.disabled = true; otAdd.disabled = true; otAdd.textContent = 'Adding…';
            rdPost(SETT, { class_session_id: SID, date: DAY, teacher_id: ot.value }).then(function (r) {
                if (r.ok) { rdToast(r.teacher_name + ' added.'); rdReloadSoon(800); }
                else { ot.disabled = false; otAdd.disabled = false; otAdd.textContent = '+ Add'; rdToast(r.error || 'Could not save.'); }
            });
        });
    }
    document.querySelectorAll('.js-trem').forEach(function (b) {
        b.addEventListener('click', function () {
            var nm = b.getAttribute('data-name');
            if (!confirm('Remove ' + nm + ' from this class on this date?\n\nTheir check-in / check-out times stay on record.')) { return; }
            b.disabled = true;
            rdPost(RELT, { class_session_id: SID, date: DAY, teacher_id: b.getAttribute('data-teacher') }).then(function (r) {
                if (r.ok) { rdToast(nm + ' removed.'); rdReloadSoon(800); } else { b.disabled = false; rdToast(r.error || 'Could not remove.'); }
            });
        });
    });

    // Students.
    function refreshProgress() {
        var n = 0;
        document.querySelectorAll('.js-stu').forEach(function (r) { if (r.getAttribute('data-status')) { n++; } });
        var p = document.querySelector('.js-progress');
        if (p) { p.textContent = n + ' of ' + total; }
    }
    function paint(row, status) {
        row.setAttribute('data-status', status === 'UNMARKED' ? '' : status);
        row.querySelectorAll('.js-mark').forEach(function (b) {
            var on = b.getAttribute('data-status') === status;
            b.className = 'js-mark' + (on ? ' on-' + status : '');
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }
    function save(row, status, quiet) {
        var stu = row.getAttribute('data-student');
        var prev = row.getAttribute('data-status') || 'UNMARKED';
        paint(row, status);
        return rdPost(CELL, { class_session_id: SID, student_id: stu, date: DAY, status: status }).then(function (r) {
            if (!r.ok) { paint(row, prev); rdToast(r.error || 'Not saved.'); return false; }
            var c = row.querySelector('.js-cred');
            if (c && r.credit_balance !== null && r.credit_balance !== undefined) {
                c.textContent = r.credit_balance + ' credit' + (r.credit_balance === 1 ? '' : 's') + ' left';
                c.className = 'js-cred ' + (r.credit_balance <= 0 ? 'rd-cred-low' : 'rd-cred');
            }
            refreshProgress();
            if (!quiet) {
                var name = row.querySelector('.rd-title').firstChild.textContent.trim();
                rdToast('Saved — ' + name + ': ' + (status === 'UNMARKED' ? 'unmarked' : LABELS[status]) + '.');
            }
            return true;
        });
    }
    document.addEventListener('click', function (e) {
        var mb = e.target.closest('.js-mark');
        if (mb && !mb.disabled) {
            var row = mb.closest('.js-stu');
            var st = mb.getAttribute('data-status');
            save(row, row.getAttribute('data-status') === st ? 'UNMARKED' : st, false);
            return;
        }
        var more = e.target.closest('.js-more');
        if (more) {
            var panel = more.closest('.js-stu').querySelector('.js-detail');
            panel.hidden = !panel.hidden;
            more.setAttribute('aria-expanded', panel.hidden ? 'false' : 'true');
            return;
        }
        var ds = e.target.closest('.js-dsave');
        if (ds) {
            var r = ds.closest('.js-stu');
            ds.disabled = true;
            rdPost(DETAIL, {
                class_session_id: SID, date: DAY, student_id: r.getAttribute('data-student'),
                arrived_time: r.querySelector('.js-arr').value, left_time: r.querySelector('.js-left').value, remarks: r.querySelector('.js-rem').value
            }).then(function (res) { ds.disabled = false; rdToast(res.ok ? res.message : (res.error || 'Not saved.')); });
            return;
        }
        var rm = e.target.closest('.js-remove');
        if (rm) {
            var rr = rm.closest('.js-stu');
            var nm = rr.querySelector('.rd-title').firstChild.textContent.trim();
            var marked = rr.getAttribute('data-status');
            if (!confirm('Remove ' + nm + ' from this class on this date?' + (marked ? '\n\nTheir ' + marked + ' mark for this date is deleted and any credit it used is given back.' : '') + '\n\nOther dates are not affected.')) { return; }
            rm.disabled = true;
            rdPost(REMOVE, { class_session_id: SID, date: DAY, student_id: rr.getAttribute('data-student') }).then(function (res) {
                if (res.ok) { rr.remove(); total--; refreshProgress(); rdToast(nm + ' removed from this date' + (res.cleared_mark ? ' — mark deleted, credit returned.' : '.')); }
                else { rm.disabled = false; rdToast(res.error || 'Could not remove.'); }
            });
        }
    });
    var ap = document.querySelector('.js-allpresent');
    if (ap) {
        ap.addEventListener('click', function () {
            var rows = Array.prototype.filter.call(document.querySelectorAll('.js-stu'), function (r) {
                return !r.getAttribute('data-status') && !r.querySelector('.js-mark').disabled;
            });
            if (!rows.length) { rdToast('Everyone is already marked.'); return; }
            ap.disabled = true;
            rows.reduce(function (p, r) { return p.then(function () { return save(r, 'PRESENT', true); }); }, Promise.resolve())
                .then(function () { ap.disabled = false; rdToast(rows.length + ' student' + (rows.length > 1 ? 's' : '') + ' marked Present.'); });
        });
    }
})();
</script>
