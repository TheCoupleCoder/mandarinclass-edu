<?php
// Set page title BEFORE header.php outputs <title> — determined from GET params.
// Line 175 later refines $pageTitle using the actual DB role for the <h1> heading.
if (isset($_GET['teacher_id']) && (int)$_GET['teacher_id'] > 0) {
    $pageTitle = 'View Teacher';
} elseif (isset($_GET['student_id']) && (int)$_GET['student_id'] > 0) {
    $pageTitle = 'View Student';
} elseif (isset($_GET['user_id']) && (int)$_GET['user_id'] > 0) {
    $pageTitle = 'View User';
} else {
    $pageTitle = 'My Profile';
}

require_once __DIR__ . '/../../includes/header.php';
require_login();

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$days  = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
$today = date('Y-m-d');
$studentOccTeachers = [];

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole   = current_user_role();
// Includes BRANCH_ADMIN: they reach this page from their own Users/Teachers/
// Students lists, so they must be able to open a profile. WHICH profiles they
// may open is a separate question, answered by require_user_branch_access()
// once the target is resolved below.
$isAdmin       = is_admin_role($currentRole);

/* -------------------------------------------------------------------------
   Resolve whose profile we're viewing.
   No params      => your own profile (any role).
   ?teacher_id / ?user_id => admin/super-admin viewing someone else.
   ?student_id    => admin/super-admin (any student), or a teacher viewing a
                      student at a branch they're assigned to (read-only).
------------------------------------------------------------------------- */
$viewTeacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
$viewStudentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
$viewUserId    = isset($_GET['user_id'])    ? (int)$_GET['user_id']    : 0;

$isSelf       = true;
$targetUserId = $currentUserId;
$backLink     = null;
$editLink     = null;
$editLabel    = '';

// A teacher may view (but not edit) a student's profile — scoped to students
// at a branch they're assigned to — for the same reason they can take
// attendance/assign a level for that student: they need the context, but
// account-level editing (username, email, address, ...) stays admin-only.
$currentTeacherId = null;
if ($currentRole === ROLE_TEACHER) {
    $tSelf = $pdo->prepare("SELECT id FROM teachers WHERE user_id = :uid LIMIT 1");
    $tSelf->execute(['uid' => $currentUserId]);
    $currentTeacherId = (int)$tSelf->fetchColumn() ?: null;
}
$isTeacherViewingStudent = ($currentRole === ROLE_TEACHER && $viewStudentId > 0 && $viewTeacherId === 0 && $viewUserId === 0);

if ($viewTeacherId > 0 || $viewStudentId > 0 || $viewUserId > 0) {
    if (!$isAdmin && !$isTeacherViewingStudent) {
        redirect('modules/account/profile.php'); // only staff may view others
    }

    if ($isTeacherViewingStudent) {
        if (!$currentTeacherId) {
            render_error_page('Teacher profile not found.', 404);
        }
        $inBranch = $pdo->prepare("
            SELECT 1 FROM student_branches sb
            INNER JOIN teacher_branches tb ON sb.branch_id = tb.branch_id
            WHERE sb.student_id = :sid AND tb.teacher_id = :tid
            LIMIT 1
        ");
        $inBranch->execute(['sid' => $viewStudentId, 'tid' => $currentTeacherId]);
        if (!$inBranch->fetchColumn()) {
            render_error_page('You are not assigned to this student\'s branch.', 403);
        }
    }

    if ($viewTeacherId > 0) {
        $r = $pdo->prepare("SELECT user_id FROM teachers WHERE id = :id LIMIT 1");
        $r->execute(['id' => $viewTeacherId]);
        $owner = $r->fetchColumn();
        if (!$owner) {
            redirect('modules/admin/teachers/index.php');
        }
        $targetUserId = (int)$owner;
        $backLink  = BASE_URL . '/modules/admin/teachers/index.php';
        $editLink  = BASE_URL . '/modules/admin/teachers/edit.php?id=' . $viewTeacherId;
        $editLabel = 'Edit Teacher';
    } elseif ($viewStudentId > 0) {
        $r = $pdo->prepare("SELECT user_id FROM students WHERE id = :id LIMIT 1");
        $r->execute(['id' => $viewStudentId]);
        $owner = $r->fetchColumn();
        if (!$owner) {
            redirect($isAdmin ? 'modules/admin/students/index.php' : 'modules/account/profile.php');
        }
        $targetUserId = (int)$owner;
        // Editing the account stays admin-only; a teacher gets a read view with
        // no Edit button and no admin-only Back link.
        $backLink  = $isAdmin ? BASE_URL . '/modules/admin/students/index.php' : null;
        $editLink  = $isAdmin ? BASE_URL . '/modules/admin/students/edit.php?id=' . $viewStudentId : null;
        $editLabel = 'Edit Student';
    } else {
        // Viewing by user id (e.g. from the Users list).
        $targetUserId = $viewUserId;
        $backLink  = BASE_URL . '/modules/admin/users/index.php';
        $editLink  = BASE_URL . '/modules/admin/users/edit.php?id=' . $viewUserId;
        $editLabel = 'Edit User';
    }

    // Viewing your own record falls back to the normal self view.
    $isSelf = ($targetUserId === $currentUserId);
}

ensure_user_address_columns($pdo); // city / state address columns

$userStmt = $pdo->prepare("
    SELECT id, username, full_name, email, " . access_home_role_sql('users.id') . " AS role, country,
           address1, address2, address3, address4, city, state, postcode,
           id_number, gender, mobile_number, date_of_birth,
           status, last_login, created_at, updated_at
    FROM users
    WHERE id = :id
    LIMIT 1
");
$userStmt->execute(['id' => $targetUserId]);
$user = $userStmt->fetch();

if (!$user) {
    redirect($isSelf ? 'index.php' : 'modules/admin/dashboard.php');
}

// Branch admin: may open a teacher's or student's profile only at their own
// branch. One check for all three entry params (?teacher_id / ?student_id /
// ?user_id), placed here because it needs the target's role, which only the
// row above carries. Viewing your own profile is always allowed — a branch
// admin's own account belongs to no branch in this sense.
if (!$isSelf) {
    require_user_branch_access($pdo, $user);
}

$role = $user['role'];

$teacherProfile    = null;
$studentProfile    = null;
$sessionsByDay     = array_fill_keys($days, []);
$scheduleCount     = 0;
$enrollmentHistory = [];

/* ---------------- Teacher data ---------------- */
if ($role === ROLE_TEACHER) {
    if (teacher_videos_enabled()) {
        ensure_teacher_video_columns($pdo); // DDL — so intro_video_* are present in t.*
    }
    $tStmt = $pdo->prepare("
        SELECT t.*, GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches
        FROM teachers t
        LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
        LEFT JOIN branches b ON tb.branch_id = b.id
        WHERE t.user_id = :user_id
        GROUP BY t.id
        LIMIT 1
    ");
    $tStmt->execute(['user_id' => $targetUserId]);
    $teacherProfile = $tStmt->fetch();

    if ($teacherProfile) {
        $sStmt = $pdo->prepare("
            SELECT cs.id AS session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_name, c.class_code, b.branch_name,
                   COUNT(sc.student_id) AS student_count
            FROM class_sessions cs
            INNER JOIN classes c  ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT  JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :teacher_id)
              AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            GROUP BY cs.id, cs.day_of_week, cs.start_time, cs.end_time, c.id, c.class_name, c.class_code, b.branch_name
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $sStmt->execute(['teacher_id' => $teacherProfile['id']]);
        foreach ($sStmt->fetchAll() as $s) {
            $sessionsByDay[$s['day_of_week']][] = $s;
            $scheduleCount++;
        }
    }
}

/* ---------------- Student data ---------------- */
if ($role === ROLE_STUDENT) {
    $stStmt = $pdo->prepare("
        SELECT s.*,
               GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
               GROUP_CONCAT(DISTINCT c.class_name  SEPARATOR ', ') AS classes
        FROM students s
        LEFT JOIN student_branches sb ON s.id = sb.student_id
        LEFT JOIN branches b ON sb.branch_id = b.id
        LEFT JOIN student_classes sc ON s.id = sc.student_id
        LEFT JOIN classes c ON sc.class_id = c.id
        WHERE s.user_id = :user_id
        GROUP BY s.id
        LIMIT 1
    ");
    $stStmt->execute(['user_id' => $targetUserId]);
    $studentProfile = $stStmt->fetch();

    if ($studentProfile) {
        $schStmt = $pdo->prepare("
            SELECT cs.id AS session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_name, c.class_code, b.branch_name,
                   u.full_name AS teacher_name
            FROM student_classes scx
            INNER JOIN classes c        ON scx.class_id = c.id
            INNER JOIN class_sessions cs ON c.id = cs.class_id
            INNER JOIN branches b       ON c.branch_id = b.id
            LEFT JOIN teachers t        ON c.teacher_id = t.id
            LEFT JOIN users u           ON t.user_id = u.id
            WHERE scx.student_id = :student_id AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $schStmt->execute(['student_id' => $studentProfile['id']]);
        $studentSchedule = $schStmt->fetchAll();
        foreach ($studentSchedule as $s) {
            $sessionsByDay[$s['day_of_week']][] = $s;
            $scheduleCount++;
        }

        // Who's actually confirmed to teach each occurrence this week — a takeover
        // can differ from the class's default teacher_name fetched above.
        ensure_class_session_teacher_assignments_table($pdo);
        $weekStartForSchedule = getSessionDateForSelectedWeek($today, 'MONDAY');
        $weekEndForSchedule   = date('Y-m-d', strtotime($weekStartForSchedule . ' +6 days'));
        $studentOccTeachers = get_session_teachers_for_range(
            $pdo,
            array_column($studentSchedule, 'session_id'),
            $weekStartForSchedule,
            $weekEndForSchedule
        );

        ensure_enrollment_history_table($pdo);
        $enrollmentHistory = get_enrollment_history($pdo, (int)$studentProfile['id']);
    }
}

/* ---------------- Current level (global — same at every branch) ---------------- */
// Editable by admin, or by the teacher already validated above as sharing a
// branch with this student — never by the student viewing their own profile
// (still shown there, read-only). Credits are global too — one balance per
// level, shown next to the level pill.
$currentLevel      = null;
$levelOptions      = [];
$levelPricesLow    = [];
$levelPricesHigh   = [];
$canManageLevel    = $studentProfile && !$isSelf && ($isAdmin || $currentRole === ROLE_TEACHER);
$canConvertCredits = can_convert_credits_on_promotion();

$studentDeposits = [];

if ($studentProfile) {
    ensure_packages_schema($pdo);
    ensure_credits_schema($pdo);
    ensure_student_levels_schema($pdo);
    ensure_deposits_schema($pdo);

    $currentLevel    = student_current_level($pdo, (int)$studentProfile['id']);
    $studentDeposits = student_deposits_for_student($pdo, (int)$studentProfile['id']);

    if ($canManageLevel) {
        $levelOptions = $pdo->query("
            SELECT l.id, l.name AS level_name, p.name AS programme_name
            FROM levels l
            INNER JOIN programmes p ON l.programme_id = p.id
            WHERE l.status = 'ACTIVE'
            ORDER BY p.name, l.sort_order, l.name
        ")->fetchAll();
        if ($canConvertCredits) {
            $levelPricesLow  = level_prices_map($pdo, 'MIN');
            $levelPricesHigh = level_prices_map($pdo, 'MAX');
        }
    }
}

$avatarFile   = get_user_avatar($pdo, $targetUserId);

// Teacher intro video (feature-gated). render_teacher_video() returns a sandboxed
// iframe for a YouTube/Vimeo link, a <video> tag for an uploaded file, or ''.
$videoFeatureOn   = teacher_videos_enabled();
$teacherIsPublic  = $teacherProfile ? ((int)($teacherProfile['is_public'] ?? 0) === 1) : false;
$teacherVideoHtml = ($teacherProfile && $videoFeatureOn)
    ? render_teacher_video($teacherProfile['intro_video_url'] ?? null, $teacherProfile['intro_video_file'] ?? null)
    : '';
// Show the section when there's a video to play, or (for a teacher viewing their
// own profile) a prompt to add one. Hidden entirely when the feature is off.
$showVideoSection = $teacherProfile && $videoFeatureOn && ($teacherVideoHtml !== '' || $isSelf);

$pageTitle = $isSelf ? 'My Profile' : ($role === ROLE_TEACHER ? 'View Teacher' : ($role === ROLE_STUDENT ? 'View Student' : 'View Profile'));

$cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1><?php echo e($pageTitle); ?></h1>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <div class="content-card">
            <div class="page-title-row">
                <div class="profile-identity">
                    <?php echo render_avatar($avatarFile, $user['full_name'], 'avatar-lg'); ?>
                    <div>
                        <h2 style="margin-bottom:4px;"><?php echo e($user['full_name']); ?></h2>
                        <p class="muted-text" style="margin:0 0 10px;">
                            <?php echo e($user['role']); ?> account profile
                        </p>
                        <?php if ($isSelf): ?>
                            <a href="<?php echo BASE_URL; ?>/modules/account/upload-avatar.php" class="btn-link">
                                <?php echo $avatarFile ? 'Change Photo' : 'Upload Photo'; ?>
                            </a>
                            <?php if ($avatarFile): ?>
                                <form method="post" action="<?php echo BASE_URL; ?>/modules/account/upload-avatar.php" style="display:inline;margin:0 0 0 8px;"
                                      onsubmit="return confirm('Remove your profile picture? Your initials will show instead.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="action" value="remove">
                                    <button type="submit" class="btn-link" style="background:none;border:0;padding:0;cursor:pointer;font:inherit;color:var(--danger);">Remove Photo</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="display:flex;gap:10px;">
                    <?php if ($isSelf): ?>
                        <?php if ($currentRole === ROLE_TEACHER && can_open('modules/account/edit-profile.php')): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php" class="btn-dark">Edit Profile</a>
                        <?php endif; ?>
                        <a href="<?php echo BASE_URL; ?>/modules/account/change-password.php" class="primary-btn">Change Password</a>
                    <?php else: ?>
                        <?php if ($editLink): ?>
                        <a href="<?php echo $editLink; ?>" class="btn-dark"><?php echo e($editLabel); ?></a>
                        <?php endif; ?>
                        <?php if ($backLink): ?>
                        <a href="<?php echo $backLink; ?>" class="primary-btn">Back</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dashboard-grid">
                <div class="dashboard-card">
                    <h3>Role</h3>
                    <div class="number number-md"><?php echo e($user['role']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Status</h3>
                    <div class="number number-md"><?php echo e($user['status']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Username</h3>
                    <div class="number number-md"><?php echo e($user['username']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Last Login</h3>
                    <div class="number number-sm"><?php echo e($user['last_login'] ?? '-'); ?></div>
                </div>
            </div>
        </div>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Current Level</h2>
            <p class="muted-text">This is the same level everywhere — it isn't set per branch.</p>

            <?php if ($currentLevel):
                $currentBalance = credit_balance($pdo, (int)$studentProfile['id'], (int)$currentLevel['level_id']); ?>
                <span class="pill pill-success level-pill"><?php echo e($currentLevel['programme_name'] . ' · ' . $currentLevel['level_name']); ?></span>
                <span class="pill <?php echo $currentBalance <= 0 ? 'pill-danger' : 'pill-success'; ?> level-pill"><?php echo $currentBalance; ?> credit<?php echo $currentBalance === 1 ? '' : 's'; ?></span>
            <?php else: ?>
                <span class="pill pill-warning level-pill">No level assigned</span>
            <?php endif; ?>

            <?php if ($canManageLevel): ?>
                <button type="button" class="level-edit-toggle" aria-expanded="false" aria-controls="level-edit-global">
                    <span aria-hidden="true">&#9998;</span> Change level
                </button>
                <div class="level-edit-row" id="level-edit-global" hidden>
                    <select class="level-assign-sel form-control"
                            data-student="<?php echo (int)$studentProfile['id']; ?>"
                            data-old-level-id="<?php echo $currentLevel ? (int)$currentLevel['level_id'] : ''; ?>"
                            data-old-level-label="<?php echo $currentLevel ? e($currentLevel['programme_name'] . ' · ' . $currentLevel['level_name']) : ''; ?>"
                            data-old-balance="<?php echo $currentLevel ? (int)($currentBalance ?? 0) : 0; ?>"
                            data-old-price-low="<?php echo ($currentLevel && isset($levelPricesLow[(int)$currentLevel['level_id']])) ? e($levelPricesLow[(int)$currentLevel['level_id']]) : ''; ?>"
                            data-old-price-high="<?php echo ($currentLevel && isset($levelPricesHigh[(int)$currentLevel['level_id']])) ? e($levelPricesHigh[(int)$currentLevel['level_id']]) : ''; ?>">
                        <option value="">— No level —</option>
                        <?php $curProg = null; foreach ($levelOptions as $lo):
                            if ($lo['programme_name'] !== $curProg):
                                if ($curProg !== null) echo '</optgroup>';
                                $curProg = $lo['programme_name'];
                                echo '<optgroup label="' . e($curProg) . '">';
                            endif;
                        ?>
                            <option value="<?php echo (int)$lo['id']; ?>"
                                    data-price-low="<?php echo isset($levelPricesLow[(int)$lo['id']]) ? e($levelPricesLow[(int)$lo['id']]) : ''; ?>"
                                    data-price-high="<?php echo isset($levelPricesHigh[(int)$lo['id']]) ? e($levelPricesHigh[(int)$lo['id']]) : ''; ?>"
                                    data-label="<?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?>"
                                    <?php echo ($currentLevel && (int)$currentLevel['level_id'] === (int)$lo['id']) ? 'selected' : ''; ?>>
                                <?php echo e($lo['level_name']); ?>
                            </option>
                        <?php endforeach; if ($curProg !== null) echo '</optgroup>'; ?>
                    </select>
                    <span class="level-assign-status muted-text"></span>
                </div>
                <p class="muted-text" style="margin-top:10px;">Changing this applies at every branch this student attends. <?php echo $canConvertCredits ? 'You\'ll be asked whether to convert the existing credit balance to the new level.' : 'It doesn\'t move existing credit balances between levels.'; ?></p>
            <?php endif; ?>
        </div>

        <?php if (!empty($studentDeposits)): ?>
        <div class="content-card">
            <h2>Deposit</h2>
            <p class="muted-text" style="margin-top:-4px;">Refundable deposits charged to this student, and whether they've been returned.</p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Deposit</th>
                        <th>Amount</th>
                        <th>Collected</th>
                        <th>Status</th>
                        <?php if ($isAdmin): ?><th></th><?php endif; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($studentDeposits as $dep): ?>
                        <tr>
                            <td data-label="Deposit"><?php echo e($dep['item_label'] ?: 'Deposit (refundable)'); ?></td>
                            <td data-label="Amount">RM<?php echo number_format((float)$dep['amount'], 2); ?></td>
                            <td data-label="Collected" style="white-space:nowrap;"><?php echo e(format_datetime_smart($dep['collected_at'])); ?></td>
                            <td data-label="Status">
                                <?php if ($dep['status'] === 'HELD'): ?>
                                    <span class="pill pill-warning">Held</span>
                                <?php else: ?>
                                    <span class="pill pill-neutral">Returned</span><br>
                                    <small style="color:var(--text-muted);">
                                        RM<?php echo number_format((float)$dep['returned_amount'], 2); ?> on <?php echo e(format_datetime_smart($dep['returned_at'])); ?>
                                    </small>
                                <?php endif; ?>
                            </td>
                            <?php if ($isAdmin): ?>
                            <td data-label="">
                                <?php if ($dep['status'] === 'HELD' && can('create', 'module_billing')): ?>
                                    <a href="<?php echo BASE_URL; ?>/modules/admin/billing/return-deposit.php?id=<?php echo (int)$dep['id']; ?>">Return</a>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <style>
            .level-pill { font-size:14px; padding:7px 16px; }
            .level-edit-toggle {
                background:none; border:1px dashed transparent; cursor:pointer; font:inherit;
                padding:3px 8px; border-radius:6px; color:var(--primary); margin-left:10px;
                font-size:12px; font-weight:600; display:inline-flex; align-items:center; gap:4px;
            }
            .level-edit-toggle:hover, .level-edit-toggle:focus-visible { border-color:var(--primary); background:var(--page-bg); outline:none; }
            .level-edit-row { display:flex; flex-direction:column; gap:6px; width:100%; max-width:360px; margin-top:10px; }
        </style>

        <?php if ($canManageLevel): ?>
        <script>window.LEVEL_PROMOTE_CAN_CONVERT = <?php echo $canConvertCredits ? 'true' : 'false'; ?>;</script>
        <script src="<?php echo BASE_URL; ?>/assets/js/level-promote.js"></script>
        <script>
        (function () {
            document.querySelectorAll('.level-edit-toggle').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var row = document.getElementById(btn.getAttribute('aria-controls'));
                    if (!row) { return; }
                    var willOpen = row.hidden;
                    row.hidden = !willOpen;
                    btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                    if (willOpen) {
                        var sel = row.querySelector('select');
                        if (sel) { sel.focus(); }
                    }
                });
            });

            var CSRF = '<?php echo e(csrf_token()); ?>';
            document.querySelectorAll('.level-assign-sel').forEach(function (sel) {
                var prev = sel.value;
                sel.addEventListener('change', function () {
                    var status = sel.closest('.level-edit-row').querySelector('.level-assign-status');
                    if (!sel.value) { sel.value = prev; return; }

                    window.levelPromoteConfirm(sel).then(function (choice) {
                        if (!choice) { sel.value = prev; return; }

                        var body = new FormData();
                        body.append('csrf_token', CSRF);
                        body.append('student_id', sel.getAttribute('data-student'));
                        body.append('level_id', sel.value);
                        if (choice.convert) {
                            body.append('convert', '1');
                            body.append('price_basis', choice.priceBasis || 'low');
                        }

                        sel.disabled = true;
                        if (status) { status.textContent = 'Saving…'; }
                        fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/promote-level.php', {
                            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                            .then(function (d) {
                                if (d && d.ok) {
                                    if (status) { status.textContent = 'Saved — reloading…'; }
                                    window.location.reload();
                                } else {
                                    sel.disabled = false;
                                    sel.value = prev;
                                    if (status) { status.textContent = (d && d.error) ? d.error : 'Could not save.'; }
                                }
                            })
                            .catch(function () {
                                sel.disabled = false;
                                sel.value = prev;
                                if (status) { status.textContent = 'Network error.'; }
                            });
                    });
                });
            });
        })();
        </script>
        <?php endif; ?>
        <?php endif; ?>

        <div class="content-card">
            <h2>Account Details</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Full Name</span>
                    <span class="detail-value"><?php echo e($user['full_name']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Username</span>
                    <span class="detail-value"><?php echo e($user['username']); ?></span>
                </div>
                <?php if (!$isTeacherViewingStudent): ?>
                <div class="detail-item">
                    <span class="detail-label">Email</span>
                    <span class="detail-value"><?php echo e($user['email']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Mobile Number</span>
                    <span class="detail-value"><?php echo e($user['mobile_number'] ?: '—'); ?></span>
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">Gender</span>
                    <span class="detail-value"><?php echo e($user['gender'] ?: '—'); ?></span>
                </div>
                <?php if (!$isTeacherViewingStudent): ?>
                <div class="detail-item">
                    <span class="detail-label">Date of Birth</span>
                    <span class="detail-value"><?php echo e($user['date_of_birth'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">ID Number</span>
                    <span class="detail-value"><?php echo e($user['id_number'] ?: '—'); ?></span>
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">Account Created</span>
                    <span class="detail-value"><?php echo e($user['created_at'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Last Updated</span>
                    <span class="detail-value"><?php echo e($user['updated_at'] ?: '—'); ?></span>
                </div>
            </div>
        </div>

        <?php if (!$isTeacherViewingStudent): ?>
        <div class="content-card">
            <h2>Address</h2>
            <div class="detail-grid">
                <?php if ($user['address1'] || $user['address2'] || $user['address3'] || $user['address4']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Street Address</span>
                    <span class="detail-value">
                        <?php
                        $lines = array_filter([$user['address1'], $user['address2'], $user['address3'], $user['address4']]);
                        echo e(implode(', ', $lines));
                        ?>
                    </span>
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">City</span>
                    <span class="detail-value"><?php echo e(($user['city'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">State</span>
                    <span class="detail-value"><?php echo e(($user['state'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Postcode</span>
                    <span class="detail-value"><?php echo e($user['postcode'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Country</span>
                    <span class="detail-value"><?php echo e($user['country'] ?: '—'); ?></span>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($teacherProfile): ?>
        <div class="content-card">
            <div class="rd-row rd-between" style="margin-bottom:12px;">
                <h2 style="margin:0;">Teacher Profile</h2>
                <div class="rd-row">
                    <?php if ($teacherIsPublic): ?>
                        <span class="rd-tag rd-tag-ok">Shown on the public website</span>
                        <a href="<?php echo BASE_URL; ?>/modules/public/teacher.php?id=<?php echo (int)$teacherProfile['id']; ?>" target="_blank" rel="noopener" class="rd-small"><?php echo $isSelf ? 'View my public page' : 'View public page'; ?> ↗</a>
                    <?php else: ?>
                        <span class="rd-tag rd-tag-bad">Hidden from the public website</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Employee Code</span>
                    <span class="detail-value"><?php echo e($teacherProfile['employee_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($teacherProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Specialization</span>
                    <span class="detail-value"><?php echo e($teacherProfile['specialization'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Years of Experience</span>
                    <span class="detail-value"><?php echo e($teacherProfile['years_of_experience']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Hourly Rate</span>
                    <span class="detail-value">RM<?php echo number_format((float)$teacherProfile['hourly_rate'], 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Join Date</span>
                    <span class="detail-value"><?php echo e($teacherProfile['join_date'] ?: '—'); ?></span>
                </div>
                <?php if ($teacherProfile['qualifications']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Qualifications</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['qualifications'])); ?></span>
                </div>
                <?php endif; ?>
                <?php if ($teacherProfile['biography']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Biography</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['biography'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($showVideoSection): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Intro Video</h2>
                    <p class="muted-text" style="margin:0;">A short self-introduction video.</p>
                </div>
            </div>

            <?php if ($teacherVideoHtml !== ''): ?>
                <div style="max-width:760px;margin-top:6px;">
                    <?php echo $teacherVideoHtml; ?>
                </div>
                <?php if ($isSelf && !$teacherIsPublic && can_open('modules/account/edit-profile.php')): ?>
                    <p class="muted-text" style="margin-top:12px;">
                        This video appears on your public profile only when “Show on public directory” is enabled.
                        <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php">Edit profile</a>
                    </p>
                <?php endif; ?>
            <?php else: ?>
                <p class="muted-text">
                    You haven't added an intro video yet.
                    <?php if (can_open('modules/account/edit-profile.php')): ?><a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php">Add one in Edit Profile</a>.<?php endif; ?>
                </p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Student Profile</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Student Code</span>
                    <span class="detail-value"><?php echo e($studentProfile['student_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Learner Type</span>
                    <span class="detail-value"><?php echo e(learner_type_label($studentProfile['learner_type'] ?? null, '—')); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Enrollment Date</span>
                    <span class="detail-value"><?php echo e($studentProfile['enrollment_date'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($studentProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Classes</span>
                    <span class="detail-value"><?php echo e($studentProfile['classes'] ?: '—'); ?></span>
                </div>
                <?php if ($studentProfile['remarks']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Remarks</span>
                    <span class="detail-value"><?php echo nl2br(e($studentProfile['remarks'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($teacherProfile || $studentProfile): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Weekly Schedule</h2>
                    <p class="muted-text">Active class sessions <?php echo $studentProfile ? 'this student is enrolled in' : 'assigned to this teacher'; ?>.</p>
                </div>
                <span class="pill pill-success"><?php echo $scheduleCount; ?> session<?php echo $scheduleCount !== 1 ? 's' : ''; ?></span>
            </div>

            <?php if ($scheduleCount === 0): ?>
                <div class="kanban-empty">No active class sessions.</div>
            <?php else: ?>
                <?php $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s)); ?>
                <div class="kanban-board">
                    <?php foreach ($activeDays as $day => $sessions): ?>
                    <div class="kanban-col">
                        <div class="kanban-col-header">
                            <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                            <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                        </div>

                        <?php foreach ($sessions as $s): ?>
                        <?php
                            $accentColor = $cardColors[$s['class_id'] % count($cardColors)];
                            $occTeacherName = null;
                            if ($studentProfile) {
                                $occDate = getSessionDateForSelectedWeek($today, $day);
                                $occTeacherName = session_teacher_names($studentOccTeachers[$s['session_id'] . '|' . $occDate] ?? []) ?: null;
                            }
                        ?>
                        <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                            <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                            <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
                            <div class="kanban-card-footer">
                                <span class="kanban-card-time">
                                    <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                </span>
                                <span class="kanban-card-students">
                                    <?php if ($studentProfile): ?>
                                        <?php if ($occTeacherName): ?>
                                            <?php echo e($occTeacherName); ?>
                                        <?php else: ?>
                                            <?php echo e($s['teacher_name'] ?? '—'); ?>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Enrollment History</h2>
            <p class="muted-text" style="margin-bottom:18px;">
                Every period this student was enrolled in a class. An open period (no end date) means they are currently enrolled.
            </p>

            <?php if (empty($enrollmentHistory)): ?>
                <p class="muted-text">No enrollment history recorded.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Class</th>
                            <th>Branch</th>
                            <th>Joined</th>
                            <th>Left</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrollmentHistory as $period): ?>
                            <tr>
                                <td data-label="Class">
                                    <?php echo e($period['class_name']); ?>
                                    <br><small><?php echo e($period['class_code']); ?></small>
                                </td>
                                <td data-label="Branch"><?php echo e($period['branch_name']); ?></td>
                                <td data-label="Joined"><?php echo e(date('Y-m-d H:i', strtotime($period['start_date']))); ?></td>
                                <td data-label="Left"><?php echo e($period['end_date'] ? date('Y-m-d H:i', strtotime($period['end_date'])) : '—'); ?></td>
                                <td data-label="Status">
                                    <?php if ($period['end_date'] === null): ?>
                                        <span class="pill pill-success">Active</span>
                                    <?php else: ?>
                                        <span class="pill pill-neutral">Ended</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
