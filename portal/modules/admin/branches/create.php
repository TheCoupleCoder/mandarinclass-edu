<?php
$pageTitle = 'Add Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchCode = strtoupper(trim($_POST['branch_code'] ?? ''));
    $branchName = trim($_POST['branch_name'] ?? '');
    $contactNumber = trim($_POST['contact_number'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address1 = trim($_POST['address1'] ?? '');
    $address2 = trim($_POST['address2'] ?? '');
    $address3 = trim($_POST['address3'] ?? '');
    $address4 = trim($_POST['address4'] ?? '');
    $postcode = trim($_POST['postcode'] ?? '');
    $country = trim($_POST['country'] ?? 'Malaysia');

    if ($branchCode === '' || $branchName === '') {
        $error = 'Please fill in branch code and branch name.';
    } else {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO branches (
                    branch_code, branch_name, contact_number, email,
                    address1, address2, address3, address4, postcode, country, status
                ) VALUES (
                    :branch_code, :branch_name, :contact_number, :email,
                    :address1, :address2, :address3, :address4, :postcode, :country, 'ACTIVE'
                )
            ");

            $stmt->execute([
                'branch_code' => $branchCode,
                'branch_name' => $branchName,
                'contact_number' => $contactNumber,
                'email' => $email,
                'address1' => $address1,
                'address2' => $address2,
                'address3' => $address3,
                'address4' => $address4,
                'postcode' => $postcode,
                'country' => $country
            ]);

            redirect('modules/admin/branches/index.php');
        } catch (PDOException $e) {
            $error = 'Failed to create branch. Branch code may already exist.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Add Branch</h1>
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
                <input name="branch_code" required placeholder="e.g. HQ, PJ, KL"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Branch Name *</label>
                <input name="branch_name" required placeholder="e.g. Mandarin EDU HQ"
                       style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Contact Number</label>
                <input name="contact_number" style="width:100%;padding:10px;margin-bottom:12px;">

                <label>Email</label>
                <input type="email" name="email" style="width:100%;padding:10px;margin-bottom:20px;">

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
                    Save Branch
                </button>

                <a href="index.php" style="margin-left:10px;">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>