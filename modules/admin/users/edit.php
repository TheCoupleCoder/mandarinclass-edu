<?php
$pageTitle = 'Edit User';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('edit', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_user_address_columns($pdo); // city / state address columns
ensure_user_branch_column($pdo);   // users.branch_id — the branch a BRANCH_ADMIN manages
ensure_student_learner_type_column($pdo); // students.learner_type — Adult / Kid

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT users.*, " . access_home_role_sql('users.id') . " AS home_role FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}
$user['role'] = (string)$user['home_role']; // main role (user_roles), phase 5

// Branch admin: only the teachers and students of their own branch — never an
// admin-tier account, and never someone from another branch.
require_user_branch_access($pdo, $user);

// The role profile (student/teacher) shown is based on the account's current role.
$role      = $user['role'];
$isStudent = ($role === ROLE_STUDENT);
$isTeacher = ($role === ROLE_TEACHER);
// A branch admin account is pinned to exactly one branch, on the account row
// itself, rather than through student_branches / teacher_branches. The picker
// also shows when the form is being submitted as a promotion INTO the role, so
// the branch can be chosen in the same save rather than a second one.
$editsBranchAdmin = ($role === ROLE_BRANCH_ADMIN)
    || (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN);
$adminBranches = $editsBranchAdmin ? selectable_branches($pdo) : [];
// The branch(es) this branch manager manages today (one or several).
$currentAdminBranchIds = ($role === ROLE_BRANCH_ADMIN) ? branch_admin_branch_ids($pdo, $id) : [];

$branches          = [];
$student           = null;
$teacher           = null;
$assignedBranchIds = [];
$videosEnabled     = false;

if ($isStudent || $isTeacher) {
    $branches = $pdo->query("
        SELECT id, branch_code, branch_name
        FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name ASC
    ")->fetchAll();
}

if ($isStudent) {
    $rs = $pdo->prepare("SELECT * FROM students WHERE user_id = :uid LIMIT 1");
    $rs->execute(['uid' => $id]);
    $student = $rs->fetch();
    if ($student) {
        $ab = $pdo->prepare("SELECT branch_id FROM student_branches WHERE student_id = :sid");
        $ab->execute(['sid' => $student['id']]);
        $assignedBranchIds = array_column($ab->fetchAll(), 'branch_id');
    }
}

if ($isTeacher) {
    ensure_teacher_video_columns($pdo); // DDL — outside any transaction
    $videosEnabled = teacher_videos_enabled();
    $rt = $pdo->prepare("SELECT * FROM teachers WHERE user_id = :uid LIMIT 1");
    $rt->execute(['uid' => $id]);
    $teacher = $rt->fetch();
    if ($teacher) {
        $ab = $pdo->prepare("SELECT branch_id FROM teacher_branches WHERE teacher_id = :tid");
        $ab->execute(['tid' => $teacher['id']]);
        $assignedBranchIds = array_column($ab->fetchAll(), 'branch_id');
    }
}

// Only edit the profile record if it actually exists for this account.
$hasStudent = $isStudent && $student;
$hasTeacher = $isTeacher && $teacher;

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $allowedRoles = available_user_roles($user['role']);
    $branchIds    = $_POST['branch_ids'] ?? [];

    // A branch admin sees only their own branch in the picker, so accepting
    // what they post would silently strip this person's other branches. Keep
    // the assignment exactly as it is — reassignment is a head-office decision.
    if (is_branch_scoped()) {
        $branchIds = $assignedBranchIds;
    }

    // Which branch a BRANCH_ADMIN manages. Kept as-is unless the form actually
    // offered the picker (i.e. the account is a branch admin).
    // Several branches allowed (tick boxes); users.branch_id keeps the first.
    $adminBranchIds = [];
    if (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN) {
        $adminBranchIds = isset($_POST['admin_branch_picker'])
            ? array_values(array_unique(array_filter(array_map('intval', (array)($_POST['admin_branch_ids'] ?? [])))))
            : $currentAdminBranchIds;
        sort($adminBranchIds);
    }
    $adminBranchId = $adminBranchIds[0] ?? null;

    if (!in_array($_POST['role'] ?? '', $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } elseif (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN && !$adminBranchIds) {
        $error = 'Please choose the branch(es) this Branch Admin manages.';
    } elseif (array_filter($adminBranchIds, fn($b) => !can_access_branch($b)
        || !in_array($b, array_map('intval', $pdo->query("SELECT id FROM branches")->fetchAll(PDO::FETCH_COLUMN)), true))) {
        $error = 'Please choose managed branches from the list.';
    } elseif ($hasStudent && strtoupper(trim($_POST['student_code'] ?? '')) === '') {
        $error = 'Student code is required.';
    } elseif ($hasTeacher && strtoupper(trim($_POST['employee_code'] ?? '')) === '') {
        $error = 'Employee code is required.';
    } elseif (($hasStudent || $hasTeacher) && empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } elseif (array_diff(array_map('intval', (array)$branchIds), array_map('intval', $pdo->query("SELECT id FROM branches")->fetchAll(PDO::FETCH_COLUMN)))) {
        // Any real branch (an inactive one the person already has may stay).
        $error = 'Please choose branches from the list.';
    }

    // Teacher intro video (hybrid: link OR upload). Resolve before the DB write.
    $newVideoUrl       = $hasTeacher ? $teacher['intro_video_url']  : null;
    $newVideoFile      = $hasTeacher ? $teacher['intro_video_file'] : null;
    $videoFileToDelete = null;

    if ($error === '' && $hasTeacher && $videosEnabled) {
        $submittedUrl = trim($_POST['intro_video_url'] ?? '');
        $hasUpload    = isset($_FILES['intro_video_file'])
            && (($_FILES['intro_video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

        if (isset($_POST['remove_video'])) {
            $videoFileToDelete = $teacher['intro_video_file'];
            $newVideoUrl  = null;
            $newVideoFile = null;
        } elseif ($hasUpload) {
            try {
                $newVideoFile      = save_teacher_video_upload($_FILES['intro_video_file'], (int)$teacher['id']);
                $newVideoUrl       = null;
                $videoFileToDelete = $teacher['intro_video_file'];
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        } elseif ($submittedUrl !== '') {
            if (!teacher_video_url_is_valid($submittedUrl)) {
                $error = 'Enter a valid YouTube or Vimeo link, or upload a file instead.';
            } else {
                $newVideoUrl       = $submittedUrl;
                $newVideoFile      = null;
                $videoFileToDelete = $teacher['intro_video_file'];
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            // 1) Account (users table).
            $pdo->prepare("
                UPDATE users
                SET username = :username, email = :email, full_name = :full_name,
                    status = :status, gender = :gender,
                    date_of_birth = :date_of_birth, id_number = :id_number,
                    mobile_number = :mobile_number, address1 = :address1, address2 = :address2,
                    address3 = :address3, address4 = :address4, city = :city, state = :state,
                    postcode = :postcode, country = :country, branch_id = :branch_id
                WHERE id = :id
            ")->execute([
                'username'      => trim($_POST['username']),
                'email'         => trim($_POST['email']),
                'full_name'     => trim($_POST['full_name']),
                'status'        => $_POST['status'],
                'gender'        => $_POST['gender'] ?: null,
                'date_of_birth' => $_POST['date_of_birth'] ?: null,
                'id_number'     => trim($_POST['id_number'] ?? ''),
                'mobile_number' => trim($_POST['mobile_number'] ?? ''),
                'address1'      => trim($_POST['address1'] ?? ''),
                'address2'      => trim($_POST['address2'] ?? ''),
                'address3'      => trim($_POST['address3'] ?? ''),
                'address4'      => trim($_POST['address4'] ?? ''),
                'city'          => trim($_POST['city'] ?? ''),
                'state'         => trim($_POST['state'] ?? ''),
                'postcode'      => trim($_POST['postcode'] ?? ''),
                'country'       => trim($_POST['country'] ?? ''),
                // Only a BRANCH_ADMIN carries a branch on the account itself;
                // any other role clears it.
                'branch_id'     => $adminBranchId,
                'id'            => $id,
            ]);

            // Main role lives in user_roles (phase 5); this also keeps the old
            // users.role column in step while it exists.
            if ($_POST['role'] !== $user['role']) {
                access_set_home_role($pdo, $id, $_POST['role']);
            }
            // A branch manager's branches (after the main role is in place).
            if ($_POST['role'] === ROLE_BRANCH_ADMIN) {
                set_branch_admin_branches($pdo, $id, $adminBranchIds);
            }

            // 2) Student record + branches.
            if ($hasStudent) {
                $pdo->prepare("
                    UPDATE students
                    SET student_code = :code, learner_type = :learner_type, enrollment_date = :enr,
                        status = :status, remarks = :remarks
                    WHERE id = :sid
                ")->execute([
                    'code'    => strtoupper(trim($_POST['student_code'])),
                    'learner_type' => learner_type_from_input($_POST['learner_type'] ?? ''),
                    'enr'     => $_POST['enrollment_date'] !== '' ? $_POST['enrollment_date'] : null,
                    'status'  => $_POST['student_status'] ?? 'ACTIVE',
                    'remarks' => trim($_POST['remarks'] ?? ''),
                    'sid'     => $student['id'],
                ]);

                $pdo->prepare("DELETE FROM student_branches WHERE student_id = :sid")->execute(['sid' => $student['id']]);
                $insB = $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)");
                foreach ($branchIds as $bid) {
                    $insB->execute(['s' => $student['id'], 'b' => (int)$bid]);
                }
            }

            // 3) Teacher record + branches (+ video).
            if ($hasTeacher) {
                $pdo->prepare("
                    UPDATE teachers
                    SET employee_code = :code, biography = :bio, qualifications = :qual,
                        years_of_experience = :yrs, specialization = :spec, hourly_rate = :rate,
                        join_date = :join, status = :status, is_public = :pub,
                        intro_video_url = :vurl, intro_video_file = :vfile
                    WHERE id = :tid
                ")->execute([
                    'code'   => strtoupper(trim($_POST['employee_code'])),
                    'bio'    => trim($_POST['biography'] ?? ''),
                    'qual'   => trim($_POST['qualifications'] ?? ''),
                    'yrs'    => (int)($_POST['years_of_experience'] ?? 0),
                    'spec'   => trim($_POST['specialization'] ?? ''),
                    'rate'   => $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null,
                    'join'   => $_POST['join_date'] !== '' ? $_POST['join_date'] : null,
                    'status' => $_POST['teacher_status'] ?? 'ACTIVE',
                    'pub'    => isset($_POST['is_public']) ? 1 : 0,
                    'vurl'   => $newVideoUrl,
                    'vfile'  => $newVideoFile,
                    'tid'    => $teacher['id'],
                ]);

                $pdo->prepare("DELETE FROM teacher_branches WHERE teacher_id = :tid")->execute(['tid' => $teacher['id']]);
                $insB = $pdo->prepare("INSERT INTO teacher_branches (teacher_id, branch_id) VALUES (:t, :b)");
                foreach ($branchIds as $bid) {
                    $insB->execute(['t' => $teacher['id'], 'b' => (int)$bid]);
                }
            }

            $pdo->commit();

            if ($videoFileToDelete && $videoFileToDelete !== $newVideoFile) {
                delete_teacher_video_file($videoFileToDelete);
            }

            $userChanges = audit_changes($user, [
                'full_name' => trim($_POST['full_name']), 'username' => trim($_POST['username']),
                'email' => trim($_POST['email']), 'status' => $_POST['status'],
                'mobile_number' => trim($_POST['mobile_number'] ?? ''), 'gender' => $_POST['gender'] ?: null,
                'date_of_birth' => $_POST['date_of_birth'] ?: null,
                'address1' => trim($_POST['address1'] ?? ''), 'city' => trim($_POST['city'] ?? ''),
                'state' => trim($_POST['state'] ?? ''), 'postcode' => trim($_POST['postcode'] ?? ''),
            ], [
                'full_name' => 'Name', 'username' => 'Username', 'email' => 'Email',
                'status' => ['Account', 'audit_words'], 'mobile_number' => 'Mobile', 'gender' => ['Gender', 'audit_words'],
                'date_of_birth' => 'Date of birth',
                'address1' => 'Address', 'city' => 'City', 'state' => 'State', 'postcode' => 'Postcode',
            ]);
            // The ID number itself stays out of the log; only that it changed.
            if ((string)($user['id_number'] ?? '') !== trim($_POST['id_number'] ?? '')) {
                $userChanges[] = ['ID number', '(hidden)', 'changed'];
            }
            if (audit_branch_names($pdo, $currentAdminBranchIds) !== audit_branch_names($pdo, $adminBranchIds)) {
                $userChanges[] = ['Manages branches', audit_branch_names($pdo, $currentAdminBranchIds), audit_branch_names($pdo, $adminBranchIds)];
            }
            $oldRole = (string)($user['home_role'] ?? $user['role'] ?? '');
            if ($_POST['role'] !== $oldRole) {
                $userChanges[] = ['Main role', audit_words($oldRole), audit_words($_POST['role'])];
            }
            if (($hasStudent || $hasTeacher)
                && audit_branch_names($pdo, $assignedBranchIds ?? []) !== audit_branch_names($pdo, (array)$branchIds)) {
                $userChanges[] = ['Branches', audit_branch_names($pdo, $assignedBranchIds ?? []), audit_branch_names($pdo, (array)$branchIds)];
            }
            if ($hasStudent) {
                $userChanges = array_merge($userChanges, audit_changes($student, [
                    'student_code' => strtoupper(trim($_POST['student_code'])),
                    'status' => $_POST['student_status'] ?? 'ACTIVE',
                    'learner_type' => learner_type_from_input($_POST['learner_type'] ?? ''),
                    'remarks' => trim($_POST['remarks'] ?? ''),
                ], [
                    'student_code' => 'Student code', 'status' => ['Student status', 'audit_words'],
                    'learner_type' => ['Learner type', 'audit_words'], 'remarks' => 'Remarks',
                ]));
            }
            if ($hasTeacher) {
                $userChanges = array_merge($userChanges, audit_changes($teacher, [
                    'employee_code' => strtoupper(trim($_POST['employee_code'])),
                    'hourly_rate' => $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null,
                    'status' => $_POST['teacher_status'] ?? 'ACTIVE',
                    'is_public' => isset($_POST['is_public']) ? 1 : 0,
                    'specialization' => trim($_POST['specialization'] ?? ''),
                ], [
                    'employee_code' => 'Staff code', 'hourly_rate' => ['Hourly rate', 'audit_money'],
                    'status' => ['Teacher status', 'audit_words'], 'is_public' => ['Shown on website', 'audit_yesno'],
                    'specialization' => 'Teaches',
                ]));
            }
            audit_log('UPDATE_USER', 'USERS', 'Edited the account of ' . trim($_POST['full_name'])
                . ($userChanges ? '' : ' (nothing changed)'), [
                'entity' => ['user', $id, trim($_POST['full_name'])],
                'changes' => $userChanges,
            ]);
            redirect('modules/admin/users/index.php');
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to update. A code or email may already be in use.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Users', 'href' => BASE_URL . '/modules/admin/users/index.php'],
                ['label' => $user['full_name']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Edit User</h1>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error"><?php echo e($error); ?></div>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <details class="form-section" open>
                    <summary>Account</summary>

                <label>Role</label>
                <select name="role" required class="form-control">
                    <?php foreach (available_user_roles($user['role']) as $r): ?>
                        <option value="<?php echo e($r); ?>" <?php echo $user['role'] === $r ? 'selected' : ''; ?>>
                            <?php echo e(role_label($r)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="muted-text" style="margin:4px 0 16px;">
                    What they can open and do.
                    <?php if (access_can_assign_roles()): ?>Does two jobs? Give a <a href="#roles">second role</a> at the bottom of this page.<?php endif; ?>
                </p>

                <?php if ($editsBranchAdmin): ?>
                <label>Managed Branches * <span class="muted-text">(tick one or more)</span></label>
                <?php $pickedAdmin = array_map('intval', isset($_POST['admin_branch_picker']) ? (array)($_POST['admin_branch_ids'] ?? []) : $currentAdminBranchIds); ?>
                <input type="hidden" name="admin_branch_picker" value="1">
                <div style="display:flex;flex-wrap:wrap;gap:4px 16px;margin-bottom:4px;">
                    <?php foreach ($adminBranches as $ab): ?>
                        <label style="font-weight:normal;display:inline-flex;align-items:center;gap:6px;">
                            <input type="checkbox" name="admin_branch_ids[]" value="<?php echo (int)$ab['id']; ?>"
                                <?php echo in_array((int)$ab['id'], $pickedAdmin, true) ? 'checked' : ''; ?>>
                            <?php echo e($ab['branch_name']); ?> (<?php echo e($ab['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>
                <p class="muted-text" style="margin:4px 0 16px;">
                    This Branch Admin sees and manages only the ticked branches — other branches' students,
                    classes, attendance and billing stay out of reach.
                </p>
                <?php endif; ?>

                <label>Account Status</label>
                <select name="status" required class="form-control">
                    <?php foreach (['ACTIVE', 'INACTIVE', 'SUSPENDED'] as $s): ?>
                        <option value="<?php echo $s; ?>" <?php echo $user['status'] === $s ? 'selected' : ''; ?>><?php echo $s; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Username</label>
                <input name="username" value="<?php echo e($user['username']); ?>" required class="form-control">

                <label>Email</label>
                <input type="email" name="email" value="<?php echo e($user['email']); ?>" required class="form-control">
                </details>

                <details class="form-section" open>
                    <summary>Personal Information</summary>

                <label>Full Name</label>
                <input name="full_name" value="<?php echo e($user['full_name']); ?>" required class="form-control">

                <label>Gender</label>
                <select name="gender" class="form-control">
                    <option value="">-- Select Gender --</option>
                    <?php foreach (['MALE', 'FEMALE', 'OTHER'] as $g): ?>
                        <option value="<?php echo $g; ?>" <?php echo $user['gender'] === $g ? 'selected' : ''; ?>><?php echo $g; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Date of Birth</label>
                <input type="date" name="date_of_birth" value="<?php echo e($user['date_of_birth']); ?>" class="form-control">

                <label>ID Number</label>
                <input name="id_number" value="<?php echo e($user['id_number']); ?>" class="form-control">

                <label>Mobile Number</label>
                <input name="mobile_number" value="<?php echo e($user['mobile_number']); ?>" class="form-control">
                </details>

                <?php if ($hasStudent): ?>
                <details class="form-section" open>
                    <summary>Student Details</summary>

                <label>Student Code *</label>
                <input name="student_code" value="<?php echo e($student['student_code']); ?>" required class="form-control">

                <label>Learner Type</label>
                <select name="learner_type" class="form-control">
                    <option value="">— Not set —</option>
                    <?php foreach (learner_type_options() as $ltValue => $ltLabel): ?>
                        <option value="<?php echo e($ltValue); ?>" <?php echo ($student['learner_type'] ?? null) === $ltValue ? 'selected' : ''; ?>><?php echo e($ltLabel); ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Enrollment Date</label>
                <input type="date" name="enrollment_date" value="<?php echo e($student['enrollment_date']); ?>" class="form-control">

                <label>Student Status</label>
                <select name="student_status" class="form-control">
                    <option value="ACTIVE"   <?php echo $student['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $student['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label>Branches *</label>
                <div class="checkbox-group">
                    <?php foreach ($branches as $branch): ?>
                        <label class="checkbox-item">
                            <input type="checkbox" name="branch_ids[]" value="<?php echo e($branch['id']); ?>"
                                <?php echo in_array($branch['id'], $assignedBranchIds) ? 'checked' : ''; ?>
                                <?php echo is_branch_scoped() ? 'disabled' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if (is_branch_scoped()): ?>
                    <p class="muted-text" style="margin:4px 0 16px;">
                        Branch assignment is managed by head office — saving this form leaves it unchanged.
                    </p>
                <?php endif; ?>

                <label>Classes</label>
                <p class="muted-text" style="margin:4px 0 16px;">
                    Class enrolment is managed on its own page.
                    <a href="<?php echo BASE_URL; ?>/modules/admin/students/classes.php?student_id=<?php echo e($student['id']); ?>">Manage classes →</a>
                </p>

                <label>Remarks</label>
                <textarea name="remarks" rows="4" class="form-control-lg"><?php echo e($student['remarks']); ?></textarea>
                </details>
                <?php endif; ?>

                <?php if ($hasTeacher): ?>
                <details class="form-section" open>
                    <summary>Teacher Details</summary>

                <label>Employee Code *</label>
                <input name="employee_code" value="<?php echo e($teacher['employee_code']); ?>" required class="form-control">

                <label>Branches *</label>
                <div class="checkbox-group">
                    <?php foreach ($branches as $branch): ?>
                        <label class="checkbox-item">
                            <input type="checkbox" name="branch_ids[]" value="<?php echo e($branch['id']); ?>"
                                <?php echo in_array($branch['id'], $assignedBranchIds) ? 'checked' : ''; ?>
                                <?php echo is_branch_scoped() ? 'disabled' : ''; ?>>
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if (is_branch_scoped()): ?>
                    <p class="muted-text" style="margin:4px 0 16px;">
                        Branch assignment is managed by head office — saving this form leaves it unchanged.
                    </p>
                <?php endif; ?>

                <label>Specialization</label>
                <input name="specialization" value="<?php echo e($teacher['specialization']); ?>" class="form-control">

                <label>Years of Experience</label>
                <input type="number" name="years_of_experience" min="0" value="<?php echo e($teacher['years_of_experience']); ?>" class="form-control">

                <label>Hourly Rate</label>
                <input type="number" step="0.01" name="hourly_rate" value="<?php echo e($teacher['hourly_rate']); ?>" class="form-control">

                <label>Join Date</label>
                <input type="date" name="join_date" value="<?php echo e($teacher['join_date']); ?>" class="form-control">

                <label>Teacher Status</label>
                <select name="teacher_status" class="form-control">
                    <option value="ACTIVE"   <?php echo $teacher['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $teacher['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;margin-top:12px;">
                    <input type="checkbox" name="is_public" value="1" <?php echo !empty($teacher['is_public']) ? 'checked' : ''; ?>>
                    Show this teacher on the public website
                </label>

                <label>Qualifications</label>
                <textarea name="qualifications" rows="4" class="form-control"><?php echo e($teacher['qualifications']); ?></textarea>

                <label>Biography</label>
                <textarea name="biography" rows="5" class="form-control-lg"><?php echo e($teacher['biography']); ?></textarea>

                <?php if ($videosEnabled): ?>
                <label>Introduction Video</label>
                <p class="muted-text" style="margin:0 0 10px;">
                    Self-introduction video. Paste a YouTube or Vimeo link, or upload a file
                    (MP4 / WebM, max 50&nbsp;MB). For longer videos, use a link.
                </p>

                <?php $currentVideo = render_teacher_video($teacher['intro_video_url'] ?? null, $teacher['intro_video_file'] ?? null); ?>
                <?php if ($currentVideo !== ''): ?>
                    <div style="max-width:480px;margin-bottom:12px;"><?php echo $currentVideo; ?></div>
                    <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;margin-bottom:14px;">
                        <input type="checkbox" name="remove_video" value="1">
                        Remove current video
                    </label>
                <?php endif; ?>

                <input type="url" name="intro_video_url" class="form-control"
                       placeholder="https://youtu.be/... (YouTube or Vimeo link)"
                       value="<?php echo e($teacher['intro_video_url'] ?? ''); ?>">
                <input type="file" name="intro_video_file" accept="video/mp4,video/webm" class="form-control" style="margin-top:10px;">
                <p class="muted-text" style="margin-top:6px;font-size:13px;">
                    Uploading a file replaces any existing video and clears the link.
                </p>
                <?php endif; ?>
                </details>
                <?php endif; ?>

                <details class="form-section" open>
                    <summary>Address</summary>

                <label>Address 1</label>
                <input name="address1" value="<?php echo e($user['address1']); ?>" class="form-control">

                <label>Address 2</label>
                <input name="address2" value="<?php echo e($user['address2']); ?>" class="form-control">

                <label>Address 3</label>
                <input name="address3" value="<?php echo e($user['address3']); ?>" class="form-control">

                <label>Address 4</label>
                <input name="address4" value="<?php echo e($user['address4']); ?>" class="form-control">

                <label>City</label>
                <input name="city" value="<?php echo e($user['city'] ?? ''); ?>" class="form-control">

                <label>State</label>
                <input name="state" value="<?php echo e($user['state'] ?? ''); ?>" class="form-control">

                <label>Postcode</label>
                <input name="postcode" value="<?php echo e($user['postcode']); ?>" class="form-control">

                <label>Country</label>
                <input name="country" value="<?php echo e($user['country']); ?>" class="form-control-lg">
                </details>

                <button type="submit" class="primary-btn">Update User</button>
                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>

        <?php if (access_can_assign_roles()):
            // Permission redesign, phase 4: extra roles (one per portal).
            $extraRoles   = access_user_extra_roles($pdo, (int)$user['id']);
            $canGive      = access_assignable_roles($pdo, $user);
            $branchIdsOk  = access_assignable_branch_ids();
            $branchOpts   = $pdo->query("SELECT id, branch_name FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name")->fetchAll();
            if ($branchIdsOk !== null) {
                $branchOpts = array_values(array_filter($branchOpts, fn($b) => in_array((int)$b['id'], $branchIdsOk, true)));
            }
            $branchNames  = array_column($pdo->query("SELECT id, branch_name FROM branches")->fetchAll(), 'branch_name', 'id');
            $guardMsg     = access_assignment_guard($user);
            ?>
        <div class="content-card rd-stack" id="roles" style="margin-top:18px;">
            <?php flash_render(); ?>
            <div>
                <h2 class="rd-h2">Roles</h2>
                <div class="rd-sub">For someone who does two jobs, for example a teacher who also works at the front desk.
                    They switch between the two from their menu.</div>
            </div>
            <style>
            @media (max-width: 768px) {
                .ur-roles td::before { display:none !important; content:none !important; }
                .ur-roles tbody tr { padding:10px 14px; }
                .ur-roles td { display:block !important; padding:0 !important; border:none !important; background:none !important; }
                .ur-roles td.ur-k { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; margin-bottom:2px; }
                .ur-roles td:empty { display:none !important; }
                .ur-roles td.ur-act { margin-top:8px; text-align:left !important; }
                #roles .rd-row > .rd-field { flex:1 1 100%; }
            }
            </style>
            <table class="rd-table ur-roles" style="width:100%;">
                <tbody>
                    <tr>
                        <td style="width:120px;" class="rd-muted ur-k">Role</td>
                        <td><strong><?php echo e(role_label($user['role'])); ?></strong>
                            <div class="rd-muted rd-small">Change it under Account, at the top of this page.</div></td>
                        <td class="is-blank"></td>
                    </tr>
                    <?php foreach ($extraRoles as $x): ?>
                    <tr>
                        <td class="rd-muted ur-k">Second role</td>
                        <td><strong><?php echo e($x['name']); ?></strong>
                            <div class="rd-muted rd-small">
                                <?php if ($x['portal'] === 'office'): ?>
                                    Office staff · <?php echo $x['branch_rule'] === 'all' ? 'every branch' : e(implode(', ', array_map(fn($b) => $branchNames[$b] ?? ('#' . $b), $x['branch_ids'])) ?: 'no branch'); ?>
                                <?php elseif ($x['portal'] === 'teacher'): ?>
                                    Teachers · their own teaching branches
                                <?php endif; ?>
                            </div></td>
                        <td class="ur-act" style="text-align:right;">
                            <?php if ($guardMsg === ''): ?>
                            <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/users/roles.php" style="display:inline;margin:0;"
                                  onsubmit="return confirm('Take the <?php echo e(addslashes($x['name'])); ?> role away?');">
                                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                <input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>">
                                <input type="hidden" name="user_role_id" value="<?php echo (int)$x['user_role_id']; ?>">
                                <button class="rd-btn rd-btn-ghost rd-btn-sm" name="action" value="remove">Remove</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($guardMsg !== ''): ?>
                <div class="rd-muted rd-small"><?php echo e($guardMsg); ?></div>
            <?php elseif (!$canGive): ?>
                <div class="rd-muted rd-small">There's no second role you can give this person. A second role must be for the other side (office or teaching),
                    a teaching role needs a teacher profile, and you can't give a role with more access than your own.</div>
            <?php else: ?>
                <form method="post" action="<?php echo BASE_URL; ?>/modules/admin/users/roles.php" class="rd-row" style="align-items:flex-end;">
                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                    <input type="hidden" name="user_id" value="<?php echo (int)$user['id']; ?>">
                    <div class="rd-field" style="min-width:220px;">
                        <label for="addRole">Give a second role</label>
                        <select id="addRole" name="role_id" class="rd-input" required>
                            <?php foreach (['office' => 'For office staff', 'teacher' => 'For teachers'] as $pk => $pl):
                                $inGroup = array_filter($canGive, fn($r) => $r['portal'] === $pk);
                                if (!$inGroup) continue; ?>
                                <optgroup label="<?php echo e($pl); ?>">
                                <?php foreach ($inGroup as $r): ?>
                                    <option value="<?php echo (int)$r['id']; ?>" data-needs-branch="<?php echo $r['portal'] === 'office' && $r['branch_rule'] === 'chosen' ? '1' : '0'; ?>">
                                        <?php echo e($r['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="rd-field" id="addRoleBranch" style="min-width:200px;">
                        <label>At branches <span class="rd-muted rd-small">(tick one or more)</span></label>
                        <div style="display:flex;flex-wrap:wrap;gap:4px 14px;">
                            <?php foreach ($branchOpts as $b): ?>
                                <label style="font-weight:normal;display:inline-flex;align-items:center;gap:6px;">
                                    <input type="checkbox" name="branch_ids[]" value="<?php echo (int)$b['id']; ?>">
                                    <?php echo e($b['branch_name']); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <button class="rd-btn rd-btn-primary" name="action" value="add">Give role</button>
                </form>
                <script>
                (function () {
                    var sel = document.getElementById('addRole'), box = document.getElementById('addRoleBranch');
                    function sync() { box.hidden = sel.selectedOptions[0].getAttribute('data-needs-branch') !== '1'; }
                    sel.addEventListener('change', sync); sync();
                })();
                </script>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
