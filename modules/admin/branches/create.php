<?php
$pageTitle = 'Add Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('create', 'module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_branch_address_columns($pdo); // city / state address columns
ensure_branch_short_codes($pdo);     // short form that starts student codes

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $branchCode = strtoupper(trim($_POST['branch_code'] ?? ''));
    $branchName = trim($_POST['branch_name'] ?? '');
    $shortCode = strtoupper(trim($_POST['short_code'] ?? ''));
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
    } elseif ($shortCode !== '' && !preg_match('/^[A-Z]{1,6}$/', $shortCode)) {
        $error = 'Short form must be 1 to 6 letters, e.g. MLW.';
    } else {
        if ($shortCode === '') {
            $shortCode = branch_default_short_code($branchName);
        }
        try {
            $stmt = $pdo->prepare("
                INSERT INTO branches (
                    branch_code, short_code, branch_name, contact_number, email,
                    address1, address2, address3, address4, city, state, postcode, country, status
                ) VALUES (
                    :branch_code, :short_code, :branch_name, :contact_number, :email,
                    :address1, :address2, :address3, :address4, :city, :state, :postcode, :country, 'ACTIVE'
                )
            ");

            $stmt->execute([
                'branch_code' => $branchCode,
                'short_code' => $shortCode,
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

            $newBranchId = (int)$pdo->lastInsertId();
            $auditAddress = implode(', ', array_filter([$address1, $address2, $address3, $address4, $postcode, $city, $state], fn($v) => $v !== ''));
            audit_log('CREATE_BRANCH', 'BRANCHES',
                'Added branch ' . $branchName . ' (' . $branchCode . ', short form ' . $shortCode . ')'
                . ($auditAddress !== '' ? ' at ' . $auditAddress : ''),
                ['entity' => ['branch', $newBranchId, $branchName], 'branch' => $newBranchId]);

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

                <label>Short form</label>
                <input name="short_code" maxlength="6" placeholder="e.g. MLW" class="form-control"
                       style="text-transform:uppercase;">
                <p class="muted-text" style="margin:-6px 0 12px;">Letters only. Student codes at this branch start with it (MLW001, MLW002 …). Leave empty to use the branch name's initials.</p>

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