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

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}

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
$isBranchAdmin = ($role === ROLE_BRANCH_ADMIN)
    || (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN);
$adminBranches = $isBranchAdmin ? selectable_branches($pdo) : [];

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
    $adminBranchId = (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN)
        ? ((int)($_POST['admin_branch_id'] ?? $user['branch_id'] ?? 0) ?: null)
        : null;

    if (!in_array($_POST['role'] ?? '', $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } elseif (($_POST['role'] ?? '') === ROLE_BRANCH_ADMIN && $adminBranchId === null) {
        $error = 'Please choose the branch this Branch Admin manages.';
    } elseif ($hasStudent && strtoupper(trim($_POST['student_code'] ?? '')) === '') {
        $error = 'Student code is required.';
    } elseif ($hasTeacher && strtoupper(trim($_POST['employee_code'] ?? '')) === '') {
        $error = 'Employee code is required.';
    } elseif (($hasStudent || $hasTeacher) && empty($branchIds)) {
        $error = 'Please assign at least one branch.';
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
                    role = :role, status = :status, gender = :gender,
                    date_of_birth = :date_of_birth, id_number = :id_number,
                    mobile_number = :mobile_number, address1 = :address1, address2 = :address2,
                    address3 = :address3, address4 = :address4, city = :city, state = :state,
                    postcode = :postcode, country = :country, branch_id = :branch_id
                WHERE id = :id
            ")->execute([
                'username'      => trim($_POST['username']),
                'email'         => trim($_POST['email']),
                'full_name'     => trim($_POST['full_name']),
                'role'          => $_POST['role'],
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

            audit_log('UPDATE_USER', 'USERS', 'Updated user ID ' . $id . ' (' . trim($_POST['full_name']) . ')');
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

                <?php if ($isBranchAdmin): ?>
                <label>Managed Branch *</label>
                <select name="admin_branch_id" required class="form-control">
                    <option value="">-- Select Branch --</option>
                    <?php foreach ($adminBranches as $ab): ?>
                        <option value="<?php echo e($ab['id']); ?>"
                            <?php echo (int)($_POST['admin_branch_id'] ?? $user['branch_id'] ?? 0) === (int)$ab['id'] ? 'selected' : ''; ?>>
                            <?php echo e($ab['branch_name']); ?> (<?php echo e($ab['branch_code']); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="muted-text" style="margin:4px 0 16px;">
                    This Branch Admin sees and manages only this branch — other branches' students,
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
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
