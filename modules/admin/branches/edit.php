<?php
$pageTitle = 'Edit Branch';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_branches');
require_permission('edit', 'module_branches');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_branch_address_columns($pdo); // city / state address columns
ensure_branch_short_codes($pdo);     // short form that starts student codes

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
    $shortCode  = strtoupper(trim($_POST['short_code'] ?? ''));

    if ($branchCode === '' || $branchName === '') {
        $error = 'Please fill in branch code and branch name.';
    } elseif ($shortCode !== '' && !preg_match('/^[A-Z]{1,6}$/', $shortCode)) {
        $error = 'Short form must be 1 to 6 letters, e.g. MLW.';
    } else {
        try {
            $stmt = $pdo->prepare("
                UPDATE branches
                SET
                    branch_code = :branch_code,
                    short_code = :short_code,
                    branch_name = :branch_name,
                    contact_number = :contact_number,
                    email = :email,
                    address1 = :address1,
                    address2 = :address2,
                    address3 = :address3,
                    address4 = :address4,
                    city = :city,
                    state = :state,
                    postcode = :postcode,
                    country = :country,
                    status = :status
                WHERE id = :id
            ");

            $stmt->execute([
                'branch_code' => $branchCode,
                'short_code' => $shortCode !== '' ? $shortCode : null,
                'branch_name' => $branchName,
                'contact_number' => trim($_POST['contact_number'] ?? ''),
                'email' => trim($_POST['email'] ?? ''),
                'address1' => trim($_POST['address1'] ?? ''),
                'address2' => trim($_POST['address2'] ?? ''),
                'address3' => trim($_POST['address3'] ?? ''),
                'address4' => trim($_POST['address4'] ?? ''),
                'city' => trim($_POST['city'] ?? ''),
                'state' => trim($_POST['state'] ?? ''),
                'postcode' => trim($_POST['postcode'] ?? ''),
                'country' => trim($_POST['country'] ?? ''),
                'status' => $_POST['status'],
                'id' => $id
            ]);

            audit_log('UPDATE_BRANCH', 'BRANCHES', 'Updated branch ID ' . $id . ' (' . $branchName . ')');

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
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Branch Code *</label>
                <input name="branch_code" value="<?php echo e($branch['branch_code']); ?>" required
                       class="form-control">

                <label>Short form</label>
                <input name="short_code" value="<?php echo e($branch['short_code'] ?? ''); ?>" maxlength="6"
                       placeholder="e.g. MLW" class="form-control" style="text-transform:uppercase;">
                <p class="muted-text" style="margin:-6px 0 12px;">Letters only. New student codes start with it (MLW001, MLW002 …). Existing students keep their codes.</p>

                <label>Branch Name *</label>
                <input name="branch_name" value="<?php echo e($branch['branch_name']); ?>" required
                       class="form-control">

                <label>Contact Number</label>
                <input name="contact_number" value="<?php echo e($branch['contact_number']); ?>"
                       class="form-control">

                <label>Email</label>
                <input type="email" name="email" value="<?php echo e($branch['email']); ?>"
                       class="form-control-lg">

                <h3>Address</h3>

                <label>Address 1</label>
                <input name="address1" value="<?php echo e($branch['address1']); ?>" class="form-control">

                <label>Address 2</label>
                <input name="address2" value="<?php echo e($branch['address2']); ?>" class="form-control">

                <label>Address 3</label>
                <input name="address3" value="<?php echo e($branch['address3']); ?>" class="form-control">

                <label>Address 4</label>
                <input name="address4" value="<?php echo e($branch['address4']); ?>" class="form-control">

                <label>City</label>
                <input name="city" value="<?php echo e($branch['city'] ?? ''); ?>" class="form-control">

                <label>State</label>
                <input name="state" value="<?php echo e($branch['state'] ?? ''); ?>" class="form-control">

                <label>Postcode</label>
                <input name="postcode" value="<?php echo e($branch['postcode']); ?>" class="form-control">

                <label>Country</label>
                <input name="country" value="<?php echo e($branch['country']); ?>" class="form-control">

                <label>Status</label>
                <select name="status" required class="form-control-lg">
                    <option value="ACTIVE" <?php echo $branch['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $branch['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <button type="submit" class="primary-btn">
                    Update Branch
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>