<?php
$pageTitle = 'Add Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('create', 'module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_branch_address_columns($pdo); // city / state address columns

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
    $city = trim($_POST['city'] ?? '');
    $state = trim($_POST['state'] ?? '');
    $postcode = trim($_POST['postcode'] ?? '');
    $country = trim($_POST['country'] ?? 'Malaysia');

    if ($branchCode === '' || $branchName === '') {
        $error = 'Please fill in branch code and branch name.';
    } else {
        try {
            $stmt = $pdo->prepare("
                INSERT INTO branches (
                    branch_code, branch_name, contact_number, email,
                    address1, address2, address3, address4, city, state, postcode, country, status
                ) VALUES (
                    :branch_code, :branch_name, :contact_number, :email,
                    :address1, :address2, :address3, :address4, :city, :state, :postcode, :country, 'ACTIVE'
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
                'city' => $city,
                'state' => $state,
                'postcode' => $postcode,
                'country' => $country
            ]);

            audit_log('CREATE_BRANCH', 'BRANCHES', 'Created branch ' . $branchName . ' (' . $branchCode . ')');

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
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Branch Code *</label>
                <input name="branch_code" required placeholder="e.g. HQ, PJ, KL"
                       class="form-control">

                <label>Branch Name *</label>
                <input name="branch_name" required placeholder="e.g. Mandarin EDU HQ"
                       class="form-control">

                <label>Contact Number</label>
                <input name="contact_number" class="form-control">

                <label>Email</label>
                <input type="email" name="email" class="form-control-lg">

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" class="form-control">

                <label>Address 2</label>
                <input name="address2" class="form-control">

                <label>Address 3</label>
                <input name="address3" class="form-control">

                <label>Address 4</label>
                <input name="address4" class="form-control">

                <label>City</label>
                <input name="city" class="form-control">

                <label>State</label>
                <input name="state" class="form-control">

                <label>Postcode</label>
                <input name="postcode" class="form-control">

                <label>Country</label>
                <input name="country" value="Malaysia" class="form-control-lg">

                <button type="submit" class="primary-btn">
                    Save Branch
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>