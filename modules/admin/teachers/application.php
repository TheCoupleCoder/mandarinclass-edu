<?php
/**
 * Admin — review one teacher application, then approve (creating the teacher
 * account) or decline it.
 *
 * The approve form is pre-filled from the application but the ADMIN decides the
 * things an applicant must never set for themselves: branches, hourly rate,
 * join date, and whether they appear on the public site. What the admin
 * submits — not what the visitor typed — is what gets created.
 *
 * ADMIN and SUPER_ADMIN only; see applications.php.
 */

// auth.php rather than header.php up here: every decision ends in a
// redirect(), so it must run before any markup is emitted (see
// modules/admin/enrolments/view.php for the full reasoning).
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/teacher-applications.php';

if (!teacher_application_can_review()) {
    redirect('modules/admin/teachers/index.php');
}

$db  = new Database();
$pdo = $db->connect();
ensure_teacher_applications_schema($pdo);

$applicationId = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM teacher_applications WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $applicationId]);
$app = $stmt->fetch();

if (!$app) {
    flash_set('error', 'That application no longer exists.');
    redirect('modules/admin/teachers/applications.php');
}

$error = '';

/* ------------------------------------------------------------- decisions -- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $action = $_POST['action'] ?? '';

    // New permission rules (once Teacher hiring is switched over).
    if (($action === 'approve' || $action === 'reject') && !access_tick('hiring.approve')) {
        render_error_page('You can see applications but not approve or reject them.', 403);
    }

    try {
        if ($action === 'approve') {
            $account = teacher_application_approve($pdo, $app, [
                'username'    => $_POST['username']    ?? '',
                'email'       => $_POST['email']       ?? '',
                'branch_ids'  => $_POST['branch_ids']  ?? [],
                'hourly_rate' => $_POST['hourly_rate'] ?? '',
                'join_date'   => $_POST['join_date']   ?? '',
                'is_public'   => !empty($_POST['is_public']),
                'admin_notes' => $_POST['admin_notes'] ?? '',
                'reviewed_by' => $_SESSION['user_id'] ?? null,
            ]);

            $auditBranchIds = array_values(array_filter(array_map('intval', (array)($_POST['branch_ids'] ?? []))));
            $auditBranchNames = '';
            if ($auditBranchIds) {
                $q = $pdo->prepare("SELECT GROUP_CONCAT(branch_name ORDER BY branch_name SEPARATOR ', ') FROM branches WHERE id IN (" . implode(',', array_fill(0, count($auditBranchIds), '?')) . ")");
                $q->execute($auditBranchIds);
                $auditBranchNames = (string)$q->fetchColumn();
            }
            $auditTeacher = $app['full_name'] . ' (' . $account['employee_code'] . ')';
            audit_log('APPROVE_TEACHER_APPLICATION', 'TEACHERS',
                'Approved teacher application ' . $app['reference_code'] . ' from ' . $app['full_name']
                . ' — created teacher ' . $auditTeacher
                . ($auditBranchNames !== '' ? ' for ' . $auditBranchNames : '')
                . (trim((string)($_POST['hourly_rate'] ?? '')) !== '' ? ', hourly rate ' . audit_money($_POST['hourly_rate']) : '')
                . (!empty($_POST['is_public']) ? ', shown on the public site' : ''),
                ['entity' => ['teacher', (int)$account['teacher_id'], $auditTeacher],
                 'branch' => $auditBranchIds[0] ?? null]);

            // After the commit: a mail timeout must not undo a correct account.
            $sent = send_teacher_application_approved_email($app, $account);

            flash_set('success',
                'Approved. Teacher ' . $account['employee_code'] . ' created with username '
                . $account['username'] . '. '
                . ($sent
                    ? 'The login details have been emailed to them.'
                    : 'EMAIL NOT SENT — the temporary password is ' . $account['temp_password']
                      . ' and is not stored anywhere, so pass it on now.'));

            redirect('modules/admin/teachers/application.php?id=' . $applicationId);

        } elseif ($action === 'reject') {
            teacher_application_reject($pdo, $app, [
                'admin_notes' => $_POST['admin_notes'] ?? '',
                'reviewed_by' => $_SESSION['user_id'] ?? null,
            ]);

            audit_log('REJECT_TEACHER_APPLICATION', 'TEACHERS',
                'Declined teacher application ' . $app['reference_code'] . ' from ' . $app['full_name']
                . (!empty($_POST['notify_applicant']) ? ' (applicant emailed)' : ' (applicant not emailed)'),
                ['entity' => ['teacher', 0, 'Applicant ' . $app['full_name'] . ' (' . $app['reference_code'] . ')'], 'branch' => null,
                 'changes' => [['Status', teacher_application_status_label((string)$app['status']), teacher_application_status_label('REJECTED')]]]);

            $sent = !empty($_POST['notify_applicant']) && send_teacher_application_rejected_email($app);

            flash_set('success', 'Marked as not taken forward.'
                . (!empty($_POST['notify_applicant'])
                    ? ($sent ? ' The applicant has been emailed.' : ' EMAIL NOT SENT (notifications are off or mail is not configured).')
                    : ' The applicant was not emailed.'));

            redirect('modules/admin/teachers/application.php?id=' . $applicationId);
        }
    } catch (RuntimeException $ex) {
        $error = $ex->getMessage();
    }

    $stmt->execute(['id' => $applicationId]);
    $app = $stmt->fetch() ?: $app;
}

/* --------------------------------------------------------------- display -- */

$status      = (string)$app['status'];
$branches    = teacher_application_branch_options($pdo);
$formats     = teacher_application_format_options();
$employments = teacher_application_employment_options();
$genders     = ['MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other'];
$prefBranchIds = teacher_application_branch_ids((string)$app['preferred_branch_ids']);
$prefBranchNames = teacher_application_branch_names($pdo, (string)$app['preferred_branch_ids']);

// After a failed POST keep what the admin typed — they just corrected something.
$posted        = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'approve';
$formUsername  = $_POST['username'] ?? teacher_application_suggest_username((string)$app['email']);
$formEmail     = $_POST['email'] ?? (string)$app['email'];
$formBranchIds = $posted ? array_map('intval', (array)($_POST['branch_ids'] ?? [])) : $prefBranchIds;
$formRate      = $_POST['hourly_rate'] ?? '';
$formJoinDate  = $_POST['join_date'] ?? app_today();
$formPublic    = $posted ? !empty($_POST['is_public']) : (bool)$app['consent_public'];
$formNotes     = $_POST['admin_notes'] ?? (string)($app['admin_notes'] ?? '');

$createdUser = null;
if ($status === 'APPROVED' && $app['created_teacher_id']) {
    $cu = $pdo->prepare("
        SELECT t.id AS teacher_id, t.employee_code, u.id AS user_id, u.username, u.email
        FROM teachers t INNER JOIN users u ON t.user_id = u.id
        WHERE t.id = :tid LIMIT 1
    ");
    $cu->execute(['tid' => (int)$app['created_teacher_id']]);
    $createdUser = $cu->fetch() ?: null;
}

$reviewer = null;
if ($app['reviewed_by']) {
    $rv = $pdo->prepare("SELECT full_name FROM users WHERE id = :id");
    $rv->execute(['id' => (int)$app['reviewed_by']]);
    $reviewer = $rv->fetchColumn() ?: null;
}

$pageTitle = 'Application ' . $app['reference_code'];
require_once __DIR__ . '/../../../includes/header.php';

/** One label/value row. Skips empties unless $showEmpty. */
function tapRow(string $label, ?string $value, bool $showEmpty = false): void
{
    $value = trim((string)$value);
    if ($value === '' && !$showEmpty) {
        return;
    }
    echo '<div class="enr-row"><dt>' . e($label) . '</dt><dd>' . ($value === '' ? '<span class="muted-text">—</span>' : nl2br(e($value))) . '</dd></div>';
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Teachers', 'href' => BASE_URL . '/modules/admin/teachers/index.php'],
                ['label' => 'Applications', 'href' => BASE_URL . '/modules/admin/teachers/applications.php'],
                ['label' => (string)$app['reference_code']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1><?php echo e((string)$app['full_name']); ?></h1>
            <p class="muted-text" style="margin:4px 0 0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <span style="font-family:ui-monospace,Menlo,Consolas,monospace;font-weight:700;"><?php echo e((string)$app['reference_code']); ?></span>
                <?php echo teacher_application_status_pill($status); ?>
            </p>
        </div>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div class="enr-review-grid">

            <!-- ───────────── left: what they submitted ───────────── -->
            <div>
                <div class="content-card">
                    <h2 style="margin-top:0;">The application</h2>
                    <dl class="enr-details">
                        <div class="enr-section">Applicant</div>
                        <?php
                        tapRow('Full name', (string)$app['full_name']);
                        tapRow('Chinese name', (string)$app['chinese_name']);
                        tapRow('Gender', $genders[$app['gender']] ?? '');
                        tapRow('Email', (string)$app['email'], true);
                        tapRow('Mobile', (string)$app['mobile_number'], true);
                        tapRow('Lives in', implode(', ', array_filter([$app['city'], $app['state']])));
                        ?>

                        <div class="enr-section">Where and how</div>
                        <?php
                        tapRow('Format', $formats[$app['teaching_format']] ?? '');
                        tapRow('Preferred branches', $prefBranchNames ? implode(', ', $prefBranchNames) : 'None — online only', true);
                        tapRow('Looking for', $employments[$app['employment_type']] ?? '');
                        tapRow('Availability', (string)$app['availability']);
                        ?>

                        <div class="enr-section">Experience</div>
                        <?php
                        tapRow('Years teaching', (string)(int)$app['years_of_experience'], true);
                        tapRow('Specialisation', (string)$app['specialization']);
                        tapRow('Languages', (string)$app['languages']);
                        tapRow('Qualifications', (string)$app['qualifications'], true);
                        tapRow('About them', (string)$app['biography']);
                        ?>
                        <?php if ($app['intro_video_url'] && teacher_video_url_is_valid((string)$app['intro_video_url'])): ?>
                            <div class="enr-row"><dt>Intro video</dt><dd>
                                <a href="<?php echo e((string)$app['intro_video_url']); ?>" target="_blank" rel="noopener noreferrer">Watch ↗</a>
                            </dd></div>
                        <?php endif; ?>

                        <div class="enr-section">Admin trail</div>
                        <?php
                        tapRow('Submitted', date('j M Y, g:i a', strtotime((string)$app['created_at'])));
                        tapRow('Consent', implode(', ', [
                            $app['consent_pdpa'] ? 'PDPA ✓' : 'PDPA ✗',
                            $app['consent_public'] ? 'Public profile ✓' : 'Public profile ✗',
                        ]));
                        tapRow('Reviewed', $app['reviewed_at']
                            ? date('j M Y, g:i a', strtotime((string)$app['reviewed_at'])) . ($reviewer ? ' by ' . $reviewer : '')
                            : '');
                        tapRow('Submitted from', (string)$app['submitted_ip']);
                        tapRow('Internal notes', (string)$app['admin_notes']);
                        ?>
                    </dl>
                </div>
            </div>

            <!-- ───────────── right: the decision ───────────── -->
            <div>
                <?php if ($status === 'APPROVED'): ?>
                    <div class="content-card">
                        <h2 style="margin-top:0;">✓ Approved</h2>
                        <?php if ($createdUser): ?>
                            <dl class="enr-details">
                                <div class="enr-section">Account created</div>
                                <?php
                                tapRow('Employee code', (string)$createdUser['employee_code']);
                                tapRow('Username', (string)$createdUser['username']);
                                tapRow('Email', (string)$createdUser['email']);
                                ?>
                            </dl>
                            <p class="muted-text" style="font-size:13px;">
                                The temporary password was emailed and is not stored. If they never received it,
                                use Reset password on the teacher.
                            </p>
                            <div class="rd-row" style="margin:6px 0 10px;">
                                <a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/teachers/edit.php?id=<?php echo (int)$createdUser['teacher_id']; ?>">Edit teacher</a>
                                <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/teachers/applications.php">Back to applications</a>
                            </div>
                        <?php else: ?>
                            <p class="muted-text">The teacher record created from this application has since been deleted.</p>
                        <?php endif; ?>
                    </div>

                <?php elseif ($status === 'NEW'): ?>

                    <!-- ── Approve ── -->
                    <div class="content-card">
                        <h2 style="margin-top:0;">Approve &amp; create teacher</h2>
                        <p class="muted-text" style="margin-top:0;">
                            Creates an active teacher account with their profile from this application, and emails
                            them a username and temporary password.
                        </p>

                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="approve">

                            <label>Username *</label>
                            <input type="text" name="username" class="form-control" required maxlength="50"
                                   pattern="[A-Za-z0-9._\-]{3,50}" value="<?php echo e($formUsername); ?>">

                            <label style="margin-top:14px;">Email *</label>
                            <input type="email" name="email" class="form-control" required value="<?php echo e($formEmail); ?>">
                            <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">Where the login details go. Must not already belong to another account.</p>

                            <label style="margin-top:14px;">Branches *</label>
                            <div style="display:grid;gap:6px;margin-top:4px;">
                                <?php foreach ($branches as $b): ?>
                                    <label style="display:flex;gap:8px;align-items:center;font-weight:400;">
                                        <input type="checkbox" name="branch_ids[]" value="<?php echo (int)$b['id']; ?>"
                                            <?php echo in_array((int)$b['id'], $formBranchIds, true) ? 'checked' : ''; ?>>
                                        <?php echo e((string)$b['branch_name']); ?>
                                        <?php if (in_array((int)$b['id'], $prefBranchIds, true)): ?>
                                            <span class="muted-text" style="font-size:12px;">(requested)</span>
                                        <?php endif; ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>

                            <label style="margin-top:14px;">Hourly rate (RM)</label>
                            <input type="number" name="hourly_rate" class="form-control" min="0" step="0.01"
                                   value="<?php echo e((string)$formRate); ?>" placeholder="Set later">

                            <label style="margin-top:14px;">Join date</label>
                            <input type="date" name="join_date" class="form-control" value="<?php echo e((string)$formJoinDate); ?>">

                            <?php if ($app['consent_public']): ?>
                                <label style="margin-top:14px;display:flex;gap:8px;align-items:center;font-weight:400;">
                                    <input type="checkbox" name="is_public" value="1" <?php echo $formPublic ? 'checked' : ''; ?>>
                                    Show on public website
                                </label>
                            <?php else: ?>
                                <p class="muted-text" style="font-size:12.5px;margin:14px 0 0;">
                                    They did <strong>not</strong> agree to a public profile, so they will be hidden from the website.
                                </p>
                            <?php endif; ?>

                            <label style="margin-top:14px;">Internal notes</label>
                            <textarea name="admin_notes" class="form-control" rows="2" placeholder="Not shown to the applicant."><?php echo e($formNotes); ?></textarea>

                            <button type="submit" class="primary-btn" style="width:100%;margin-top:16px;background:var(--success);"
                                    onclick="return confirm('Approve this application? A teacher account will be created and the login details emailed.');">
                                ✓ Approve &amp; create account
                            </button>
                        </form>
                    </div>

                    <!-- ── Decline ── -->
                    <div class="content-card">
                        <h2 style="margin-top:0;">Don’t take forward</h2>
                        <p class="muted-text" style="margin-top:0;">Closes the application. No account is created.</p>

                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="reject">

                            <label>Internal notes</label>
                            <textarea name="admin_notes" class="form-control" rows="2" placeholder="Why — not shown to the applicant."><?php echo e($formNotes); ?></textarea>

                            <label style="margin-top:14px;display:flex;gap:8px;align-items:center;font-weight:400;">
                                <input type="checkbox" name="notify_applicant" value="1" checked>
                                Email them a polite “not at this time” message
                            </label>

                            <button type="submit" class="primary-btn" style="width:100%;margin-top:16px;background:var(--danger);"
                                    onclick="return confirm('Close this application without creating an account?');">
                                ✕ Don’t take forward
                            </button>
                        </form>
                    </div>

                <?php else: ?>
                    <div class="content-card">
                        <h2 style="margin-top:0;">Not taken forward</h2>
                        <p class="muted-text">This application was closed without creating an account.</p>
                        <p><a class="btn-dark" href="<?php echo BASE_URL; ?>/modules/admin/teachers/applications.php">Back to applications</a></p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
