<?php
$pageTitle = 'Add User';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_users');
require_permission('create', 'module_users');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$error = '';

$allowedRoles = [ROLE_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
if (current_user_role() === ROLE_SUPER_ADMIN) {
    $allowedRoles[] = ROLE_SUPER_ADMIN;
}

/** Returns a clash description if any of the chosen classes overlap, else ''. */
function hasClassSessionConflict(PDO $pdo, array $classIds): string
{
    if (empty($classIds)) {
        return '';
    }
    $placeholders = implode(',', array_fill(0, count($classIds), '?'));
    $stmt = $pdo->prepare("
        SELECT c.id AS class_id, c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM classes c
        INNER JOIN class_sessions cs ON c.id = cs.class_id
        WHERE c.id IN ($placeholders) AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    ");
    $stmt->execute(array_map('intval', $classIds));
    $sessions = $stmt->fetchAll();

    for ($i = 0; $i < count($sessions); $i++) {
        for ($j = $i + 1; $j < count($sessions); $j++) {
            $a = $sessions[$i];
            $b = $sessions[$j];
            if ((int)$a['class_id'] === (int)$b['class_id']) continue;
            if ($a['day_of_week'] === $b['day_of_week']
                && $a['start_time'] < $b['end_time'] && $a['end_time'] > $b['start_time']) {
                return $a['class_name'] . ' conflicts with ' . $b['class_name'] .
                    ' on ' . ucfirst(strtolower($a['day_of_week'])) .
                    ' (' . substr($a['start_time'],0,5) . '-' . substr($a['end_time'],0,5) .
                    ' overlaps ' . substr($b['start_time'],0,5) . '-' . substr($b['end_time'],0,5) . ')';
            }
        }
    }
    return '';
}

$branches = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name ASC
")->fetchAll();

$classes = $pdo->query("
    SELECT c.id, c.class_code, c.class_name, b.branch_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR ' | '
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.status = 'ACTIVE'
    GROUP BY c.id, c.class_code, c.class_name, b.branch_name
    ORDER BY b.branch_name, c.class_name
")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $fullName = trim($_POST['full_name'] ?? '');
    $role     = $_POST['role'] ?? '';
    $gender   = $_POST['gender'] ?: null;
    $dateOfBirth  = $_POST['date_of_birth'] ?: null;
    $idNumber     = trim($_POST['id_number'] ?? '');
    $mobileNumber = trim($_POST['mobile_number'] ?? '');
    $address1 = trim($_POST['address1'] ?? '');
    $address2 = trim($_POST['address2'] ?? '');
    $address3 = trim($_POST['address3'] ?? '');
    $address4 = trim($_POST['address4'] ?? '');
    $postcode = trim($_POST['postcode'] ?? '');
    $country  = trim($_POST['country'] ?? 'Malaysia');

    $isTeacher = ($role === ROLE_TEACHER);
    $isStudent = ($role === ROLE_STUDENT);

    $branchIds = $_POST['branch_ids'] ?? [];
    $classIds  = $_POST['class_ids'] ?? [];

    // Teacher-only
    $specialization    = trim($_POST['specialization'] ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $hourlyRate        = $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null;
    $joinDate          = $_POST['join_date'] ?: null;
    $qualifications    = trim($_POST['qualifications'] ?? '');
    $biography         = trim($_POST['biography'] ?? '');
    // Student-only
    $enrollmentDate    = $_POST['enrollment_date'] ?: null;
    $remarks           = trim($_POST['remarks'] ?? '');

    if ($username === '' || $email === '' || $password === '' || $fullName === '' || $role === '') {
        $error = 'Please fill in all required login and personal fields.';
    } elseif (!in_array($role, $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } elseif (($isTeacher || $isStudent) && empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    } elseif ($isStudent && ($conflict = hasClassSessionConflict($pdo, $classIds)) !== '') {
        $error = 'Class schedule conflict: ' . $conflict;
    } else {
        // Pre-check uniqueness up front (these tables are MyISAM — no real
        // rollback — so this avoids creating an orphan user on duplicates).
        $dupe = $pdo->prepare("SELECT 1 FROM users WHERE username = :u OR email = :e LIMIT 1");
        $dupe->execute(['u' => $username, 'e' => $email]);
        if ($dupe->fetch()) {
            $error = 'Username or email already exists.';
        }
    }

    if ($error === '') {
        if ($isStudent && !empty($classIds)) {
            ensure_enrollment_history_table($pdo); // DDL — outside the transaction
        }

        try {
            $pdo->beginTransaction();

            $userStmt = $pdo->prepare("
                INSERT INTO users (
                    username, email, password_hash, full_name, role, status,
                    gender, date_of_birth, id_number, mobile_number,
                    address1, address2, address3, address4, postcode, country
                ) VALUES (
                    :username, :email, :password_hash, :full_name, :role, 'ACTIVE',
                    :gender, :date_of_birth, :id_number, :mobile_number,
                    :address1, :address2, :address3, :address4, :postcode, :country
                )
            ");
            $userStmt->execute([
                'username' => $username,
                'email' => $email,
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'full_name' => $fullName,
                'role' => $role,
                'gender' => $gender,
                'date_of_birth' => $dateOfBirth,
                'id_number' => $idNumber,
                'mobile_number' => $mobileNumber,
                'address1' => $address1,
                'address2' => $address2,
                'address3' => $address3,
                'address4' => $address4,
                'postcode' => $postcode,
                'country' => $country,
            ]);

            $userId = (int)$pdo->lastInsertId();

            if ($isTeacher) {
                $employeeCode = generate_sequential_code($pdo, 'teachers', 'employee_code', 'T');
                $pdo->prepare("
                    INSERT INTO teachers
                        (user_id, employee_code, biography, qualifications, years_of_experience, specialization, hourly_rate, join_date, status)
                    VALUES
                        (:user_id, :employee_code, :biography, :qualifications, :years, :specialization, :hourly_rate, :join_date, 'ACTIVE')
                ")->execute([
                    'user_id' => $userId,
                    'employee_code' => $employeeCode,
                    'biography' => $biography,
                    'qualifications' => $qualifications,
                    'years' => $yearsOfExperience,
                    'specialization' => $specialization,
                    'hourly_rate' => $hourlyRate,
                    'join_date' => $joinDate,
                ]);
                $teacherId = (int)$pdo->lastInsertId();

                $tb = $pdo->prepare("INSERT INTO teacher_branches (teacher_id, branch_id) VALUES (:t, :b)");
                foreach ($branchIds as $bid) {
                    $tb->execute(['t' => $teacherId, 'b' => (int)$bid]);
                }
            } elseif ($isStudent) {
                $studentCode = generate_sequential_code($pdo, 'students', 'student_code', 'S');
                $pdo->prepare("
                    INSERT INTO students (user_id, student_code, enrollment_date, remarks, status)
                    VALUES (:user_id, :student_code, :enrollment_date, :remarks, 'ACTIVE')
                ")->execute([
                    'user_id' => $userId,
                    'student_code' => $studentCode,
                    'enrollment_date' => $enrollmentDate,
                    'remarks' => $remarks,
                ]);
                $studentId = (int)$pdo->lastInsertId();

                $sb = $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)");
                foreach ($branchIds as $bid) {
                    $sb->execute(['s' => $studentId, 'b' => (int)$bid]);
                }

                if (!empty($classIds)) {
                    $sc = $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)");
                    $enrollStart = $enrollmentDate ?: date('Y-m-d');
                    foreach ($classIds as $cid) {
                        $sc->execute(['s' => $studentId, 'c' => (int)$cid]);
                        open_enrollment_period($pdo, $studentId, (int)$cid, $enrollStart);
                    }
                }
            }

            $pdo->commit();

            audit_log('CREATE_USER', 'USERS', 'Created ' . $role . ' account: ' . $username);

            redirect('modules/admin/users/index.php');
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
$postedClasses  = $_POST['class_ids'] ?? [];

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

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <h3>Login Information</h3>

                <label>Role *</label>
                <select name="role" id="role" required class="form-control-lg" onchange="updateRoleSections()">
                    <option value="">-- Select Role --</option>
                    <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
                    <option value="SUPER_ADMIN" <?php echo $selectedRole === 'SUPER_ADMIN' ? 'selected' : ''; ?>>Super Admin</option>
                    <?php endif; ?>
                    <option value="ADMIN"   <?php echo $selectedRole === 'ADMIN' ? 'selected' : ''; ?>>Admin</option>
                    <option value="TEACHER" <?php echo $selectedRole === 'TEACHER' ? 'selected' : ''; ?>>Teacher</option>
                    <option value="STUDENT" <?php echo $selectedRole === 'STUDENT' ? 'selected' : ''; ?>>Student</option>
                    <option value="PARENT"  <?php echo $selectedRole === 'PARENT' ? 'selected' : ''; ?>>Parent</option>
                </select>

                <label>Username *</label>
                <input name="username" required class="form-control" autocomplete="off" value="<?php echo e($_POST['username'] ?? ''); ?>">

                <label>Email *</label>
                <input type="email" name="email" required class="form-control" autocomplete="off" value="<?php echo e($_POST['email'] ?? ''); ?>">

                <label>Password *</label>
                <input type="password" name="password" required class="form-control" autocomplete="new-password">

                <h3>Personal Information</h3>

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

                <!-- Branches: teachers & students -->
                <div id="branches-section" style="display:none;">
                    <h3>Branches *</h3>
                    <div class="checkbox-group">
                        <?php foreach ($branches as $branch): ?>
                            <label class="checkbox-item">
                                <input type="checkbox" name="branch_ids[]" value="<?php echo e($branch['id']); ?>"
                                    <?php echo in_array($branch['id'], $postedBranches) ? 'checked' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Teacher-only fields -->
                <div id="teacher-section" style="display:none;">
                    <h3>Teacher Details</h3>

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

                    <label>Qualifications</label>
                    <textarea name="qualifications" rows="4" class="form-control"><?php echo e($_POST['qualifications'] ?? ''); ?></textarea>

                    <label>Biography</label>
                    <textarea name="biography" rows="5" class="form-control"><?php echo e($_POST['biography'] ?? ''); ?></textarea>
                </div>

                <!-- Student-only fields -->
                <div id="student-section" style="display:none;">
                    <h3>Student Details</h3>

                    <label>Enrollment Date</label>
                    <input type="date" name="enrollment_date" class="form-control" value="<?php echo e($_POST['enrollment_date'] ?? ''); ?>">

                    <label>Classes</label>
                    <div class="checkbox-group">
                        <?php foreach ($classes as $class): ?>
                            <label class="checkbox-item">
                                <input type="checkbox" name="class_ids[]" value="<?php echo e($class['id']); ?>"
                                    <?php echo in_array($class['id'], $postedClasses) ? 'checked' : ''; ?>>
                                <strong><?php echo e($class['class_name']); ?></strong> - <?php echo e($class['branch_name']); ?>
                                <br><small class="checkbox-hint"><?php echo e($class['session_summary'] ?: 'No active sessions'); ?></small>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <label>Remarks</label>
                    <textarea name="remarks" rows="4" class="form-control-lg"><?php echo e($_POST['remarks'] ?? ''); ?></textarea>
                </div>

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" class="form-control" value="<?php echo e($_POST['address1'] ?? ''); ?>">

                <label>Address 2</label>
                <input name="address2" class="form-control" value="<?php echo e($_POST['address2'] ?? ''); ?>">

                <label>Address 3</label>
                <input name="address3" class="form-control" value="<?php echo e($_POST['address3'] ?? ''); ?>">

                <label>Address 4</label>
                <input name="address4" class="form-control" value="<?php echo e($_POST['address4'] ?? ''); ?>">

                <label>Postcode</label>
                <input name="postcode" class="form-control" value="<?php echo e($_POST['postcode'] ?? ''); ?>">

                <label>Country</label>
                <input name="country" class="form-control-lg" value="<?php echo e($_POST['country'] ?? 'Malaysia'); ?>">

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
        document.getElementById('branches-section').style.display = (isTeacher || isStudent) ? '' : 'none';
        document.getElementById('teacher-section').style.display  = isTeacher ? '' : 'none';
        document.getElementById('student-section').style.display  = isStudent ? '' : 'none';
    }
    updateRoleSections();
</script>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
