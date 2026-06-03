<?php
$pageTitle = 'Edit User';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$user = $stmt->fetch();

if (!$user) {
    redirect('modules/admin/users/index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $allowedRoles = [ROLE_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
    if (current_user_role() === ROLE_SUPER_ADMIN) {
        $allowedRoles[] = ROLE_SUPER_ADMIN;
    }

    if (!in_array($_POST['role'] ?? '', $allowedRoles, true)) {
        $error = 'Invalid role selected.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE users
                SET
                    username = :username,
                    email = :email,
                    full_name = :full_name,
                    role = :role,
                    status = :status,
                    gender = :gender,
                    date_of_birth = :date_of_birth,
                    id_number = :id_number,
                    mobile_number = :mobile_number,
                    address1 = :address1,
                    address2 = :address2,
                    address3 = :address3,
                    address4 = :address4,
                    postcode = :postcode,
                    country = :country
                WHERE id = :id
            ");

            $stmt->execute([
                'username' => trim($_POST['username']),
                'email' => trim($_POST['email']),
                'full_name' => trim($_POST['full_name']),
                'role' => $_POST['role'],
                'status' => $_POST['status'],
                'gender' => $_POST['gender'] ?: null,
                'date_of_birth' => $_POST['date_of_birth'] ?: null,
                'id_number' => trim($_POST['id_number'] ?? ''),
                'mobile_number' => trim($_POST['mobile_number'] ?? ''),
                'address1' => trim($_POST['address1'] ?? ''),
                'address2' => trim($_POST['address2'] ?? ''),
                'address3' => trim($_POST['address3'] ?? ''),
                'address4' => trim($_POST['address4'] ?? ''),
                'postcode' => trim($_POST['postcode'] ?? ''),
                'country' => trim($_POST['country'] ?? ''),
                'id' => $id
            ]);

            redirect('modules/admin/users/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to update user.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit User</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <label>Username</label>
                <input name="username" value="<?php echo e($user['username']); ?>" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Email</label>
                <input type="email" name="email" value="<?php echo e($user['email']); ?>" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Full Name</label>
                <input name="full_name" value="<?php echo e($user['full_name']); ?>" required style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Role</label>
                <select name="role" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php
                    $roles = [ROLE_ADMIN, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT];
                    if (current_user_role() === ROLE_SUPER_ADMIN) {
                        array_unshift($roles, ROLE_SUPER_ADMIN);
                    }
                    foreach ($roles as $role):
                    ?>
                        <option value="<?php echo $role; ?>" <?php echo $user['role'] === $role ? 'selected' : ''; ?>>
                            <?php echo $role; ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Status</label>
                <select name="status" required style="width:100%;padding:10px;margin-bottom:12px;">
                    <?php foreach (['ACTIVE', 'INACTIVE', 'SUSPENDED'] as $status): ?>
                        <option value="<?php echo $status; ?>" <?php echo $user['status'] === $status ? 'selected' : ''; ?>>
                            <?php echo $status; ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Gender</label>
                <select name="gender" style="width:100%;padding:10px;margin-bottom:12px;">
                    <option value="">-- Select Gender --</option>
                    <?php foreach (['MALE', 'FEMALE', 'OTHER'] as $gender): ?>
                        <option value="<?php echo $gender; ?>" <?php echo $user['gender'] === $gender ? 'selected' : ''; ?>>
                            <?php echo $gender; ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <label>Date of Birth</label>
                <input type="date" name="date_of_birth" value="<?php echo e($user['date_of_birth']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>ID Number</label>
                <input name="id_number" value="<?php echo e($user['id_number']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Mobile Number</label>
                <input name="mobile_number" value="<?php echo e($user['mobile_number']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 1</label>
                <input name="address1" value="<?php echo e($user['address1']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 2</label>
                <input name="address2" value="<?php echo e($user['address2']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 3</label>
                <input name="address3" value="<?php echo e($user['address3']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 4</label>
                <input name="address4" value="<?php echo e($user['address4']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Postcode</label>
                <input name="postcode" value="<?php echo e($user['postcode']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Country</label>
                <input name="country" value="<?php echo e($user['country']); ?>" style="width:100%;padding:10px;margin-bottom:20px;">

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Update User
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
