<?php
/**
 * Settings → Online registration. The registration fee quoted to visitors on
 * the public "Register" form (modules/public/enroll.php) and its payment page.
 *
 * Stored in app_settings (enrolment_registration_fee). Until it is saved here
 * the config/app.php value (ENROLMENT_REGISTRATION_FEE) is used. A change only
 * affects NEW registrations: each submission keeps the fee it was quoted.
 *
 * Separate from the "Registration" item on Settings → One-time fees, which is
 * the price the office charges by hand; shown here so the two can be kept in
 * step.
 *
 * Admin and super admin only.
 */
$pageTitle = 'Online registration';
require_once __DIR__ . '/../../../includes/header.php';

if (!access_gate('prices:edit', is_admin_role() && current_user_role() !== ROLE_BRANCH_ADMIN)) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/enrolment.php';
require_once __DIR__ . '/../../../includes/enrolment-review.php';
$pdo = (new Database())->connect();
ensure_app_settings_table($pdo);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $raw = trim((string)($_POST['registration_fee'] ?? ''));
    if (!preg_match('/^\d{1,5}(\.\d{1,2})?$/', $raw) || (float)$raw > 10000) {
        $error = 'Enter the fee in RM, e.g. 100 or 120.50 (up to RM 10,000).';
    } else {
        $before = enrolment_registration_fee($pdo);
        $after  = round((float)$raw, 2);
        set_app_setting($pdo, 'enrolment_registration_fee', number_format($after, 2, '.', ''));
        audit_log('UPDATE_SETTING', 'SETTINGS', 'Changed the online registration fee', [
            'entity' => ['setting', 0, 'Online registration'],
            'changes' => [['Registration fee', audit_money($before), audit_money($after)]],
        ]);
        $success = 'Saved. New registrations are quoted RM ' . number_format($after, 2) . '. Registrations already submitted keep their fee.';
    }
}

$current    = enrolment_registration_fee($pdo);
$isSaved    = get_app_setting($pdo, 'enrolment_registration_fee') !== null;
$catalog    = null;
try {
    $catalog = enrolment_registration_fee_catalog($pdo);
} catch (Throwable $e) {
    $catalog = null; // fee_catalog not set up yet
}
$catalogDiffers = $catalog && round((float)$catalog['amount'], 2) !== round($current, 2);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Online registration</h1>
        <div class="user-info"><a href="<?php echo BASE_URL; ?>/modules/admin/settings/index.php">← Settings</a></div>
    </div>
    <div class="page-content rd-stack">
        <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert-success"><?php echo e($success); ?></div><?php endif; ?>

        <form method="post" class="rd-card rd-stack" style="max-width:640px;">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <div>
                <h2 class="rd-h2" style="margin:0;">Registration fee</h2>
                <div class="rd-sub">What visitors pay when they register a student through the public form on the website.</div>
            </div>
            <div class="rd-field">
                <label for="regFee">Fee (RM)</label>
                <input id="regFee" class="rd-input" type="text" inputmode="decimal" name="registration_fee" maxlength="8"
                       value="<?php echo e((string)($_POST['registration_fee'] ?? number_format($current, 2, '.', ''))); ?>" style="width:140px;" required>
            </div>
            <?php if (!$isSaved && !$success): ?>
                <div class="rd-muted rd-small">Not changed here yet — using the default from the website's setup file.</div>
            <?php endif; ?>
            <ul class="rd-muted" style="margin:0;padding-left:18px;line-height:1.6;">
                <li>Only new registrations use a changed fee. Anyone who already submitted keeps the fee they were quoted.</li>
                <li>When you approve an online registration, it is booked in billing at the amount the student actually paid.</li>
            </ul>
            <?php if ($catalog): ?>
                <div class="<?php echo $catalogDiffers ? 'rd-notice' : 'rd-muted rd-small'; ?>">
                    The office's own registration fee (Settings → One-time fees → <?php echo e($catalog['name']); ?>) is
                    <strong>RM <?php echo e(number_format((float)$catalog['amount'], 2)); ?></strong>.
                    <?php if ($catalogDiffers): ?>It's different from the online fee — change one so they match, unless that's on purpose.
                    <a href="<?php echo BASE_URL; ?>/modules/admin/packages/fees.php">Open One-time fees</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <div><button type="submit" class="rd-btn rd-btn-primary">Save</button></div>
        </form>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
