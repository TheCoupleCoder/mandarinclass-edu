<?php
/**
 * Settings → Teaching rules. Values the office sets once for the whole centre:
 *
 *   max_teachers_per_class — how many teachers may co-teach one in-person class
 *       date (class_session_teacher_assignments rows per occurrence). Teachers
 *       can sign up ("Co-teach") until it is reached; the office can't go over it
 *       either. Lowering it never removes anyone already signed up — classes
 *       over the new limit just take no more teachers. Online classes are always
 *       run by one teacher.
 *
 * Admin and super admin only (a branch admin's change would reach every branch).
 */
$pageTitle = 'Teaching rules';
require_once __DIR__ . '/../../../includes/header.php';

if (!access_gate('setup:edit', is_admin_role() && current_user_role() !== ROLE_BRANCH_ADMIN)) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_app_settings_table($pdo);

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $max = filter_var($_POST['max_teachers_per_class'] ?? '', FILTER_VALIDATE_INT);
    if ($max === false || $max < 1 || $max > 10) {
        $error = 'Choose a number from 1 to 10.';
    } else {
        $before = max_teachers_per_class($pdo);
        set_app_setting($pdo, 'max_teachers_per_class', (string)$max);
        audit_log('UPDATE_SETTING', 'SETTINGS', 'Changed how many teachers can teach one class date', [
            'entity' => ['setting', 0, 'Teaching rules'],
            'changes' => [['Teachers per class date', (string)$before, (string)$max]],
        ]);
        $success = $max === 1
            ? 'Saved. Each class date now has one teacher.'
            : 'Saved. Up to ' . $max . ' teachers can now teach the same class date.';
    }
}

$current = max_teachers_per_class($pdo);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Teaching rules</h1>
        <div class="user-info"><a href="<?php echo BASE_URL; ?>/modules/admin/settings/index.php">← Settings</a></div>
    </div>
    <div class="page-content rd-stack">
        <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert-success"><?php echo e($success); ?></div><?php endif; ?>

        <form method="post" class="rd-card rd-stack" style="max-width:640px;">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
            <div>
                <h2 class="rd-h2" style="margin:0;">Teachers per class</h2>
                <div class="rd-sub">The most teachers who can teach the same in-person class on one date, together.</div>
            </div>
            <div class="rd-field">
                <label for="maxT">Maximum teachers per class date</label>
                <input id="maxT" class="rd-input" type="number" name="max_teachers_per_class" min="1" max="10" step="1"
                       value="<?php echo e((string)($_POST['max_teachers_per_class'] ?? $current)); ?>" style="width:120px;" required>
            </div>
            <ul class="rd-muted" style="margin:0;padding-left:18px;line-height:1.6;">
                <li>Teachers can sign up for a class (“Co-teach”) until this many have signed up. The office can't go over it either.</li>
                <li>Every co-teacher checks in and out for their own hours, from their check-in to their check-out.</li>
                <li>Students are not split between teachers: any of them can mark attendance for the whole class.</li>
                <li>Lowering the number doesn't remove anyone already signed up.</li>
                <li>Online classes are always run by one teacher.</li>
            </ul>
            <div><button type="submit" class="rd-btn rd-btn-primary">Save</button></div>
        </form>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
