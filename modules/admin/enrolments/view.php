<?php
/**
 * Admin — review one public registration: read it, look at the receipts, then
 * approve (creating the account and the enrolment) or reject it.
 *
 * The approve form is PRE-FILLED FROM THE SUBMISSION BUT FULLY EDITABLE, which
 * is the central design decision here. The visitor typed their own details into
 * a form on the open internet: the IC may be blank (the public form says it can
 * be left for later), the email may be one the family already has an account
 * under, and they may have picked no class at all. Approving has to be possible
 * in all of those cases without sending the admin off to another screen, so the
 * account fields are editable here and what the admin submits — not what the
 * visitor typed — is what gets created.
 *
 * Permissions ride on module_students; see index.php for why.
 */

// auth.php rather than header.php up here, on purpose. header.php emits
// <!DOCTYPE html> the moment it is included, and every approve/reject below
// finishes with a redirect(); PHP's output_buffering (4096 bytes in this
// deployment) is the only thing that stops "headers already sent", and a page
// with a sidebar comfortably exceeds 4KB. Doing the whole decision before any
// markup exists removes the dependency instead of gambling on buffer size.
// header.php is included further down, once there is nothing left to redirect.
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('view', 'module_students');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/enrolment-review.php';
require_once __DIR__ . '/../../../includes/receipt.php';

$db  = new Database();
$pdo = $db->connect();

ensure_enrolment_schema($pdo);

$submissionId = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM enrolment_submissions WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $submissionId]);
$sub = $stmt->fetch();

if (!$sub) {
    flash_set('error', 'That registration no longer exists.');
    redirect('modules/admin/enrolments/index.php');
}

// Branch admin: only registrations addressed to their own branch. A submission
// with no branch on it (the visitor did not pick one) stays with head office.
if (is_branch_scoped()) {
    require_branch_access((int)($sub['branch_id'] ?? 0));
}

$error = '';

/* ------------------------------------------------------------- decisions -- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    // Approving creates a user account and enrols a student — a create action,
    // not a view one, so it is checked separately from the page's view gate.
    require_permission('create', 'module_students');

    $action = $_POST['action'] ?? '';

    // New permission rules (once Registrations is switched over): approving
    // needs the "Approve registrations" tick.
    if (($action === 'approve' || $action === 'reject') && !access_tick('registrations.approve')) {
        render_error_page('You can see registrations but not approve or reject them.', 403);
    }

    // Approving stamps a branch onto the new student — never another branch's.
    if ($action === 'approve' && !can_access_branch((int)($_POST['branch_id'] ?? 0))) {
        render_error_page('You may only approve registrations into your own branch.', 403);
    }
    // ...and the class, if one is picked, must be one the picker offers
    // (active, and at a branch this person looks after).
    $approveClassId = (int)($_POST['class_id'] ?? 0);
    if ($action === 'approve' && $approveClassId > 0
        && !in_array($approveClassId, array_map('intval', array_column(enrolment_selectable_classes($pdo), 'id')), true)) {
        render_error_page('You may only put the new student into a class at your own branch.', 403);
    }

    try {
        if ($action === 'approve') {
            $account = enrolment_approve($pdo, $sub, [
                'id_number'       => $_POST['id_number']       ?? '',
                'username'        => $_POST['username']        ?? '',
                'email'           => $_POST['email']           ?? '',
                'branch_id'       => $_POST['branch_id']       ?? 0,
                'class_id'        => $_POST['class_id']        ?? 0,
                'enrollment_date' => $_POST['enrollment_date'] ?? '',
                'admin_notes'     => $_POST['admin_notes']     ?? '',
                'reviewed_by'     => $_SESSION['user_id'] ?? null,
            ]);

            // Redesign: the level can be set in the same step (optional).
            $approveLevelId = (int)($_POST['level_id'] ?? 0);
            if ($approveLevelId > 0) {
                ensure_student_levels_schema($pdo);
                assign_student_level($pdo, (int)$account['student_id'], $approveLevelId, (int)($_SESSION['user_id'] ?? 0), 'Set when the registration was approved');
            }
            // Names for the log: branch, class and level picked on approval.
            $auditNames = $pdo->prepare("
                SELECT (SELECT branch_name FROM branches WHERE id = :b) AS branch_name,
                       (SELECT CONCAT(class_name, ' (', class_code, ')') FROM classes WHERE id = :c) AS class_label,
                       (SELECT CONCAT(p.name, ' ', l.name) FROM levels l JOIN programmes p ON p.id = l.programme_id WHERE l.id = :l) AS level_label
            ");
            $auditNames->execute(['b' => (int)($_POST['branch_id'] ?? 0), 'c' => (int)$account['class_id'], 'l' => $approveLevelId]);
            $auditNames = $auditNames->fetch() ?: [];
            $auditStudent = $sub['full_name'] . ' (' . $account['student_code'] . ')';
            $auditWhere = ' at ' . ($auditNames['branch_name'] ?? 'branch #' . (int)($_POST['branch_id'] ?? 0))
                . (!empty($auditNames['class_label']) ? ', in ' . $auditNames['class_label'] : ', no class yet')
                . (!empty($auditNames['level_label']) ? ', level ' . $auditNames['level_label'] : '');
            audit_log('APPROVE_ENROLMENT', 'ENROLMENT',
                'Approved registration ' . $sub['reference_code'] . ' from ' . $sub['full_name']
                . ' — created student ' . $auditStudent . $auditWhere,
                ['entity' => ['registration', $submissionId, '#' . $submissionId . ' · ' . $sub['full_name']],
                 'branch' => (int)($_POST['branch_id'] ?? 0),
                 'changes' => [['Status', audit_words($sub['status']), 'Completed']]]);
            // Same event on the new student's own history.
            audit_log('CREATE_USER', 'STUDENTS',
                'Added new student ' . $auditStudent . ' from online registration ' . $sub['reference_code'] . $auditWhere,
                ['entity' => ['student', (int)$account['student_id'], $auditStudent], 'branch' => (int)($_POST['branch_id'] ?? 0)]);

            // Sent after the commit, never inside it: a mail timeout must not
            // roll back an account that was created correctly.
            $sessions = $account['class_id'] > 0
                ? enrolment_sessions_for_class($pdo, (int)$account['class_id'])
                : [];
            $sent = send_enrolment_approved_email($sub, $account, $sessions);

            // The registration fee they already paid gets its own receipt, the
            // same one every other payment in the system produces. Separate from
            // the welcome email above: one is "you're enrolled", the other is
            // the document a parent files for reimbursement.
            if (!empty($account['receipt_txn_id'])) {
                send_payment_receipt($pdo, (int)$account['receipt_txn_id']);
            }

            flash_set('success',
                'Approved. Student ' . $account['student_code'] . ' created with username '
                . $account['username'] . '. '
                . ($sent
                    ? 'The login details have been emailed to them.'
                    : 'EMAIL NOT SENT — the temporary password is ' . $account['temp_password']
                      . ' and is not stored anywhere, so pass it on now.'));

            redirect('modules/admin/enrolments/view.php?id=' . $submissionId);

        } elseif ($action === 'reject') {
            $reason = (string)($_POST['rejection_reason'] ?? '');

            enrolment_reject($pdo, $sub, $reason, [
                'admin_notes' => $_POST['admin_notes'] ?? '',
                'reviewed_by' => $_SESSION['user_id'] ?? null,
            ]);

            audit_log('REJECT_ENROLMENT', 'ENROLMENT',
                'Sent registration ' . $sub['reference_code'] . ' from ' . $sub['full_name']
                . ' back for new payment proof. Reason: ' . mb_substr(trim($reason), 0, 300),
                ['entity' => ['registration', $submissionId, '#' . $submissionId . ' · ' . $sub['full_name']],
                 'branch' => !empty($sub['branch_id']) ? (int)$sub['branch_id'] : null,
                 'changes' => [['Status', audit_words($sub['status']), 'Rejected']]]);

            // Re-read so the email quotes the stored reason, not the raw POST.
            $fresh = $pdo->prepare("SELECT * FROM enrolment_submissions WHERE id = :id LIMIT 1");
            $fresh->execute(['id' => $submissionId]);
            $updated = $fresh->fetch();

            $sent = $updated
                ? send_enrolment_rejected_email($updated, (string)$updated['rejection_reason'])
                : false;

            flash_set('success', $sent
                ? 'Sent back to the applicant with your reason — they have been emailed a link to upload a new receipt.'
                : 'Marked as needing more proof. EMAIL NOT SENT (notifications are off or mail is not configured) — please contact them directly.');

            redirect('modules/admin/enrolments/view.php?id=' . $submissionId);
        }
    } catch (RuntimeException $ex) {
        // enrolment_approve()/_reject() throw these with admin-readable text.
        $error = $ex->getMessage();
    }

    // Re-read after a failed attempt so the page reflects reality, not the
    // stale row we loaded before the POST.
    $stmt->execute(['id' => $submissionId]);
    $sub = $stmt->fetch() ?: $sub;
}

/* --------------------------------------------------------------- display -- */

$proofs     = enrolment_proofs_for_submission($pdo, $submissionId);
$status     = (string)$sub['status'];
$inQueue    = enrolment_awaiting_review($status);
$classes    = enrolment_selectable_classes($pdo);
$branches   = selectable_branches($pdo); // branch admin: their own branch only
$goalLabels = enrolment_goal_labels($sub['goals']);

$formats     = enrolment_class_format_options();
$experiences = enrolment_experience_options();
$relations   = enrolment_relationship_options();
$genders     = enrolment_gender_options();
$referrals   = enrolment_referral_options();

// What the visitor asked for, if anything — used to preselect the class picker.
$requested = !empty($sub['class_session_id'])
    ? enrolment_class_for_session($pdo, (int)$sub['class_session_id'])
    : null;

// After a failed POST, keep what the admin typed rather than resetting to the
// submission values — they have usually just corrected the thing that failed.
$formIdNumber = $_POST['id_number'] ?? (string)($sub['id_number'] ?? '');
$formUsername = $_POST['username'] ?? enrolment_username_from_id_number((string)($sub['id_number'] ?? ''));
$formEmail    = $_POST['email']    ?? (string)$sub['email'];
$formBranch   = (int)($_POST['branch_id'] ?? $sub['branch_id'] ?? 0);
$formClass    = (int)($_POST['class_id']  ?? ($requested['class_id'] ?? 0));
$formDate     = $_POST['enrollment_date'] ?? app_today();
$formNotes    = $_POST['admin_notes'] ?? (string)($sub['admin_notes'] ?? '');
$formReason   = $_POST['rejection_reason'] ?? '';

// The account and class created by an approval, for the completed view.
$createdUser = null;
$createdSessions = [];
$createdPayment = null;
if ($status === 'COMPLETED' && $sub['created_student_id']) {
    $cu = $pdo->prepare("
        SELECT u.id AS user_id, u.username, u.email, u.full_name, s.id AS student_id, s.student_code
        FROM students s INNER JOIN users u ON s.user_id = u.id
        WHERE s.id = :sid LIMIT 1
    ");
    $cu->execute(['sid' => (int)$sub['created_student_id']]);
    $createdUser = $cu->fetch() ?: null;

    $cls = $pdo->prepare("SELECT class_id FROM student_classes WHERE student_id = :sid");
    $cls->execute(['sid' => (int)$sub['created_student_id']]);
    foreach ($cls->fetchAll() as $row) {
        foreach (enrolment_sessions_for_class($pdo, (int)$row['class_id']) as $session) {
            $createdSessions[] = $session;
        }
    }

    // The billing record the approval booked, so the reviewer can see the money
    // landed somewhere the reports read — and click through to check.
    if (!empty($sub['created_payment_id'])) {
        $pay = $pdo->prepare("
            SELECT scp.id, scp.item_label, scp.amount_paid, scp.payment_status,
                   pt.payment_date, pt.payment_method, pt.reference_no
            FROM student_class_payments scp
            LEFT JOIN payment_transactions pt ON pt.student_class_payment_id = scp.id
            WHERE scp.id = :pid
            ORDER BY pt.id LIMIT 1
        ");
        $pay->execute(['pid' => (int)$sub['created_payment_id']]);
        $createdPayment = $pay->fetch() ?: null;
    }
}

$pageTitle = 'Registration ' . $sub['reference_code'];
require_once __DIR__ . '/../../../includes/header.php';

/** One label/value row in the details panel. Skips empties rather than printing "—" forests. */
function enrRow(string $label, ?string $value, bool $showEmpty = false): void
{
    $value = trim((string)$value);
    if ($value === '' && !$showEmpty) {
        return;
    }
    echo '<div class="enr-row"><dt>' . e($label) . '</dt><dd>' . ($value === '' ? '<span class="muted-text">—</span>' : nl2br(e($value))) . '</dd></div>';
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<?php
// Redesign: levels for the approve form, and the other registrations still
// waiting (so the reviewer can move straight to the next one).
$approveLevels = $pdo->query("
    SELECT l.id, l.name AS level_name, p.name AS programme_name
    FROM levels l JOIN programmes p ON l.programme_id = p.id
    WHERE l.status = 'ACTIVE' ORDER BY p.name, l.sort_order, l.name
")->fetchAll();
$queueParams = [];
$queueStmt = $pdo->prepare("
    SELECT id, full_name, reference_code, status FROM enrolment_submissions
    WHERE status IN ('PAID', 'AMEND') AND id <> :me" . branch_scope_sql('branch_id', $queueParams) . "
    ORDER BY COALESCE(paid_at, created_at), id LIMIT 8
");
$queueStmt->execute(array_merge($queueParams, ['me' => $submissionId]));
$queue = $queueStmt->fetchAll();
?>
<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Registrations', 'href' => BASE_URL . '/modules/admin/enrolments/index.php'],
                ['label' => (string)$sub['reference_code']],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1><?php echo e((string)$sub['full_name']); ?></h1>
            <p class="muted-text" style="margin:4px 0 0;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <span style="font-family:ui-monospace,Menlo,Consolas,monospace;font-weight:700;">
                    <?php echo e((string)$sub['reference_code']); ?>
                </span>
                <?php echo enrolment_status_pill($status); ?>
                <?php if ((int)$sub['rejection_count'] > 0): ?>
                    <span class="pill pill-danger" style="font-size:11px;">
                        sent back <?php echo (int)$sub['rejection_count']; ?>×
                    </span>
                <?php endif; ?>
            </p>
        </div>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <?php if ($queue): ?>
            <div class="rd-row" style="margin-bottom:16px;gap:8px;" role="navigation" aria-label="Other registrations waiting">
                <span class="rd-muted rd-small">Also waiting (<?php echo count($queue); ?>):</span>
                <?php foreach ($queue as $q): ?>
                    <a class="rd-pill" href="view.php?id=<?php echo (int)$q['id']; ?>"><?php echo e($q['full_name']); ?> <span class="rd-pill-sub">· <?php echo e($q['reference_code']); ?></span></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <?php if ($status === 'PENDING'): ?>
            <div class="alert-notice">
                <strong>No payment yet.</strong> This applicant has not uploaded a receipt, so there is
                nothing to approve. They hold a private link to the payment page and can still pay.
            </div>
        <?php elseif ($status === 'REJECTED'): ?>
            <div class="alert-warning">
                <strong>Waiting on the applicant.</strong> They were asked for better proof and have not
                uploaded anything new yet. When they do, this moves back into the review queue.
                <?php if ($sub['rejection_reason']): ?>
                    <br><br><strong>What they were told:</strong><br>
                    <?php echo nl2br(e((string)$sub['rejection_reason'])); ?>
                <?php endif; ?>
            </div>
        <?php elseif ($status === 'AMEND'): ?>
            <div class="alert-notice">
                <strong>New proof submitted.</strong> This was sent back once already and the applicant has
                uploaded a replacement receipt — the newest one is at the top of the list below.
            </div>
        <?php endif; ?>

        <div class="enr-review-grid">

            <!-- ───────────────────── left: what they submitted ───────────────────── -->
            <div>
                <div class="content-card">
                    <h2 style="margin-top:0;">The registration</h2>

                    <dl class="enr-details">
                        <div class="enr-section">Student</div>
                        <?php
                        enrRow('Full name', (string)$sub['full_name']);
                        enrRow('Preferred name', (string)$sub['preferred_name']);
                        enrRow('Chinese name', (string)$sub['chinese_name']);
                        enrRow('Date of birth', $sub['date_of_birth']
                            ? date('j M Y', strtotime((string)$sub['date_of_birth']))
                              . ' (age ' . (new DateTime((string)$sub['date_of_birth']))->diff(new DateTime(app_today()))->y . ')'
                            : '');
                        enrRow('Gender', $genders[$sub['gender']] ?? '');
                        enrRow('IC / Passport', (string)$sub['id_number'], true);
                        enrRow('Nationality', (string)$sub['nationality']);
                        enrRow('School / company', (string)$sub['school_name']);
                        enrRow('Enrolling for', $sub['enrol_for'] === 'CHILD' ? 'A child / dependant' : 'Themselves (adult)');
                        ?>

                        <?php if ($sub['guardian_name'] || $sub['guardian_mobile']): ?>
                            <div class="enr-section">Parent / guardian</div>
                            <?php
                            enrRow('Name', (string)$sub['guardian_name']);
                            enrRow('Relationship', $relations[$sub['guardian_relationship']] ?? '');
                            enrRow('Mobile', (string)$sub['guardian_mobile']);
                            enrRow('Email', (string)$sub['guardian_email']);
                            ?>
                        <?php endif; ?>

                        <div class="enr-section">Contact</div>
                        <?php
                        enrRow('Email', (string)$sub['email'], true);
                        enrRow('Mobile', (string)$sub['mobile_number'], true);
                        $addr = array_filter([
                            $sub['address1'], $sub['address2'],
                            trim(($sub['postcode'] ?? '') . ' ' . ($sub['city'] ?? '')),
                            $sub['state'],
                        ]);
                        enrRow('Address', implode("\n", $addr));
                        ?>

                        <div class="enr-section">What they want</div>
                        <?php
                        enrRow('Class requested', $requested ? enrolment_session_label($requested) : 'None chosen — please pick one');
                        enrRow('Branch', $requested['branch_name'] ?? '');
                        enrRow('Class format', $formats[$sub['class_format']] ?? '');
                        enrRow('Preferred start', $sub['preferred_start'] ? date('j M Y', strtotime((string)$sub['preferred_start'])) : '');
                        enrRow('Mandarin background', $experiences[$sub['experience']] ?? '');
                        enrRow('Prior study', (string)$sub['prior_study']);
                        enrRow('HSK level', (string)$sub['hsk_level']);
                        enrRow('Main goal', implode(', ', $goalLabels));
                        enrRow('Notes from them', (string)$sub['notes']);
                        ?>

                        <div class="enr-section">Admin trail</div>
                        <?php
                        enrRow('Submitted', date('j M Y, g:i a', strtotime((string)$sub['created_at'])));
                        enrRow('Paid', $sub['paid_at']
                            ? 'RM ' . number_format((float)$sub['amount_paid'], 2) . ' on ' . date('j M Y, g:i a', strtotime((string)$sub['paid_at']))
                            : 'Not yet');
                        enrRow('Payer note', (string)$sub['payer_note']);
                        enrRow('Heard about us via', $referrals[$sub['referral_source']] ?? '');
                        enrRow('Referred by', (string)$sub['referral_name']);
                        enrRow('Consent', implode(', ', array_filter([
                            $sub['consent_pdpa']  ? 'PDPA ✓' : 'PDPA ✗',
                            $sub['consent_terms'] ? 'Terms ✓' : 'Terms ✗',
                            $sub['consent_media'] ? 'Photos ✓' : 'Photos ✗',
                        ])));
                        enrRow('Submitted from', (string)$sub['submitted_ip']);
                        enrRow('Internal notes', (string)$sub['admin_notes']);
                        ?>
                    </dl>
                </div>

                <!-- ───────────────────── receipts ───────────────────── -->
                <div class="content-card">
                    <h2 style="margin-top:0;">
                        Payment receipts
                        <span class="muted-text" style="font-weight:400;font-size:14px;">
                            (<?php echo count($proofs); ?>)
                        </span>
                    </h2>

                    <?php if (!$proofs): ?>
                        <p class="muted-text" style="padding:20px 0;">Nothing uploaded yet.</p>
                    <?php else: ?>
                        <?php foreach ($proofs as $i => $proof): ?>
                            <?php
                            $ext     = strtolower(pathinfo((string)$proof['filename'], PATHINFO_EXTENSION));
                            $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
                            $fileUrl = enrolment_proof_url((string)$proof['filename']);
                            ?>
                            <div class="enr-proof">
                                <div class="enr-proof-head">
                                    <div>
                                        <strong><?php echo e((string)$proof['original_name']); ?></strong>
                                        <?php if ($i === 0 && count($proofs) > 1): ?>
                                            <span class="pill pill-info" style="font-size:11px;">newest</span>
                                        <?php endif; ?>
                                        <br>
                                        <span class="muted-text" style="font-size:12px;">
                                            <?php echo e(date('j M Y, g:i a', strtotime((string)$proof['uploaded_at']))); ?>
                                            · <?php echo e(number_format(((int)$proof['size_bytes']) / 1024)); ?> KB
                                            · <?php echo e(strtoupper($ext)); ?>
                                        </span>
                                    </div>
                                    <a class="btn-link" href="<?php echo e($fileUrl); ?>" target="_blank" rel="noopener noreferrer">
                                        Open full size ↗
                                    </a>
                                </div>

                                <?php if ($isImage): ?>
                                    <!-- Inline so the reviewer can read the amount without leaving
                                         the page; the link above opens it full size for anything
                                         that needs a closer look. -->
                                    <a href="<?php echo e($fileUrl); ?>" target="_blank" rel="noopener noreferrer">
                                        <img class="enr-proof-img" src="<?php echo e($fileUrl); ?>"
                                             alt="Payment receipt uploaded <?php echo e(date('j M Y', strtotime((string)$proof['uploaded_at']))); ?>">
                                    </a>
                                <?php else: ?>
                                    <!-- A PDF is not previewed inline on purpose: rendering an
                                         uploaded document in an iframe on an admin page hands
                                         attacker-controlled content a frame inside the portal. -->
                                    <p class="muted-text" style="margin:10px 0 0;">
                                        PDF — use “Open full size” to view it in a new tab.
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ───────────────────── right: the decision ───────────────────── -->
            <div>
                <?php if ($status === 'COMPLETED'): ?>

                    <div class="content-card">
                        <h2 style="margin-top:0;">✓ Completed</h2>
                        <p class="muted-text">
                            Approved <?php echo e($sub['reviewed_at'] ? date('j M Y, g:i a', strtotime((string)$sub['reviewed_at'])) : ''); ?>.
                        </p>

                        <?php if ($createdUser): ?>
                            <dl class="enr-details">
                                <div class="enr-section">Account created</div>
                                <?php
                                enrRow('Student code', (string)$createdUser['student_code']);
                                enrRow('Username', (string)$createdUser['username']);
                                enrRow('Email', (string)$createdUser['email']);
                                ?>
                            </dl>
                            <p class="muted-text" style="font-size:13px;">
                                The temporary password was emailed and is not stored. If they never received it,
                                set a new one from the user record.
                            </p>
                            <div class="rd-row" style="margin:6px 0 10px;">
                                <?php if (can('create', 'module_billing')): ?>
                                    <a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/billing/sell-package.php?student_id=<?php echo (int)$createdUser['student_id']; ?>&new=1">Take first package payment</a>
                                <?php endif; ?>
                                <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/students/view.php?id=<?php echo (int)$createdUser['student_id']; ?>">Open student page</a>
                                <?php if ($queue): ?><a class="rd-btn rd-btn-ghost" href="view.php?id=<?php echo (int)$queue[0]['id']; ?>">Next registration →</a><?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($createdPayment): ?>
                            <div class="enr-section">Payment recorded</div>
                            <dl class="enr-details">
                                <?php
                                enrRow('Amount', 'RM ' . number_format((float)$createdPayment['amount_paid'], 2));
                                enrRow('Booked on', $createdPayment['payment_date']
                                    ? format_datetime_smart((string)$createdPayment['payment_date']) . ' (when they paid)'
                                    : '');
                                enrRow('Reference', (string)$createdPayment['reference_no']);
                                ?>
                            </dl>
                            <p class="muted-text" style="font-size:13px;">
                                Counted under <strong>Registration</strong> in the Transaction Report.
                            </p>
                            <p>
                                <a class="btn-dark" href="<?php echo BASE_URL; ?>/modules/admin/billing/view.php?id=<?php echo (int)$createdPayment['id']; ?>">
                                    Open billing record
                                </a>
                            </p>
                        <?php elseif ((float)($sub['amount_paid'] ?? 0) <= 0): ?>
                            <p class="alert-warning" style="margin-top:14px;">
                                No payment was recorded against this registration, so nothing was booked
                                into billing.
                            </p>
                        <?php endif; ?>

                        <?php if ($createdSessions): ?>
                            <div class="enr-section">Enrolled in</div>
                            <ul style="margin:8px 0 0;padding-left:18px;">
                                <?php foreach ($createdSessions as $session): ?>
                                    <li style="margin:4px 0;">
                                        <?php echo e(enrolment_session_label($session)); ?>
                                        <span class="muted-text">· <?php echo e((string)$session['branch_name']); ?></span>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="alert-warning" style="margin-top:14px;">
                                No class was assigned at approval — enrol them from the student record.
                            </p>
                        <?php endif; ?>
                    </div>

                <?php elseif ($inQueue): ?>

                    <!-- ── Approve ── -->
                    <div class="content-card">
                        <h2 style="margin-top:0;">Approve</h2>
                        <p class="muted-text" style="margin-top:0;">
                            Creates the student account, enrols them in the class below, records the
                            RM <?php echo e(number_format((float)$sub['amount_paid'], 2)); ?> they paid
                            against their billing, and emails them their login details.
                        </p>

                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="approve">

                            <label>IC / Passport number *</label>
                            <input type="text" name="id_number" class="form-control" required
                                   value="<?php echo e($formIdNumber); ?>"
                                   oninput="document.getElementById('enrUsername').value = this.value.replace(/[^A-Za-z0-9]/g,'').toUpperCase();">
                            <?php if (trim((string)$sub['id_number']) === ''): ?>
                                <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">
                                    They left this blank on the form — it is optional there, but the account is
                                    built from it, so it is needed now.
                                </p>
                            <?php endif; ?>

                            <label style="margin-top:14px;">Username *</label>
                            <input type="text" id="enrUsername" name="username" class="form-control" required
                                   value="<?php echo e($formUsername); ?>">
                            <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">
                                Defaults to the IC with the dashes removed. Edit it if that is already taken.
                            </p>

                            <label style="margin-top:14px;">Email *</label>
                            <input type="email" name="email" class="form-control" required
                                   value="<?php echo e($formEmail); ?>">
                            <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">
                                Where the login details go. Must not already belong to another account.
                            </p>

                            <label style="margin-top:14px;">Branch *</label>
                            <select name="branch_id" class="form-control" required>
                                <option value="">— choose —</option>
                                <?php foreach ($branches as $b): ?>
                                    <option value="<?php echo (int)$b['id']; ?>"<?php echo $formBranch === (int)$b['id'] ? ' selected' : ''; ?>>
                                        <?php echo e((string)$b['branch_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>

                            <label style="margin-top:14px;">Enrol into class</label>
                            <select name="class_id" class="form-control">
                                <option value="">Do not enrol yet — create the account only</option>
                                <?php
                                $currentBranch = null;
                                foreach ($classes as $c):
                                    if ($currentBranch !== $c['branch_name']) {
                                        if ($currentBranch !== null) echo '</optgroup>';
                                        echo '<optgroup label="' . e((string)$c['branch_name']) . '">';
                                        $currentBranch = $c['branch_name'];
                                    }
                                    $full = $c['capacity'] !== null && (int)$c['enrolled_count'] >= (int)$c['capacity'];
                                    ?>
                                    <option value="<?php echo (int)$c['id']; ?>"<?php echo $formClass === (int)$c['id'] ? ' selected' : ''; ?>>
                                        <?php echo e((string)$c['class_name']); ?><?php echo $c['is_online'] ? ' (Online)' : ''; ?><?php echo $full ? ' — FULL' : ''; ?>
                                    </option>
                                <?php endforeach; ?>
                                <?php if ($currentBranch !== null) echo '</optgroup>'; ?>
                            </select>
                            <?php if ($requested): ?>
                                <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">
                                    They asked for <strong><?php echo e(enrolment_session_label($requested)); ?></strong>.
                                </p>
                            <?php endif; ?>

                            <label style="margin-top:14px;">Level <span class="muted-text" style="font-weight:400;">(optional)</span></label>
                            <select name="level_id" class="form-control">
                                <option value="0">Set later</option>
                                <?php $lvProg = null; foreach ($approveLevels as $lo):
                                    if ($lo['programme_name'] !== $lvProg) { if ($lvProg !== null) echo '</optgroup>'; $lvProg = $lo['programme_name']; echo '<optgroup label="' . e($lvProg) . '">'; } ?>
                                    <option value="<?php echo (int)$lo['id']; ?>" <?php echo (int)($_POST['level_id'] ?? 0) === (int)$lo['id'] ? 'selected' : ''; ?>><?php echo e($lo['level_name']); ?></option>
                                <?php endforeach; if ($lvProg !== null) echo '</optgroup>'; ?>
                            </select>
                            <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">Every class they attend uses a credit from this level.</p>

                            <label style="margin-top:14px;">Enrolment date</label>
                            <input type="date" name="enrollment_date" class="form-control"
                                   value="<?php echo e($formDate); ?>">

                            <label style="margin-top:14px;">Internal notes</label>
                            <textarea name="admin_notes" class="form-control" rows="2"
                                      placeholder="Not shown to the applicant."><?php echo e($formNotes); ?></textarea>

                            <button type="submit" class="primary-btn" style="width:100%;margin-top:16px;background:var(--success);"
                                    onclick="return confirm('Approve this registration? An account will be created and the login details emailed.');">
                                ✓ Approve &amp; create account
                            </button>
                        </form>
                    </div>

                    <!-- ── Reject ── -->
                    <div class="content-card">
                        <h2 style="margin-top:0;">Ask for better proof</h2>
                        <p class="muted-text" style="margin-top:0;">
                            Emails the applicant your reason and a link to upload a new receipt. Their details
                            are kept — they do not fill the form in again.
                        </p>

                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                            <input type="hidden" name="action" value="reject">

                            <label>What is wrong? *</label>
                            <textarea name="rejection_reason" class="form-control" rows="4" required
                                      maxlength="500"
                                      placeholder="e.g. The receipt shows RM 50, but the registration fee is RM 100. Please send the full payment receipt."><?php echo e($formReason); ?></textarea>
                            <p class="muted-text" style="font-size:12.5px;margin:4px 0 0;">
                                <strong>The applicant reads this exactly as written</strong>, in the email and on
                                their registration page. Say what would fix it.
                            </p>

                            <label style="margin-top:14px;">Internal notes</label>
                            <textarea name="admin_notes" class="form-control" rows="2"
                                      placeholder="Not shown to the applicant."><?php echo e($formNotes); ?></textarea>

                            <button type="submit" class="primary-btn" style="width:100%;margin-top:16px;background:var(--danger);"
                                    onclick="return confirm('Send this back to the applicant asking for better proof?');">
                                ✕ Send back for more proof
                            </button>
                        </form>
                    </div>

                <?php else: ?>

                    <div class="content-card">
                        <h2 style="margin-top:0;">No decision to make</h2>
                        <p class="muted-text">
                            This registration is <strong><?php echo e(enrolment_status_label($status)); ?></strong>.
                            It will appear in the review queue once the applicant uploads a receipt.
                        </p>
                        <p>
                            <a class="btn-dark" href="<?php echo BASE_URL; ?>/modules/admin/enrolments/index.php">
                                Back to registrations
                            </a>
                        </p>
                    </div>

                <?php endif; ?>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
