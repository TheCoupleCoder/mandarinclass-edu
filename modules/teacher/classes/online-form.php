<?php
/**
 * Create / edit an ONLINE class (teacher portal, redesign). Teachers may only
 * create and edit online classes — in-person classes are set up by the office,
 * so this page refuses any class that isn't online.
 *
 * Fee fields are left as they are (fees are charged through packages); the class
 * code is suggested automatically; the teacher becomes the class's usual teacher.
 */
// Form handling runs before any output so the post-save redirect always works;
// header.php (which prints the page head) is included just before the markup.
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_login();
enforce_csrf_protection();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('index.php');
}
require_feature('portal_teacher');
require_feature('module_online_classes');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_online_class_columns($pdo);
ensure_fee_type_options($pdo);

$teacherId = teacher_id_for_user($pdo, (int)$_SESSION['user_id']);
if (!$teacherId) {
    render_error_page('Teacher profile not found.', 404);
}
$classId = (int)($_GET['id'] ?? 0);
$isEdit = $classId > 0;
require_permission($isEdit ? 'edit' : 'create', 'module_classes');

$class = null;
if ($isEdit) {
    $cStmt = $pdo->prepare("
        SELECT c.* FROM classes c
        WHERE c.id = :id
          AND c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :t)
          AND (c.teacher_id = :owner OR COALESCE(c.is_online, 0) = 0)
        LIMIT 1
    ");
    // Online classes: only the teacher who owns it. In-person ones still load so
    // the "set up by the office" message below explains why it can't be edited.
    $cStmt->execute(['id' => $classId, 't' => $teacherId, 'owner' => $teacherId]);
    $class = $cStmt->fetch();
    if (!$class) {
        render_error_page('Class not found, or it belongs to another teacher.', 404);
    }
    if ((int)$class['is_online'] !== 1) {
        render_error_page('In-person classes are set up by the office. Ask an admin to change this class.', 403);
    }
}

$bStmt = $pdo->prepare("
    SELECT b.id, b.branch_name FROM branches b
    JOIN teacher_branches tb ON tb.branch_id = b.id
    WHERE tb.teacher_id = :t AND b.status = 'ACTIVE' ORDER BY b.branch_name
");
$bStmt->execute(['t' => $teacherId]);
$myBranches = $bStmt->fetchAll();

$days = ['MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY', 'SUNDAY'];
$error = '';

$form = [
    'class_name'   => $class['class_name'] ?? '',
    'class_code'   => $class['class_code'] ?? generate_sequential_code($pdo, 'classes', 'class_code', 'ONLINE_', 3),
    'subject'      => $class['subject'] ?? '',
    'capacity'     => $class['capacity'] ?? 8,
    'meeting_link' => $class['meeting_link'] ?? '',
    'branch_id'    => $class['branch_id'] ?? ($myBranches[0]['id'] ?? 0),
    'start_date'   => $class['start_date'] ?? date('Y-m-d', strtotime(app_today() . ' +7 days')),
    'end_date'     => $class['end_date'] ?? '',
    'open'         => $class ? $class['status'] === 'ACTIVE' : true,
];
$sessionRows = [];
if ($isEdit) {
    $s = $pdo->prepare("SELECT day_of_week, start_time, end_time FROM class_sessions WHERE class_id = :c AND status = 'ACTIVE'
        ORDER BY FIELD(day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), start_time");
    $s->execute(['c' => $classId]);
    foreach ($s->fetchAll() as $r) {
        $sessionRows[] = ['day_of_week' => $r['day_of_week'], 'start_time' => substr($r['start_time'], 0, 5), 'end_time' => substr($r['end_time'], 0, 5)];
    }
}
if (!$sessionRows) {
    $sessionRows[] = ['day_of_week' => 'MONDAY', 'start_time' => '20:00', 'end_time' => '21:30'];
}

$beforeSessions = $isEdit ? $sessionRows : []; // for the activity log

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['class_name', 'class_code', 'subject', 'meeting_link', 'start_date', 'end_date'] as $f) {
        $form[$f] = trim((string)($_POST[$f] ?? ''));
    }
    $form['class_code'] = strtoupper($form['class_code']);
    $form['capacity'] = (int)($_POST['capacity'] ?? 0);
    $form['branch_id'] = (int)($_POST['branch_id'] ?? 0);
    $form['open'] = !empty($_POST['open']);
    $sessionRows = normalizeSessions($_POST['session_day_of_week'] ?? [], $_POST['session_start_time'] ?? [], $_POST['session_end_time'] ?? []);

    $enrolled = 0;
    if ($isEdit) {
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM student_classes WHERE class_id = :id");
        $cnt->execute(['id' => $classId]);
        $enrolled = (int)$cnt->fetchColumn();
    }
    $branchIds = array_map(fn($b) => (int)$b['id'], $myBranches);

    if ($form['class_name'] === '') {
        $error = 'Give the class a name.';
    } elseif (!$isEdit && $form['class_code'] === '') {
        $error = 'Give the class a code.';
    } elseif (!in_array($form['branch_id'], $branchIds, true)) {
        $error = 'Choose one of your branches.';
    } elseif ($form['capacity'] < 1) {
        $error = 'Seats must be at least 1.';
    } elseif ($form['capacity'] < $enrolled) {
        $error = 'Seats can\'t be fewer than the ' . $enrolled . ' students already booked.';
    } elseif ($form['meeting_link'] !== '' && !preg_match('~^https?://~i', $form['meeting_link'])) {
        $error = 'The meeting link should start with https://';
    } elseif (($dateError = class_dates_error($form['start_date'], $form['end_date'])) !== '') {
        $error = $dateError;
    } elseif (($sErr = class_sessions_error($sessionRows)) !== '') {
        $error = $sErr;
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();
            if ($isEdit) {
                $pdo->prepare("
                    UPDATE classes SET class_name = :n, subject = :sub, capacity = :cap, meeting_link = :ml,
                        branch_id = :b, start_date = :sd, end_date = :ed, status = :st
                    WHERE id = :id
                ")->execute([
                    'n' => $form['class_name'], 'sub' => $form['subject'] !== '' ? $form['subject'] : null,
                    'cap' => $form['capacity'], 'ml' => $form['meeting_link'] !== '' ? $form['meeting_link'] : null,
                    'b' => $form['branch_id'], 'sd' => $form['start_date'] ?: null, 'ed' => $form['end_date'] ?: null,
                    'st' => $form['open'] ? 'ACTIVE' : 'INACTIVE', 'id' => $classId,
                ]);
            } else {
                $pdo->prepare("
                    INSERT INTO classes (class_code, class_name, branch_id, teacher_id, fee_type, fee_amount,
                        is_online, subject, capacity, meeting_link, start_date, end_date, status)
                    VALUES (:code, :n, :b, :t, 'MONTHLY', 0, 1, :sub, :cap, :ml, :sd, :ed, :st)
                ")->execute([
                    'code' => $form['class_code'], 'n' => $form['class_name'], 'b' => $form['branch_id'], 't' => $teacherId,
                    'sub' => $form['subject'] !== '' ? $form['subject'] : null, 'cap' => $form['capacity'],
                    'ml' => $form['meeting_link'] !== '' ? $form['meeting_link'] : null,
                    'sd' => $form['start_date'] ?: null, 'ed' => $form['end_date'] ?: null,
                    'st' => $form['open'] ? 'ACTIVE' : 'INACTIVE',
                ]);
                $classId = (int)$pdo->lastInsertId();
            }
            sync_class_sessions($pdo, $classId, $sessionRows);
            $pdo->commit();
            // Activity log: the class by name, and what changed.
            $branchNames = array_column($myBranches, 'branch_name', 'id');
            $scheduleText = static fn(array $rows) => implode('; ', array_map(
                static fn($r) => ucfirst(strtolower(substr((string)$r['day_of_week'], 0, 3))) . ' '
                    . fmt_time12(substr((string)$r['start_time'], 0, 5)) . '–' . fmt_time12(substr((string)$r['end_time'], 0, 5)),
                $rows
            ));
            $dayFmt = static fn($v) => date('j M Y', strtotime((string)$v));
            $afterRow = [
                'class_name'   => $form['class_name'],
                'subject'      => $form['subject'],
                'capacity'     => $form['capacity'],
                'meeting_link' => $form['meeting_link'],
                'branch_id'    => $form['branch_id'],
                'start_date'   => $form['start_date'],
                'end_date'     => $form['end_date'],
                'status'       => $form['open'] ? 'ACTIVE' : 'INACTIVE',
                'schedule'     => $scheduleText($sessionRows),
            ];
            $beforeRow = $isEdit ? ($class + ['schedule' => $scheduleText($beforeSessions)]) : [];
            $auditChanges = audit_changes($beforeRow, $afterRow, [
                'class_name'   => 'Name',
                'subject'      => 'Subject',
                'capacity'     => 'Seats',
                'meeting_link' => 'Meeting link',
                'branch_id'    => ['Branch', static fn($v) => $branchNames[(int)$v] ?? ('Branch #' . (int)$v)],
                'start_date'   => ['Starts', $dayFmt],
                'end_date'     => ['Ends', $dayFmt],
                'status'       => ['Open for booking', static fn($v) => $v === 'ACTIVE' ? 'Yes' : 'No'],
                'schedule'     => 'Weekly times',
            ]);
            audit_log($isEdit ? 'EDIT_CLASS' : 'CREATE_CLASS', 'TEACHER_CLASSES',
                ($isEdit ? 'Changed the online class ' : 'Created the online class ') . $form['class_name']
                    . ($isEdit ? '' : ' (' . $form['class_code'] . ')'),
                ['entity' => ['class', $classId], 'branch' => (int)$form['branch_id'], 'changes' => $auditChanges]);
            $msg = $isEdit ? 'Changes saved. Booked students keep their seats.' : $form['class_name'] . ' created. Students can book it now.';
            redirect('modules/teacher/classes/index.php?type=online&rd_msg=' . rawurlencode($msg));
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $isEdit ? 'Could not save the class.' : 'Could not create the class — that class code may already be used.';
        }
    }
}

$booked = [];
if ($isEdit) {
    $bk = $pdo->prepare("
        SELECT u.full_name, COALESCE(l.name, '') AS level_name
        FROM student_classes sc JOIN students s ON s.id = sc.student_id JOIN users u ON u.id = s.user_id
        LEFT JOIN student_levels sl ON sl.student_id = s.id AND sl.status = 'ACTIVE'
        LEFT JOIN levels l ON l.id = sl.level_id
        WHERE sc.class_id = :c ORDER BY u.full_name
    ");
    $bk->execute(['c' => $classId]);
    $booked = $bk->fetchAll();
}

$pageTitle = $isEdit ? 'Edit online class' : 'New online class';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div><a href="index.php?type=online" class="rd-back">← My classes</a><h1><?php echo e($pageTitle); ?></h1></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">Students book these themselves from their portal. Fields marked <span class="rd-req">*</span> are required.</div>
        <?php if ($error !== ''): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>

        <div class="rd-master">
            <form method="post" class="rd-master-detail rd-stack" style="flex:999 1 520px;">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <section class="rd-card">
                    <h2 class="rd-h2">The class</h2>
                    <div class="rd-grid" style="margin-top:16px;">
                        <div class="rd-field"><label for="cn">Class name <span class="rd-req">*</span></label><input id="cn" name="class_name" class="rd-input" required maxlength="100" placeholder="e.g. HSK 2 Online" value="<?php echo e($form['class_name']); ?>"></div>
                        <div class="rd-field"><label for="cc">Class code</label><input id="cc" name="class_code" class="rd-input" maxlength="50" value="<?php echo e($form['class_code']); ?>" <?php echo $isEdit ? 'readonly' : ''; ?>><span class="rd-hint"><?php echo $isEdit ? 'Can\'t be changed after the class is created.' : 'Filled in for you. Change it only if you need to.'; ?></span></div>
                        <div class="rd-field"><label for="sj">Subject / level</label><input id="sj" name="subject" class="rd-input" maxlength="255" placeholder="Optional, e.g. HSK 2" value="<?php echo e($form['subject']); ?>"></div>
                        <div class="rd-field"><label for="cp">Seats <span class="rd-req">*</span></label><input id="cp" name="capacity" class="rd-input" type="number" min="1" max="100" value="<?php echo (int)$form['capacity']; ?>"><span class="rd-hint">The most students who can book.</span></div>
                        <?php if (count($myBranches) > 1): ?>
                            <div class="rd-field"><label for="br">Branch</label><select id="br" name="branch_id" class="rd-input">
                                <?php foreach ($myBranches as $b): ?><option value="<?php echo (int)$b['id']; ?>" <?php echo (int)$form['branch_id'] === (int)$b['id'] ? 'selected' : ''; ?>><?php echo e($b['branch_name']); ?></option><?php endforeach; ?>
                            </select><span class="rd-hint">Which branch runs this online class.</span></div>
                        <?php else: ?>
                            <input type="hidden" name="branch_id" value="<?php echo (int)$form['branch_id']; ?>">
                        <?php endif; ?>
                        <div class="rd-field rd-full"><label for="ml">Meeting link</label><input id="ml" name="meeting_link" class="rd-input" type="url" maxlength="500" placeholder="Paste your Zoom or Google Meet link" value="<?php echo e($form['meeting_link']); ?>"><span class="rd-hint">Students see a Join button with this link. The same link is used every week.</span></div>
                    </div>
                </section>

                <section class="rd-card">
                    <h2 class="rd-h2">When</h2>
                    <div class="rd-label" style="margin-top:16px;">Every week on <span class="rd-req">*</span></div>
                    <div id="sessRows" class="rd-stack" style="gap:10px;margin-top:8px;">
                        <?php foreach ($sessionRows as $i => $r): ?>
                            <div class="rd-panel js-srow">
                                <div class="rd-field" style="flex:1 1 140px;"><label>Day</label><select name="session_day_of_week[]" class="rd-input">
                                    <?php foreach ($days as $d): ?><option value="<?php echo $d; ?>" <?php echo $r['day_of_week'] === $d ? 'selected' : ''; ?>><?php echo ucfirst(strtolower($d)); ?></option><?php endforeach; ?>
                                </select></div>
                                <div class="rd-field" style="flex:1 1 120px;"><label>Starts</label><input name="session_start_time[]" class="rd-input" type="time" value="<?php echo e(substr($r['start_time'], 0, 5)); ?>"></div>
                                <div class="rd-field" style="flex:1 1 120px;"><label>Ends</label><input name="session_end_time[]" class="rd-input" type="time" value="<?php echo e(substr($r['end_time'], 0, 5)); ?>"></div>
                                <button type="button" class="rd-link rd-link-red js-sdel">Remove</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="rd-btn rd-btn-ghost" id="addSess" style="margin-top:10px;">+ Add another day</button>
                    <div class="rd-grid" style="margin-top:16px;">
                        <div class="rd-field"><label for="sd">First class on <span class="rd-req">*</span></label><input id="sd" name="start_date" class="rd-input" type="date" required value="<?php echo e($form['start_date']); ?>"></div>
                        <div class="rd-field"><label for="ed">Last class on</label><input id="ed" name="end_date" class="rd-input" type="date" value="<?php echo e($form['end_date']); ?>"><span class="rd-hint">Leave empty if the class keeps running.</span></div>
                    </div>
                </section>

                <section class="rd-card rd-row rd-between">
                    <label class="rd-check" style="font-weight:600;"><input type="checkbox" name="open" value="1" <?php echo $form['open'] ? 'checked' : ''; ?>> Open for students to book</label>
                    <div class="rd-row">
                        <a class="rd-btn rd-btn-ghost" href="index.php?type=online">Cancel</a>
                        <button type="submit" class="rd-btn rd-btn-primary"><?php echo $isEdit ? 'Save changes' : 'Create class'; ?></button>
                    </div>
                </section>
            </form>

            <?php if ($isEdit): ?>
            <aside class="rd-stack" style="flex:1 1 260px;min-width:0;">
                <section class="rd-card">
                    <h2 class="rd-h2">Booked (<?php echo count($booked); ?> of <?php echo (int)$class['capacity']; ?>)</h2>
                    <?php foreach ($booked as $b): ?>
                        <div class="rd-row rd-between" style="padding:10px 0;border-top:1px solid var(--border-light);font-size:14px;"><strong><?php echo e($b['full_name']); ?></strong><span class="rd-muted rd-small"><?php echo e($b['level_name'] ?: '—'); ?></span></div>
                    <?php endforeach; ?>
                    <?php if (!$booked): ?><div class="rd-muted" style="margin-top:8px;">No bookings yet.</div><?php endif; ?>
                </section>
                <section class="rd-card">
                    <div style="font-weight:600;color:var(--text-main);">Finished teaching this class?</div>
                    <div class="rd-muted rd-small" style="margin:6px 0 12px;">Closing ends it and stops new bookings. Attendance history is kept.</div>
                    <form method="post" action="close.php" onsubmit="return confirm('Close and archive this class? It stops running and no one can book it. Attendance history is kept.');">
                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                        <input type="hidden" name="id" value="<?php echo (int)$classId; ?>">
                        <button type="submit" class="rd-btn rd-btn-danger">Close &amp; archive class</button>
                    </form>
                </section>
            </aside>
            <?php endif; ?>
        </div>
    </div>
<script>
(function () {
    var wrap = document.getElementById('sessRows');
    document.getElementById('addSess').addEventListener('click', function () {
        var rows = wrap.querySelectorAll('.js-srow');
        var clone = rows[rows.length - 1].cloneNode(true);
        wrap.appendChild(clone);
    });
    wrap.addEventListener('click', function (e) {
        var del = e.target.closest('.js-sdel');
        if (!del) { return; }
        if (wrap.querySelectorAll('.js-srow').length > 1) { del.closest('.js-srow').remove(); }
    });
})();
</script>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
