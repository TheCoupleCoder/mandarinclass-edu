<?php
$pageTitle = 'Add User';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('create', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();
ensure_branch_short_codes($pdo); // DDL — before any transaction below

ensure_teacher_video_columns($pdo); // teacher intro-video columns (for the teacher section)
ensure_user_address_columns($pdo);  // city / state address columns
ensure_user_branch_column($pdo);    // users.branch_id — the branch a BRANCH_ADMIN manages
ensure_student_learner_type_column($pdo); // students.learner_type — Adult / Kid
$videosEnabled = teacher_videos_enabled();

$error = '';

$allowedRoles = available_user_roles();

/** Returns a clash description if any of the chosen classes overlap, else ''. */
// hasClassSessionConflict() lives in includes/functions.php (shared by user/student class assignment).

// A branch admin gets a one-option list — their own branch — so every teacher
// or student they create starts out inside their scope and nowhere else.
$branches = selectable_branches($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $fullName = trim($_POST['full_name'] ?? '');
    $role     = $_POST['role'] ?? '';
    $status   = $_POST['status'] ?? 'ACTIVE';
    $gender   = $_POST['gender'] ?: null;
    $dateOfBirth  = $_POST['date_of_birth'] ?: null;
    $idNumber     = trim($_POST['id_number'] ?? '');
    $mobileNumber = trim($_POST['mobile_number'] ?? '');
    $address1 = trim($_POST['address1'] ?? '');
    $address2 = trim($_POST['address2'] ?? '');
    $address3 = trim($_POST['address3'] ?? '');
    $address4 = trim($_POST['address4'] ?? '');
    $city     = trim($_POST['city'] ?? '');
    $state    = trim($_POST['state'] ?? '');
    $postcode = trim($_POST['postcode'] ?? '');
    $country  = trim($_POST['country'] ?? 'Malaysia');

    $isTeacher = ($role === ROLE_TEACHER);
    $isStudent = ($role === ROLE_STUDENT);
    // A branch admin manages one or several branches (tick boxes);
    // users.branch_id keeps the first, the full list is on their main role.
    $isBranchAdmin = ($role === ROLE_BRANCH_ADMIN);
    $adminBranchIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['admin_branch_ids'] ?? [])))));
    sort($adminBranchIds);
    $adminBranchId = $adminBranchIds[0] ?? null;

    $branchIds = $_POST['branch_ids'] ?? [];

    // Teacher-only
    $specialization    = trim($_POST['specialization'] ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $hourlyRate        = $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null;
    $joinDate          = $_POST['join_date'] ?: null;
    $qualifications    = trim($_POST['qualifications'] ?? '');
    $biography         = trim($_POST['biography'] ?? '');
    $teacherStatus     = $_POST['teacher_status'] ?? 'ACTIVE';
    $isPublic          = isset($_POST['is_public']) ? 1 : 0;
    // Student-only
    // Stored as a DATETIME moment (see datetime_from_date_input): today's date
    // carries the current time, a backdated one stays at midnight.
    $enrollmentDate    = $_POST['enrollment_date'] ? datetime_from_date_input($_POST['enrollment_date']) : null;
    $remarks           = trim($_POST['remarks'] ?? '');
    $studentStatus     = $_POST['student_status'] ?? 'ACTIVE';
    $learnerType       = learner_type_from_input($_POST['learner_type'] ?? '');

    if ($username === '' || $email === '' || $password === '' || $fullName === '' || $role === '') {
        $error = 'Please fill in all required login and personal fields.';
    } elseif (!in_array($role, $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } elseif ($isBranchAdmin && (!$adminBranchIds || array_filter($adminBranchIds, fn($b) => !can_access_branch($b))
        || array_diff($adminBranchIds, array_map('intval', $pdo->query("SELECT id FROM branches")->fetchAll(PDO::FETCH_COLUMN))))) {
        $error = 'Please choose the branch(es) this Branch Admin manages.';
    } elseif (($isTeacher || $isStudent) && empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } elseif (array_diff(array_map('intval', (array)$branchIds), array_map('intval', $pdo->query("SELECT id FROM branches WHERE status = 'ACTIVE'")->fetchAll(PDO::FETCH_COLUMN)))) {
        $error = 'Please choose branches from the list.';
    } elseif (count(array_filter((array)$branchIds, fn($b) => !can_access_branch((int)$b))) > 0) {
        // The picker only offers their own branch — this catches a posted id.
        $error = 'You may only assign accounts to your own branch.';
    } else {
        // Pre-check uniqueness up front (these tables are MyISAM — no real
        // rollback — so this avoids creating an orphan user on duplicates).
        $dupe = $pdo->prepare("SELECT 1 FROM users WHERE username = :u OR email = :e LIMIT 1");
        $dupe->execute(['u' => $username, 'e' => $email]);
        if ($dupe->fetch()) {
            $error = 'Username or email already exists.';
        }
    }

    // Teacher intro video — validate a link up front; uploads are checked at save time.
    $teacherVideoUrl = null;
    $hasVideoUpload  = false;
    if ($error === '' && $isTeacher && $videosEnabled) {
        $submittedUrl   = trim($_POST['intro_video_url'] ?? '');
        $hasVideoUpload = isset($_FILES['intro_video_file'])
            && (($_FILES['intro_video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);
        if (!$hasVideoUpload && $submittedUrl !== '') {
            if (!teacher_video_url_is_valid($submittedUrl)) {
                $error = 'Enter a valid YouTube or Vimeo link, or upload a file instead.';
            } else {
                $teacherVideoUrl = $submittedUrl;
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            // users.role is written only while the old column exists (phase 5).
            $roleCol = users_role_column_exists($pdo);
            $userStmt = $pdo->prepare("
                INSERT INTO users (
                    username, email, password_hash, full_name, " . ($roleCol ? "role, " : "") . "status, branch_id,
                    gender, date_of_birth, id_number, mobile_number,
                    address1, address2, address3, address4, city, state, postcode, country
                ) VALUES (
                    :username, :email, :password_hash, :full_name, " . ($roleCol ? ":role, " : "") . ":status, :branch_id,
                    :gender, :date_of_birth, :id_number, :mobile_number,
                    :address1, :address2, :address3, :address4, :city, :state, :postcode, :country
                )
            ");
            $userStmt->execute(array_diff_key([
                'username' => $username,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'full_name' => $fullName,
                'role' => $role,
                'status' => $status,
                // Only a BRANCH_ADMIN carries a branch on the account itself.
                'branch_id' => $isBranchAdmin ? $adminBranchId : null,
                'gender' => $gender,
                'date_of_birth' => $dateOfBirth,
                'id_number' => $idNumber,
                'mobile_number' => $mobileNumber,
                'address1' => $address1,
                'address2' => $address2,
                'address3' => $address3,
                'address4' => $address4,
                'city' => $city,
                'state' => $state,
                'postcode' => $postcode,
                'country' => $country,
            ], $roleCol ? [] : ['role' => 1]));

            $userId = (int)$pdo->lastInsertId();
            access_set_home_role($pdo, $userId, $role);
            if ($isBranchAdmin) {
                set_branch_admin_branches($pdo, $userId, $adminBranchIds);
            }

            if ($isTeacher) {
                $employeeCode = generate_sequential_code($pdo, 'teachers', 'employee_code', 'T');
                $pdo->prepare("
                    INSERT INTO teachers
                        (user_id, employee_code, biography, qualifications, years_of_experience, specialization, hourly_rate, join_date, status, is_public)
                    VALUES
                        (:user_id, :employee_code, :biography, :qualifications, :years, :specialization, :hourly_rate, :join_date, :status, :is_public)
                ")->execute([
                    'user_id' => $userId,
                    'employee_code' => $employeeCode,
                    'biography' => $biography,
                    'qualifications' => $qualifications,
                    'years' => $yearsOfExperience,
                    'specialization' => $specialization,
                    'hourly_rate' => $hourlyRate,
                    'join_date' => $joinDate,
                    'status' => $teacherStatus,
                    'is_public' => $isPublic,
                ]);
                $teacherId = (int)$pdo->lastInsertId();

                if ($videosEnabled && ($teacherVideoUrl !== null || $hasVideoUpload)) {
                    $vfile = null;
                    $vurl  = $teacherVideoUrl;
                    if ($hasVideoUpload) {
                        $vfile = save_teacher_video_upload($_FILES['intro_video_file'], $teacherId);
                        $vurl  = null;
                    }
                    $pdo->prepare("UPDATE teachers SET intro_video_url = :u, intro_video_file = :f WHERE id = :id")
                        ->execute(['u' => $vurl, 'f' => $vfile, 'id' => $teacherId]);
                }

                $tb = $pdo->prepare("INSERT INTO teacher_branches (teacher_id, branch_id) VALUES (:t, :b)");
                foreach ($branchIds as $bid) {
                    $tb->execute(['t' => $teacherId, 'b' => (int)$bid]);
                }
            } elseif ($isStudent) {
                // Student code starts with the (first selected) branch's short
                // form, e.g. Taman Melawati -> MLW001, MLW002 (sequence per branch).
                $primaryBranchId = (int)($branchIds[0] ?? 0);
                $studentCode = generate_sequential_code(
                    $pdo, 'students', 'student_code',
                    student_code_prefix_for_branch_id($pdo, $primaryBranchId)
                );
                $pdo->prepare("
                    INSERT INTO students (user_id, student_code, learner_type, enrollment_date, remarks, status)
                    VALUES (:user_id, :student_code, :learner_type, :enrollment_date, :remarks, :status)
                ")->execute([
                    'user_id' => $userId,
                    'student_code' => $studentCode,
                    'learner_type' => $learnerType,
                    'enrollment_date' => $enrollmentDate,
                    'remarks' => $remarks,
                    'status' => $studentStatus,
                ]);
                $studentId = (int)$pdo->lastInsertId();

                $sb = $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)");
                foreach ($branchIds as $bid) {
                    $sb->execute(['s' => $studentId, 'b' => (int)$bid]);
                }
            }

            $pdo->commit();

            audit_log('CREATE_USER', 'USERS', 'Made a ' . audit_words($role) . ' account for ' . $fullName . ' (' . $username . ')', [
                'entity' => ['user', $userId, $fullName],
                'changes' => array_values(array_filter([
                    ['Role', '—', audit_words($role)],
                    ['Username', '—', $username],
                    ['Email', '—', $email],
                    $branchIds ? ['Branches', '—', audit_branch_names($pdo, (array)$branchIds)] : null,
                ])),
            ]);

            redirect('modules/admin/users/index.php');
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = $e->getMessage(); // e.g. a rejected video upload
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to create the account. Please try again.';
        }
    }
}

// Preselect role from the submitted value or the ?role= shortcut.
$selectedRole = $_POST['role'] ?? ($_GET['role'] ?? '');
if (!in_array($selectedRole, $allowedRoles, true)) {
    $selectedRole = '';
}
$postedBranches = $_POST['branch_ids'] ?? [];

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add User</h1>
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

                <label>Role *</label>
                <select name="role" id="role" required class="form-control-lg" onchange="updateRoleSections()">
                    <option value="">-- Select Role --</option>
                    <?php foreach ($allowedRoles as $roleOption): ?>
                        <option value="<?php echo e($roleOption); ?>" <?php echo $selectedRole === $roleOption ? 'selected' : ''; ?>>
                            <?php echo e(role_label($roleOption)); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Account Status</label>
                <select name="status" class="form-control">
                    <?php foreach (['ACTIVE', 'INACTIVE', 'SUSPENDED'] as $s): ?>
                        <option value="<?php echo $s; ?>" <?php echo ($_POST['status'] ?? 'ACTIVE') === $s ? 'selected' : ''; ?>><?php echo $s; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Username *</label>
                <input name="username" required class="form-control" autocomplete="off" value="<?php echo e($_POST['username'] ?? ''); ?>">

                <label>Email *</label>
                <input type="email" name="email" required class="form-control" autocomplete="off" value="<?php echo e($_POST['email'] ?? ''); ?>">

                <label>Password *</label>
                <input type="password" name="password" required class="form-control" autocomplete="new-password">

                </details>

                <details class="form-section" open>
                    <summary>Personal Information</summary>

                <label>Full Name *</label>
                <input name="full_name" required class="form-control" value="<?php echo e($_POST['full_name'] ?? ''); ?>">

                <label>Gender</label>
                <select name="gender" class="form-control">
                    <?php foreach (['' => '-- Select Gender --', 'MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other'] as $gv => $gl): ?>
                        <option value="<?php echo $gv; ?>" <?php echo ($_POST['gender'] ?? '') === $gv ? 'selected' : ''; ?>><?php echo $gl; ?></option>
                    <?php endforeach; ?>
                </select>

                <label>Date of Birth</label>
                <input type="date" name="date_of_birth" class="form-control" value="<?php echo e($_POST['date_of_birth'] ?? ''); ?>">

                <label>ID Number</label>
                <input name="id_number" class="form-control" value="<?php echo e($_POST['id_number'] ?? ''); ?>">

                <label>Mobile Number</label>
                <input name="mobile_number" class="form-control-lg" value="<?php echo e($_POST['mobile_number'] ?? ''); ?>">

                </details>

                <!-- Branch: branch admins. One or several branches -->
                <details class="form-section" id="admin-branch-section" open style="display:none;">
                    <summary>Managed Branches * (tick one or more)</summary>
                    <p class="muted-text" style="margin:4px 0 10px;">
                        A Branch Admin sees and manages only the ticked branches. Everything else in the
                        portal — other branches' students, classes, attendance and billing — stays
                        out of reach.
                    </p>
                    <div style="display:flex;flex-wrap:wrap;gap:4px 16px;">
                        <?php $pickedAdmin = array_map('intval', (array)($_POST['admin_branch_ids'] ?? [])); ?>
                        <?php foreach ($branches as $branch): ?>
                            <label style="font-weight:normal;display:inline-flex;align-items:center;gap:6px;">
                                <input type="checkbox" name="admin_branch_ids[]" value="<?php echo (int)$branch['id']; ?>"
                                    <?php echo in_array((int)$branch['id'], $pickedAdmin, true) ? 'checked' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </label>
                        <?php endforeach; ?>
                    </div>
                </details>

                <!-- Branches: teachers & students -->
                <details class="form-section" id="branches-section" open style="display:none;">
                    <summary>Branches *</summary>
                    <div class="checkbox-group">
                        <?php foreach ($branches as $branch): ?>
                            <label class="checkbox-item">
                                <input type="checkbox" name="branch_ids[]" value="<?php echo e($branch['id']); ?>"
                                    <?php echo in_array($branch['id'], $postedBranches) ? 'checked' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </label>
                        <?php endforeach; ?>
                    </div>
                </details>

                <!-- Teacher-only fields -->
                <details class="form-section" id="teacher-section" open style="display:none;">
                    <summary>Teacher Details</summary>

                    <label>Specialization</label>
                    <input name="specialization" class="form-control" placeholder="e.g. IGCSE Mandarin"
                           value="<?php echo e($_POST['specialization'] ?? ''); ?>">

                    <label>Years of Experience</label>
                    <input type="number" name="years_of_experience" min="0" class="form-control"
                           value="<?php echo e($_POST['years_of_experience'] ?? '0'); ?>">

                    <label>Hourly Rate</label>
                    <input type="number" step="0.01" name="hourly_rate" class="form-control"
                           value="<?php echo e($_POST['hourly_rate'] ?? ''); ?>">

                    <label>Join Date</label>
                    <input type="date" name="join_date" class="form-control" value="<?php echo e($_POST['join_date'] ?? ''); ?>">

                    <label>Teacher Status</label>
                    <select name="teacher_status" class="form-control">
                        <option value="ACTIVE"   <?php echo ($_POST['teacher_status'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="INACTIVE" <?php echo ($_POST['teacher_status'] ?? '') === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                    </select>

                    <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;margin-top:12px;">
                        <input type="checkbox" name="is_public" value="1" <?php echo !empty($_POST['is_public']) ? 'checked' : ''; ?>>
                        Show this teacher on the public website
                    </label>

                    <label>Qualifications</label>
                    <textarea name="qualifications" rows="4" class="form-control"><?php echo e($_POST['qualifications'] ?? ''); ?></textarea>

                    <label>Biography</label>
                    <textarea name="biography" rows="5" class="form-control"><?php echo e($_POST['biography'] ?? ''); ?></textarea>

                    <?php if ($videosEnabled): ?>
                    <label>Introduction Video</label>
                    <p class="muted-text" style="margin:0 0 10px;">
                        Self-introduction video. Paste a YouTube or Vimeo link, or upload a file
                        (MP4 / WebM, max 50&nbsp;MB). For longer videos, use a link.
                    </p>
                    <input type="url" name="intro_video_url" class="form-control"
                           placeholder="https://youtu.be/... (YouTube or Vimeo link)"
                           value="<?php echo e($_POST['intro_video_url'] ?? ''); ?>">
                    <input type="file" name="intro_video_file" accept="video/mp4,video/webm" class="form-control" style="margin-top:10px;">
                    <p class="muted-text" style="margin-top:6px;font-size:13px;">
                        Uploading a file replaces the link.
                    </p>
                    <?php endif; ?>
                </details>

                <!-- Student-only fields -->
                <details class="form-section" id="student-section" open style="display:none;">
                    <summary>Student Details</summary>

                    <label>Learner Type</label>
                    <select name="learner_type" class="form-control">
                        <option value="">— Not set —</option>
                        <?php foreach (learner_type_options() as $ltValue => $ltLabel): ?>
                            <option value="<?php echo e($ltValue); ?>" <?php echo ($_POST['learner_type'] ?? '') === $ltValue ? 'selected' : ''; ?>><?php echo e($ltLabel); ?></option>
                        <?php endforeach; ?>
                    </select>

                    <label>Enrollment Date</label>
                    <input type="date" name="enrollment_date" class="form-control" value="<?php echo e($_POST['enrollment_date'] ?? ''); ?>">

                    <label>Student Status</label>
                    <select name="student_status" class="form-control">
                        <option value="ACTIVE"   <?php echo ($_POST['student_status'] ?? 'ACTIVE') === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="INACTIVE" <?php echo ($_POST['student_status'] ?? '') === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                    </select>

                    <p class="muted-text" style="margin:4px 0 16px;">
                        Enrol this student into classes after the account is created, from
                        <strong>Students</strong> → open the student → <strong>Edit</strong>.
                    </p>

                    <label>Remarks</label>
                    <textarea name="remarks" rows="4" class="form-control-lg"><?php echo e($_POST['remarks'] ?? ''); ?></textarea>
                </details>

                <details class="form-section" open>
                    <summary>Address</summary>

                <label>Address 1</label>
                <input name="address1" class="form-control" value="<?php echo e($_POST['address1'] ?? ''); ?>">

                <label>Address 2</label>
                <input name="address2" class="form-control" value="<?php echo e($_POST['address2'] ?? ''); ?>">

                <label>Address 3</label>
                <input name="address3" class="form-control" value="<?php echo e($_POST['address3'] ?? ''); ?>">

                <label>Address 4</label>
                <input name="address4" class="form-control" value="<?php echo e($_POST['address4'] ?? ''); ?>">

                <label>City</label>
                <input name="city" class="form-control" value="<?php echo e($_POST['city'] ?? ''); ?>">

                <label>State</label>
                <input name="state" class="form-control" value="<?php echo e($_POST['state'] ?? ''); ?>">

                <label>Postcode</label>
                <input name="postcode" class="form-control" value="<?php echo e($_POST['postcode'] ?? ''); ?>">

                <label>Country</label>
                <input name="country" class="form-control-lg" value="<?php echo e($_POST['country'] ?? 'Malaysia'); ?>">
                </details>

                <button type="submit" class="primary-btn">Save</button>
                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<script>
    function updateRoleSections() {
        var role = document.getElementById('role').value;
        var isTeacher = role === 'TEACHER';
        var isStudent = role === 'STUDENT';
        var isBranchAdmin = role === 'BRANCH_ADMIN';
        document.getElementById('admin-branch-section').style.display = isBranchAdmin ? '' : 'none';
        document.getElementById('branches-section').style.display = (isTeacher || isStudent) ? '' : 'none';
        document.getElementById('teacher-section').style.display  = isTeacher ? '' : 'none';
        document.getElementById('student-section').style.display  = isStudent ? '' : 'none';
    }
    updateRoleSections();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
