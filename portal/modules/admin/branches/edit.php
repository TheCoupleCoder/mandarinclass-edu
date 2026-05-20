<?php
$pageTitle = 'Edit Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM branches WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$branch = $stmt->fetch();

if (!$branch) {
    redirect('modules/admin/branches/index.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchCode = strtoupper(trim($_POST['branch_code'] ?? ''));
    $branchName = trim($_POST['branch_name'] ?? '');

    if ($branchCode === '' || $branchName === '') {
        $error = 'Please fill in branch code and branch name.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE branches
                SET
                    branch_code = :branch_code,
                    branch_name = :branch_name,
                    contact_number = :contact_number,
                    email = :email,
                    address1 = :address1,
                    address2 = :address2,
                    address3 = :address3,
                    address4 = :address4,
                    postcode = :postcode,
                    country = :country,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                'branch_code' => $branchCode,
                'branch_name' => $branchName,
                'contact_number' => trim($_POST['contact_number'] ?? ''),
                'email' => trim($_POST['email'] ?? ''),
                'address1' => trim($_POST['address1'] ?? ''),
                'address2' => trim($_POST['address2'] ?? ''),
                'address3' => trim($_POST['address3'] ?? ''),
                'address4' => trim($_POST['address4'] ?? ''),
                'postcode' => trim($_POST['postcode'] ?? ''),
                'country' => trim($_POST['country'] ?? ''),
                'status' => $_POST['status'],
                'id' => $id
            ]);

            redirect('modules/admin/branches/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to update branch. Branch code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Branch</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div style="background:#ffe8e8;color:#b00020;padding:12px;border-radius:8px;margin-bottom:20px;">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <label>Branch Code *</label>
                <input name="branch_code" value="<?php echo e($branch['branch_code']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Branch Name *</label>
                <input name="branch_name" value="<?php echo e($branch['branch_name']); ?>" required
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Contact Number</label>
                <input name="contact_number" value="<?php echo e($branch['contact_number']); ?>"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Email</label>
                <input type="email" name="email" value="<?php echo e($branch['email']); ?>"
                       style="width:100%;padding:10px;margin-bottom:20px;">

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" value="<?php echo e($branch['address1']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 2</label>
                <input name="address2" value="<?php echo e($branch['address2']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 3</label>
                <input name="address3" value="<?php echo e($branch['address3']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Address 4</label>
                <input name="address4" value="<?php echo e($branch['address4']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Postcode</label>
                <input name="postcode" value="<?php echo e($branch['postcode']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Country</label>
                <input name="country" value="<?php echo e($branch['country']); ?>" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Status</label>
                <select name="status" required style="width:100%;padding:10px;margin-bottom:20px;">
                    <option value="ACTIVE" <?php echo $branch['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $branch['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <button type="submit" style="background:#25CBD6;color:white;border:none;padding:12px 20px;border-radius:8px;font-weight:bold;">
                    Update Branch
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>