<?php
$pageTitle = 'Add User';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $fullName = trim($_POST['full_name'] ?? '');
    $role = $_POST['role'] ?? '';
    $gender = $_POST['gender'] ?? null;
    $dateOfBirth = $_POST['date_of_birth'] ?: null;
    $idNumber = trim($_POST['id_number'] ?? '');
    $mobileNumber = trim($_POST['mobile_number'] ?? '');
    $address1 = trim($_POST['address1'] ?? '');
    $address2 = trim($_POST['address2'] ?? '');
    $address3 = trim($_POST['address3'] ?? '');
    $address4 = trim($_POST['address4'] ?? '');
    $postcode = trim($_POST['postcode'] ?? '');
    $country = trim($_POST['country'] ?? 'Malaysia');

    $allowedRoles = [ROLE_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
    if (current_user_role() === ROLE_SUPER_ADMIN) {
        $allowedRoles[] = ROLE_SUPER_ADMIN;
    }

    if ($username === '' || $email === '' || $password === '' || $fullName === '' || $role === '') {
        $error = 'Please fill in all required fields.';
    } elseif (!in_array($role, $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } else {
        try {
            $stmt = $pdo->prepare("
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

            $stmt->execute([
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
                'country' => $country
            ]);

            redirect('modules/admin/users/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to create user. Username or email may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add User</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <h3>Login Information</h3>

                <label>Username *</label>
                <input name="username" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Email *</label>
                <input type="email" name="email" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Password *</label>
                <input type="password" name="password" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Role *</label>
                <select name="role" required style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="">-- Select Role --</option>
                    <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
                    <option value="SUPER_ADMIN">Super Admin</option>
                    <?php endif; ?>
                    <option value="ADMIN">Admin</option>
                    <option value="TEACHER">Teacher</option>
                    <option value="STUDENT">Student</option>
                    <option value="PARENT">Parent</option>
                </select>

                <h3>Personal Information</h3>

                <label>Full Name *</label>
                <input name="full_name" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Gender</label>
                <select name="gender" style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="">-- Select Gender --</option>
                    <option value="MALE">Male</option>
                    <option value="FEMALE">Female</option>
                    <option value="OTHER">Other</option>
                </select>

                <label>Date of Birth</label>
                <input type="date" name="date_of_birth" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>ID Number</label>
                <input name="id_number" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Mobile Number</label>
                <input name="mobile_number" style="width:100%;padding:10px;margin-bottom:20px;">

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 2</label>
                <input name="address2" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 3</label>
                <input name="address3" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 4</label>
                <input name="address4" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Postcode</label>
                <input name="postcode" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Country</label>
                <input name="country" value="Malaysia" style="width:100%;padding:10px;margin-bottom:20px;">

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Save User
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>