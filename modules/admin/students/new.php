<?php
/**
 * New student — one form (admin, portal redesign). Replaces the four-screen
 * walk-in routine (create user → set level → enrol → record payment):
 *
 *   1. Who        — account + personal details, adult or child (learner type)
 *   2. Branch & level
 *   3. Class      — optional, enrolled straight away (timetable clash checked)
 *   4. First payment — "Paying now" / "Send a bill" / "Skip": after saving, the
 *      matching payment screen opens with this student already chosen, so the
 *      money logic (receipts, credits, deposits) stays in one place.
 *
 * Username defaults to the IC/passport number without dashes (same rule as
 * online registrations); a temporary password is generated, emailed (when
 * email is on) and shown once on the student's page.
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/enrolment-review.php';
require_login();
enforce_csrf_protection();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('create', 'module_students');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_user_address_columns($pdo);
ensure_student_learner_type_column($pdo);
ensure_branch_short_codes($pdo);
ensure_student_levels_schema($pdo);
ensure_packages_schema($pdo);
ensure_enrollment_history_table($pdo);

$branches = selectable_branches($pdo);
$levelOptions = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' ORDER BY p.name, l.sort_order, l.name
")->fetchAll();
$classRows = $pdo->query("
    SELECT c.id, c.class_name, c.branch_id, COALESCE(c.is_online, 0) AS is_online,
           (SELECT GROUP_CONCAT(CONCAT(LEFT(cs.day_of_week, 3), ' ', TIME_FORMAT(cs.start_time, '%l:%i %p')) SEPARATOR ', ')
              FROM class_sessions cs WHERE cs.class_id = c.id AND cs.status = 'ACTIVE') AS sessions
    FROM classes c WHERE c.status = 'ACTIVE' ORDER BY c.class_name
")->fetchAll();
// A branch admin only sees and picks their own branch's classes, online too.
$classRows = array_values(array_filter($classRows, fn($c) => can_access_branch((int)$c['branch_id'])));

$f = [
    'type' => 'ADULT', 'full_name' => '', 'id_number' => '', 'username' => '', 'email' => '', 'mobile_number' => '',
    'date_of_birth' => '', 'gender' => '', 'guardian_name' => '', 'guardian_mobile' => '',
    'branch_id' => (int)($branches[0]['id'] ?? 0), 'level_id' => 0, 'class_id' => 0, 'pay' => 'now',
];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (['full_name', 'id_number', 'username', 'email', 'mobile_number', 'date_of_birth', 'gender', 'guardian_name', 'guardian_mobile'] as $k) {
        $f[$k] = trim((string)($_POST[$k] ?? ''));
    }
    $f['type'] = learner_type_from_input($_POST['type'] ?? '') ?? 'ADULT';
    $f['branch_id'] = (int)($_POST['branch_id'] ?? 0);
    $f['level_id'] = (int)($_POST['level_id'] ?? 0);
    $f['class_id'] = (int)($_POST['class_id'] ?? 0);
    $f['pay'] = in_array($_POST['pay'] ?? '', ['now', 'bill', 'skip'], true) ? $_POST['pay'] : 'skip';
    $username = $f['username'] !== '' ? $f['username'] : enrolment_username_from_id_number($f['id_number']);

    $branchOk = false;
    foreach ($branches as $b) {
        if ((int)$b['id'] === $f['branch_id']) {
            $branchOk = true;
        }
    }
    $classOk = $f['class_id'] === 0;
    foreach ($classRows as $c) {
        if ((int)$c['id'] === $f['class_id'] && ((int)$c['branch_id'] === $f['branch_id'] || (int)$c['is_online'] === 1)) {
            $classOk = true;
        }
    }

    if ($f['full_name'] === '' || $f['id_number'] === '' || $f['email'] === '') {
        $error = 'Fill in the name, IC / passport number and email.';
    } elseif (!filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
        $error = 'That email address doesn\'t look right.';
    } elseif ($username === '') {
        $error = 'Choose a username.';
    } elseif ($f['type'] === 'KID' && ($f['guardian_name'] === '' || $f['guardian_mobile'] === '')) {
        $error = 'For a child, add the parent or guardian\'s name and mobile.';
    } elseif (!$branchOk || !can_access_branch($f['branch_id'])) {
        $error = 'Choose a branch.';
    } elseif (!$classOk) {
        $error = 'That class isn\'t at the chosen branch.';
    } elseif (!in_array($f['gender'], ['', 'MALE', 'FEMALE', 'OTHER'], true)) {
        $error = 'Invalid gender.';
    } else {
        $dupe = $pdo->prepare("SELECT 1 FROM users WHERE username = :u OR email = :e LIMIT 1");
        $dupe->execute(['u' => $username, 'e' => $f['email']]);
        if ($dupe->fetch()) {
            $error = 'That username or email is already used by another account.';
        }
    }

    if ($error === '') {
        $tempPassword = enrolment_temp_password();
        $remarks = $f['type'] === 'KID'
            ? 'Parent / guardian: ' . $f['guardian_name'] . ' (' . $f['guardian_mobile'] . ')'
            : '';
        try {
            $pdo->beginTransaction();
            $pdo->prepare("
                INSERT INTO users (username, email, password_hash, full_name, " . (users_role_column_exists($pdo) ? "role, " : "") . "status, gender, date_of_birth, id_number, mobile_number, country)
                VALUES (:u, :e, :ph, :n, " . (users_role_column_exists($pdo) ? "'STUDENT', " : "") . "'ACTIVE', :g, :dob, :ic, :m, 'Malaysia')
            ")->execute([
                'u' => $username, 'e' => $f['email'], 'ph' => password_hash($tempPassword, PASSWORD_DEFAULT),
                'n' => $f['full_name'], 'g' => $f['gender'] ?: null, 'dob' => $f['date_of_birth'] ?: null,
                'ic' => $f['id_number'], 'm' => $f['mobile_number'],
            ]);
            $userId = (int)$pdo->lastInsertId();
            access_set_home_role($pdo, $userId, ROLE_STUDENT);
            $studentCode = generate_sequential_code($pdo, 'students', 'student_code', student_code_prefix_for_branch_id($pdo, $f['branch_id']));
            $pdo->prepare("
                INSERT INTO students (user_id, student_code, learner_type, enrollment_date, remarks, status)
                VALUES (:u, :c, :lt, :ed, :r, 'ACTIVE')
            ")->execute(['u' => $userId, 'c' => $studentCode, 'lt' => $f['type'], 'ed' => app_today('Y-m-d H:i:s'), 'r' => $remarks]);
            $studentId = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)")->execute(['s' => $studentId, 'b' => $f['branch_id']]);
            if ($f['class_id'] > 0) {
                $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)")->execute(['s' => $studentId, 'c' => $f['class_id']]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Could not create the student. Please try again.';
        }
    }

    if ($error === '') {
        // Outside the transaction: these helpers manage their own writes.
        if ($f['level_id'] > 0) {
            assign_student_level($pdo, $studentId, $f['level_id'], (int)$_SESSION['user_id'], 'Set when the student was created');
        }
        if ($f['class_id'] > 0) {
            open_enrollment_period($pdo, $studentId, $f['class_id'], app_today('Y-m-d H:i:s'));
        }
        $auditBranch = $auditLevel = $auditClass = '';
        foreach ($branches as $b) {
            if ((int)$b['id'] === $f['branch_id']) {
                $auditBranch = (string)$b['branch_name'];
            }
        }
        foreach ($levelOptions as $l) {
            if ((int)$l['id'] === $f['level_id']) {
                $auditLevel = $l['programme_name'] . ' ' . $l['level_name'];
            }
        }
        foreach ($classRows as $c) {
            if ((int)$c['id'] === $f['class_id']) {
                $auditClass = (string)$c['class_name'];
            }
        }
        audit_log('CREATE_USER', 'STUDENTS',
            'Added new student ' . $f['full_name'] . ' (' . $studentCode . ', ' . ($f['type'] === 'KID' ? 'child' : 'adult') . ')'
            . ' at ' . ($auditBranch ?: 'branch #' . $f['branch_id'])
            . ($auditLevel !== '' ? ', level ' . $auditLevel : ', no level set')
            . ($auditClass !== '' ? ', enrolled in ' . $auditClass : ', no class yet'),
            ['entity' => ['student', $studentId, $f['full_name'] . ' (' . $studentCode . ')'], 'branch' => $f['branch_id']]);

        $login = rtrim(BASE_URL, '/') . '/login.php';
        $body = '<p>Hi ' . e($f['full_name']) . ',</p><p>Welcome to Mandarin EDU! Your student portal account is ready.</p>'
            . '<table cellpadding="6" style="border-collapse:collapse;margin:0 0 16px;font-size:15px;">'
            . '<tr><td style="color:#6d584a;">Username</td><td><strong>' . e($username) . '</strong></td></tr>'
            . '<tr><td style="color:#6d584a;">Temporary password</td><td><strong>' . e($tempPassword) . '</strong></td></tr>'
            . '<tr><td style="color:#6d584a;">Student code</td><td>' . e($studentCode) . '</td></tr></table>'
            . '<p><a href="' . e($login) . '">Log in to the student portal</a> and change the password after the first login.</p>';
        $emailed = send_email($f['email'], $f['full_name'], 'Your Mandarin EDU student account', email_layout('Welcome to Mandarin EDU', $body),
            ['related_type' => 'student', 'related_id' => $studentId]);

        $_SESSION['rd_new_student'] = [
            'student_id' => $studentId, 'username' => $username, 'temp_password' => $tempPassword,
            'student_code' => $studentCode, 'emailed' => $emailed, 'pay' => $f['pay'],
        ];
        redirect('modules/admin/students/view.php?id=' . $studentId);
    }
}

$pageTitle = 'New student';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div><a href="index.php" class="rd-back">← Students</a><h1>New student</h1></div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-muted">For walk-ins. Account, level and class on one page; the payment screen opens next with this student already chosen. Steps 3 and 4 are optional.</div>
        <?php if ($error !== ''): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>

        <form method="post" class="rd-stack" id="newForm">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

            <section class="rd-card">
                <h2 class="rd-h2">1. Who</h2>
                <div class="rd-seg" role="group" aria-label="Student is" style="margin-top:14px;">
                    <label class="<?php echo $f['type'] === 'ADULT' ? 'is-on' : ''; ?>" style="display:inline-flex;align-items:center;min-height:40px;padding:0 16px;border-radius:9px;cursor:pointer;font-weight:600;"><input type="radio" name="type" value="ADULT" class="rd-sr js-type" <?php echo $f['type'] === 'ADULT' ? 'checked' : ''; ?>> Adult</label>
                    <label class="<?php echo $f['type'] === 'KID' ? 'is-on' : ''; ?>" style="display:inline-flex;align-items:center;min-height:40px;padding:0 16px;border-radius:9px;cursor:pointer;font-weight:600;"><input type="radio" name="type" value="KID" class="rd-sr js-type" <?php echo $f['type'] === 'KID' ? 'checked' : ''; ?>> Child (kid)</label>
                </div>
                <div class="rd-grid" style="margin-top:16px;">
                    <div class="rd-field"><label for="fn">Full name (as on IC) <span class="rd-req">*</span></label><input id="fn" name="full_name" class="rd-input" required value="<?php echo e($f['full_name']); ?>"></div>
                    <div class="rd-field"><label for="ic">IC / passport no. <span class="rd-req">*</span></label><input id="ic" name="id_number" class="rd-input" required value="<?php echo e($f['id_number']); ?>"><span class="rd-hint js-userhint">Username will be the IC without dashes.</span></div>
                    <div class="rd-field"><label for="un">Username</label><input id="un" name="username" class="rd-input" placeholder="Leave empty to use the IC" value="<?php echo e($f['username']); ?>"></div>
                    <div class="rd-field"><label for="em">Email <span class="rd-req">*</span></label><input id="em" name="email" type="email" class="rd-input" required value="<?php echo e($f['email']); ?>"><span class="rd-hint">Login details are sent here.</span></div>
                    <div class="rd-field"><label for="mb">Mobile</label><input id="mb" name="mobile_number" type="tel" class="rd-input" value="<?php echo e($f['mobile_number']); ?>"></div>
                    <div class="rd-field"><label for="db">Date of birth</label><input id="db" name="date_of_birth" type="date" class="rd-input" value="<?php echo e($f['date_of_birth']); ?>"></div>
                    <div class="rd-field"><label for="gd">Gender</label><select id="gd" name="gender" class="rd-input"><option value="">— Select —</option>
                        <?php foreach (['FEMALE' => 'Female', 'MALE' => 'Male', 'OTHER' => 'Other'] as $gv => $gl): ?><option value="<?php echo $gv; ?>" <?php echo $f['gender'] === $gv ? 'selected' : ''; ?>><?php echo $gl; ?></option><?php endforeach; ?></select></div>
                    <div class="rd-field js-kid" <?php echo $f['type'] === 'KID' ? '' : 'hidden'; ?>><label for="pn">Parent / guardian name <span class="rd-req">*</span></label><input id="pn" name="guardian_name" class="rd-input" value="<?php echo e($f['guardian_name']); ?>"></div>
                    <div class="rd-field js-kid" <?php echo $f['type'] === 'KID' ? '' : 'hidden'; ?>><label for="pm">Parent mobile <span class="rd-req">*</span></label><input id="pm" name="guardian_mobile" type="tel" class="rd-input" value="<?php echo e($f['guardian_mobile']); ?>"></div>
                </div>
            </section>

            <section class="rd-card">
                <h2 class="rd-h2">2. Branch and level</h2>
                <div class="rd-grid" style="margin-top:16px;">
                    <div class="rd-field"><label for="br">Branch <span class="rd-req">*</span></label><select id="br" name="branch_id" class="rd-input">
                        <?php foreach ($branches as $b): ?><option value="<?php echo (int)$b['id']; ?>" <?php echo (int)$b['id'] === $f['branch_id'] ? 'selected' : ''; ?>><?php echo e($b['branch_name']); ?></option><?php endforeach; ?></select></div>
                    <div class="rd-field"><label for="lv">Level</label><select id="lv" name="level_id" class="rd-input"><option value="0">Set later</option>
                        <?php $prog = null; foreach ($levelOptions as $lo): if ($lo['programme_name'] !== $prog) { if ($prog !== null) echo '</optgroup>'; $prog = $lo['programme_name']; echo '<optgroup label="' . e($prog) . '">'; } ?>
                            <option value="<?php echo (int)$lo['id']; ?>" <?php echo $f['level_id'] === (int)$lo['id'] ? 'selected' : ''; ?>><?php echo e($lo['level_name']); ?></option>
                        <?php endforeach; if ($prog !== null) echo '</optgroup>'; ?></select>
                        <span class="rd-hint">Every class they attend uses a credit from this level.</span></div>
                </div>
            </section>

            <section class="rd-card">
                <h2 class="rd-h2">3. Class <span class="rd-muted" style="font-family:'Inter',Arial,sans-serif;font-size:13px;font-weight:500;">optional</span></h2>
                <div class="rd-field" style="margin-top:14px;max-width:560px;"><label for="cl">Enrol in</label>
                    <select id="cl" name="class_id" class="rd-input"><option value="0">No class yet — decide later</option>
                        <?php foreach ($classRows as $c): ?><option value="<?php echo (int)$c['id']; ?>" data-branch="<?php echo (int)$c['branch_id']; ?>" data-online="<?php echo (int)$c['is_online']; ?>" <?php echo $f['class_id'] === (int)$c['id'] ? 'selected' : ''; ?>><?php echo e($c['class_name'] . ($c['sessions'] ? ' · ' . $c['sessions'] : '') . ($c['is_online'] ? ' · Online' : '')); ?></option><?php endforeach; ?>
                    </select><span class="rd-hint">Classes at the chosen branch, plus online classes.</span></div>
            </section>

            <section class="rd-card">
                <h2 class="rd-h2">4. First payment</h2>
                <div class="rd-opts" style="margin-top:14px;" role="radiogroup" aria-label="First payment">
                    <?php foreach (['now' => ['Paying now', 'Take payment opens next: package, registration fee, deposit.'], 'bill' => ['Send a bill', 'The first-bill builder opens next; they pay later.'], 'skip' => ['Skip for now', 'Just create the student.']] as $pv => $pl): ?>
                        <label class="rd-opt <?php echo $f['pay'] === $pv ? 'is-on' : ''; ?>"><input type="radio" name="pay" value="<?php echo $pv; ?>" <?php echo $f['pay'] === $pv ? 'checked' : ''; ?>><b><?php echo $pl[0]; ?></b><span class="rd-muted rd-small"><?php echo $pl[1]; ?></span></label>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="rd-row" style="justify-content:flex-end;">
                <a href="index.php" class="rd-btn rd-btn-ghost">Cancel</a>
                <button type="submit" class="rd-btn rd-btn-primary">Create student</button>
            </div>
        </form>
    </div>
<script>
(function () {
    function paintRadios(name) {
        document.querySelectorAll('input[name="' + name + '"]').forEach(function (r) { r.closest('label').classList.toggle('is-on', r.checked); });
    }
    document.querySelectorAll('.js-type').forEach(function (r) {
        r.addEventListener('change', function () {
            paintRadios('type');
            var kid = document.querySelector('.js-type[value="KID"]').checked;
            document.querySelectorAll('.js-kid').forEach(function (el) { el.hidden = !kid; });
        });
    });
    document.querySelectorAll('input[name="pay"]').forEach(function (r) { r.addEventListener('change', function () { paintRadios('pay'); }); });
    var ic = document.getElementById('ic'), hint = document.querySelector('.js-userhint'), un = document.getElementById('un');
    ic.addEventListener('input', function () {
        var u = ic.value.replace(/[^A-Za-z0-9]/g, '').toUpperCase();
        hint.textContent = un.value ? 'Using the username you typed.' : (u ? 'Username will be ' + u : 'Username will be the IC without dashes.');
    });
    var br = document.getElementById('br'), cl = document.getElementById('cl');
    function filterClasses() {
        Array.prototype.forEach.call(cl.options, function (o) {
            if (!o.value || o.value === '0') { return; }
            var ok = o.getAttribute('data-branch') === br.value || o.getAttribute('data-online') === '1';
            o.hidden = !ok; o.disabled = !ok;
            if (!ok && o.selected) { cl.value = '0'; }
        });
    }
    br.addEventListener('change', filterClasses); filterClasses();
})();
</script>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
