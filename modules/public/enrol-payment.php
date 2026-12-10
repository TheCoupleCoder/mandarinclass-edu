<?php
/**
 * Public enrolment — payment and status page. Steps 3–6 of the flow.
 *
 *   3. visitor pays by scanning the DuitNow QR shown here
 *   4. visitor uploads the receipt (image or PDF) on this same page
 *   5. submitting it flips the registration PENDING → PAID
 *   6. a confirmation email goes out, pointing back at this same URL
 *
 * ONE URL DOES ALL OF IT, on purpose. The visitor has no account and never gets
 * a password, so handing them two links — one to pay, one to check status —
 * doubles what they can lose. This link is emailed at submission, emailed again
 * at payment, and is worth bookmarking: it shows whatever the current state is.
 *
 * ?t= IS A CREDENTIAL. It is 64 hex chars of entropy and it is the only thing
 * authorising this page to display someone's name, IC number, phone and
 * address. Consequences that follow from that:
 *   · noindex/nofollow, so the link never lands in a search index
 *   · an unknown or malformed token gets one generic "we can't find that" page,
 *     never a hint about which part was wrong
 *   · the token is never written into the page title, a log line, or a link to
 *     any third-party origin, where it would leak through Referer
 *
 * Gated by feature_public_enrollment like the form — a visitor cannot be left
 * holding a live payment link into a feature that has been switched off.
 */

$pageTitle = 'Your Registration';

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/enrolment.php';

$db  = new Database();
$pdo = $db->connect();

if (!public_enrollment_enabled()) {
    redirect('modules/public/schedule.php');
}

ensure_enrolment_schema($pdo);

$token      = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$submission = enrolment_find_by_token($pdo, $token);

// Sent as a header rather than a <meta>: public-header.php has already closed
// <head> by the time this page emits markup, and a robots <meta> in <body> is
// ignored. This URL shows a name, IC number and phone behind nothing but the
// token in the query string — it must never end up in a search index.
if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    // Strip the token from the Referer sent to the WhatsApp/asset origins this
    // page links out to. Without this the credential travels to third parties.
    header('Referrer-Policy: no-referrer');
}

$waUrl = 'https://wa.me/60166228057';

/* --------------------------------------------------------- not found ----- */

if (!$submission) {
    // Deliberately vague and deliberately identical for "no such token",
    // "malformed token" and "no token at all" — three different messages would
    // tell someone probing the endpoint which of their guesses was closer.
    require_once __DIR__ . '/../../includes/public-header.php';
    ?>
    <section class="pub-hero enrol-hero">
        <h1>We can’t find that registration</h1>
        <p>This link may have expired, or been copied incompletely.</p>
    </section>
    <div class="enrol-wrap">
        <div class="enrol-card" style="text-align:center;">
            <p>Please open the link from your registration email exactly as it appears there —
               email apps sometimes break long links across two lines.</p>
            <p>If it still doesn’t work, message us and we’ll sort it out in a minute.</p>
            <div class="enrol-actions" style="justify-content:center;">
                <a class="pub-btn pub-btn-wa" href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">WhatsApp us</a>
                <a class="pub-btn pub-btn-ghost" href="<?php echo BASE_URL; ?>/modules/public/enroll.php">Start a new registration</a>
            </div>
        </div>
    </div>
    <?php
    require_once __DIR__ . '/../../includes/public-footer.php';
    exit;
}

$submissionId = (int)$submission['id'];

/* ----------------------------------------------------- payment upload ---- */

$uploadError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    // COMPLETED is finished and CANCELLED is closed. Accepting a file into
    // either would silently bury it somewhere nobody is looking.
    if (!in_array($submission['status'], ['PENDING', 'PAID', 'REJECTED', 'AMEND'], true)) {
        $uploadError = 'This registration is no longer accepting payment uploads. '
            . 'Please message us if you think that is wrong.';
    } elseif (!isset($_FILES['proof_file'])) {
        $uploadError = 'No file was received. Please choose your receipt and try again.';
    } else {
        try {
            $uploaded  = save_enrolment_proof_upload($_FILES['proof_file'], $submissionId);
            $payerNote = trim((string)($_POST['payer_note'] ?? ''));
            $payerNote = $payerNote === '' ? null : mb_substr($payerNote, 0, 255);

            // What this upload means depends on where the registration is:
            //   PENDING  -> PAID   the first payment; triggers the receipt email
            //   REJECTED -> AMEND  a replacement after we bounced the last one,
            //                      which puts it back in the review queue
            //   PAID / AMEND       an extra copy; the status does not move and
            //                      no email fires, because re-sending "we got
            //                      your payment" every time reads as a system
            //                      stuck in a loop
            $prevStatus = (string)$submission['status'];
            $nextStatus = ['PENDING' => 'PAID', 'REJECTED' => 'AMEND'][$prevStatus] ?? null;

            $pdo->beginTransaction();

            $pdo->prepare("
                INSERT INTO enrolment_payment_proofs
                    (submission_id, filename, original_name, mime_type, size_bytes)
                VALUES (:sid, :filename, :original_name, :mime_type, :size_bytes)
            ")->execute([
                'sid'           => $submissionId,
                'filename'      => $uploaded['filename'],
                'original_name' => $uploaded['original_name'],
                'mime_type'     => $uploaded['mime_type'],
                'size_bytes'    => $uploaded['size_bytes'],
            ]);

            if ($nextStatus === 'PAID') {
                // The status in the WHERE clause is the guard: if another tab
                // already moved this row on, the update simply matches nothing
                // rather than overwriting a decision someone has made.
                $pdo->prepare("
                    UPDATE enrolment_submissions
                    SET status = 'PAID', amount_paid = amount_due, paid_at = NOW(), payer_note = :note
                    WHERE id = :id AND status = 'PENDING'
                ")->execute(['note' => $payerNote, 'id' => $submissionId]);
            } elseif ($nextStatus === 'AMEND') {
                // rejection_reason is deliberately kept: the admin reviewing the
                // replacement wants to see what they asked for last time.
                $pdo->prepare("
                    UPDATE enrolment_submissions
                    SET status = 'AMEND', payer_note = COALESCE(:note, payer_note)
                    WHERE id = :id AND status = 'REJECTED'
                ")->execute(['note' => $payerNote, 'id' => $submissionId]);
            } elseif ($payerNote !== null) {
                $pdo->prepare("UPDATE enrolment_submissions SET payer_note = :note WHERE id = :id")
                    ->execute(['note' => $payerNote, 'id' => $submissionId]);
            }

            $pdo->commit();

            // The visitor is not signed in, so the entry reads "Visitor" and
            // sits on the registration's own history.
            $proofWords = [
                'PAID'  => 'Sent their payment proof',
                'AMEND' => 'Sent a new payment proof after the last one was sent back',
            ][$nextStatus] ?? 'Sent another copy of their payment proof';
            $proofChanges = [['Payment proof', '—', 'Received: ' . $uploaded['original_name']]];
            if ($nextStatus) {
                $proofChanges[] = ['Status', enrolment_status_label($prevStatus), enrolment_status_label($nextStatus)];
            }
            if ($payerNote !== null) {
                $proofChanges[] = ['Note from visitor', audit_value($submission['payer_note'] ?? null), $payerNote];
            }
            audit_log('PUBLIC_ENROLMENT_PAID', 'ENROLMENT',
                $proofWords . ' for registration ' . $submission['reference_code']
                . ($nextStatus === 'AMEND' && !empty($submission['rejection_reason'])
                    ? ' (it was sent back because: ' . $submission['rejection_reason'] . ')' : ''),
                [
                    'entity'  => ['registration', $submissionId, '#' . $submissionId . ' · ' . ($submission['full_name'] ?? $submission['reference_code'])],
                    'changes' => $proofChanges,
                ]);

            if ($nextStatus === 'PAID') {
                $fresh = enrolment_find_by_token($pdo, $token);
                if ($fresh) {
                    // Step 6. Best-effort, exactly like the submission email:
                    // the visitor is already looking at the page it links to.
                    send_enrolment_paid_email($fresh);
                }
                $sentTo = implode(' and ', enrolment_notify_addresses($submission));
                flash_set('success', 'Thank you — we have your payment receipt. '
                    . 'Our team will check it and confirm your place shortly. '
                    . 'A confirmation has been emailed to ' . $sentTo . '.');
            } elseif ($nextStatus === 'AMEND') {
                flash_set('success', 'Thank you — we have your new receipt and it is back with our team '
                    . 'for checking. We will email you as soon as it is reviewed.');
            } else {
                flash_set('success', 'Your additional receipt has been added to this registration.');
            }

            // Post/Redirect/Get: without it a refresh re-posts the upload and
            // files a duplicate receipt.
            redirect('modules/public/enrol-payment.php?t=' . urlencode($token));

        } catch (RuntimeException $ex) {
            // save_enrolment_proof_upload() throws these with messages written
            // for a visitor to read, so this one is safe to show.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $uploadError = $ex->getMessage();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Enrolment proof upload failed: ' . $ex->getMessage());
            $uploadError = 'Sorry — something went wrong saving your receipt. Please try again, '
                . 'or send it to us on WhatsApp.';
        }
    }
}

/* ------------------------------------------------------------ display ---- */

$proofs = enrolment_proofs_for_submission($pdo, $submissionId);

// Names for the ids stored on the submission. Looked up now rather than stored
// as text at submission time, so a renamed branch or class reads correctly here
// — and a deleted one simply drops out instead of showing a dangling name.
$branchName = null;
if (!empty($submission['branch_id'])) {
    $stmt = $pdo->prepare("SELECT branch_name FROM branches WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => (int)$submission['branch_id']]);
    $branchName = $stmt->fetchColumn() ?: null;
}

$sessionLabel = null;
if (!empty($submission['class_session_id'])) {
    $stmt = $pdo->prepare("
        SELECT cs.day_of_week, cs.start_time, cs.end_time, c.class_name, c.is_online
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        WHERE cs.id = :id LIMIT 1
    ");
    $stmt->execute(['id' => (int)$submission['class_session_id']]);
    if ($row = $stmt->fetch()) {
        $sessionLabel = ucfirst(strtolower($row['day_of_week'])) . ' '
            . date('g:i a', strtotime($row['start_time'])) . '–'
            . date('g:i a', strtotime($row['end_time'])) . ' · ' . $row['class_name']
            . (!empty($row['is_online']) ? ' (Online)' : '');
    }
}

$programmeName = null;
if (!empty($submission['programme_id'])) {
    $stmt = $pdo->prepare("SELECT name FROM programmes WHERE id = :id LIMIT 1");
    $stmt->execute(['id' => (int)$submission['programme_id']]);
    $programmeName = $stmt->fetchColumn() ?: null;
}

$status     = (string)$submission['status'];
$amountDue  = (float)$submission['amount_due'];
$qrUrl      = enrolment_qr_image_url();
$payee      = enrolment_payee_details();
$canUpload  = in_array($status, ['PENDING', 'PAID', 'REJECTED', 'AMEND'], true);
$goalLabels = enrolment_goal_labels($submission['goals']);

// "Enrolled in which class and what time" for a completed registration. Read
// from student_classes rather than from the class the visitor originally asked
// for: the admin may have placed them in a different one, and the page has to
// show where they are actually going on Thursday, not where they applied to go.
$enrolledSessions = [];
if ($status === 'COMPLETED' && !empty($submission['created_student_id'])) {
    $cls = $pdo->prepare("SELECT class_id FROM student_classes WHERE student_id = :sid");
    $cls->execute(['sid' => (int)$submission['created_student_id']]);
    foreach ($cls->fetchAll() as $row) {
        foreach (enrolment_sessions_for_class($pdo, (int)$row['class_id']) as $session) {
            $enrolledSessions[] = $session;
        }
    }
}
$formats    = enrolment_class_format_options();
$experience = enrolment_experience_options();

require_once __DIR__ . '/../../includes/public-header.php';
?>

<section class="pub-hero enrol-hero">
    <h1>Registration <?php echo e((string)$submission['reference_code']); ?></h1>
    <p>
        <?php if ($status === 'PENDING'): ?>
            One step to go — pay the registration fee and upload your receipt below.
        <?php elseif ($status === 'PAID'): ?>
            Thank you! We have your receipt and are verifying it now.
        <?php elseif ($status === 'AMEND'): ?>
            Thank you — your new receipt is with our team for checking.
        <?php elseif ($status === 'REJECTED'): ?>
            We need a clearer receipt before we can confirm your place.
        <?php elseif ($status === 'COMPLETED'): ?>
            You’re all set — <?php echo e((string)$submission['full_name']); ?> is enrolled.
        <?php else: ?>
            Here’s the current status of your registration.
        <?php endif; ?>
    </p>
</section>

<div class="enrol-wrap">

    <?php flash_render(); ?>

    <?php if ($uploadError !== ''): ?>
        <div class="enrol-errors" role="alert">
            <strong>We couldn’t accept that file:</strong>
            <ul><li><?php echo e($uploadError); ?></li></ul>
        </div>
    <?php endif; ?>

    <?php if ($status === 'REJECTED' && $submission['rejection_reason']): ?>
        <!-- Top of the page, not buried below the details: this is the only
             reason the visitor opened the link, and it is the one thing they
             have to act on. -->
        <div class="enrol-errors" role="alert">
            <strong>We need a clearer receipt before we can confirm your place.</strong>
            <p style="margin:8px 0 0;color:#7f1d1d;font-size:15px;">
                <?php echo nl2br(e((string)$submission['rejection_reason'])); ?>
            </p>
            <p>Please upload a new receipt below — your details are saved, so there is
               nothing to fill in again.</p>
        </div>
    <?php endif; ?>

    <!-- ───────────────────────── Status at a glance ───────────────────── -->
    <div class="enrol-card epay-status">
        <div class="epay-status-head">
            <div>
                <div class="epay-label">Registration status</div>
                <div class="epay-pill"><?php echo enrolment_status_pill($status); ?></div>
            </div>
            <div class="epay-ref">
                <div class="epay-label">Reference</div>
                <div class="epay-ref-code"><?php echo e((string)$submission['reference_code']); ?></div>
            </div>
        </div>

        <dl class="enrol-summary-list">
            <div class="enrol-summary-row">
                <dt>Student</dt>
                <dd><?php echo e((string)$submission['full_name']); ?></dd>
            </div>
            <?php if ($branchName): ?>
                <div class="enrol-summary-row"><dt>Branch</dt><dd><?php echo e($branchName); ?></dd></div>
            <?php endif; ?>
            <?php if ($sessionLabel): ?>
                <div class="enrol-summary-row"><dt>Class &amp; time</dt><dd><?php echo e($sessionLabel); ?></dd></div>
            <?php endif; ?>
            <?php if ($programmeName): ?>
                <div class="enrol-summary-row"><dt>Programme</dt><dd><?php echo e($programmeName); ?></dd></div>
            <?php endif; ?>
            <div class="enrol-summary-row">
                <dt>Class format</dt>
                <dd><?php echo e($formats[$submission['class_format']] ?? (string)$submission['class_format']); ?></dd>
            </div>
            <?php if (!empty($submission['preferred_start'])): ?>
                <div class="enrol-summary-row">
                    <dt>Preferred start</dt>
                    <dd><?php echo e(date('j M Y', strtotime((string)$submission['preferred_start']))); ?></dd>
                </div>
            <?php endif; ?>
            <div class="enrol-summary-row">
                <dt>Mandarin background</dt>
                <dd><?php echo e($experience[$submission['experience']] ?? (string)$submission['experience']); ?></dd>
            </div>
            <?php if ($goalLabels): ?>
                <div class="enrol-summary-row"><dt>Main goal</dt><dd><?php echo e(implode(', ', $goalLabels)); ?></dd></div>
            <?php endif; ?>
            <div class="enrol-summary-row">
                <dt>Submitted</dt>
                <dd><?php echo e(date('j M Y, g:i a', strtotime((string)$submission['created_at']))); ?></dd>
            </div>
            <?php if (!empty($submission['paid_at'])): ?>
                <div class="enrol-summary-row">
                    <dt>Payment submitted</dt>
                    <dd><?php echo e(date('j M Y, g:i a', strtotime((string)$submission['paid_at']))); ?></dd>
                </div>
            <?php endif; ?>
        </dl>

        <p class="enrol-hint">
            Something wrong above? <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Message us</a>
            with your reference and we’ll correct it — please don’t submit the form a second time.
        </p>
    </div>

    <?php if ($status === 'COMPLETED'): ?>

        <!-- ─────────────────── Enrolled: the payoff screen ─────────────── -->
        <div class="enrol-card epay-done">
            <h2 class="epay-h2">✓ Registration complete</h2>
            <p>
                <strong><?php echo e((string)$submission['full_name']); ?></strong> is enrolled
                <?php if ($submission['converted_at']): ?>
                    as of <?php echo e(date('j M Y', strtotime((string)$submission['converted_at']))); ?>
                <?php endif; ?>.
            </p>

            <?php if ($enrolledSessions): ?>
                <div class="epay-classes">
                    <div class="epay-label">Your class<?php echo count($enrolledSessions) > 1 ? 'es' : ''; ?></div>
                    <ul>
                        <?php foreach ($enrolledSessions as $session): ?>
                            <li>
                                <strong><?php echo e((string)$session['class_name']); ?></strong>
                                <?php echo !empty($session['is_online']) ? ' (Online)' : ''; ?><br>
                                <?php echo e(ucfirst(strtolower((string)$session['day_of_week']))); ?>,
                                <?php echo e(date('g:i a', strtotime((string)$session['start_time']))); ?>–<?php echo e(date('g:i a', strtotime((string)$session['end_time']))); ?>
                                <span class="muted-text">· <?php echo e((string)$session['branch_name']); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php else: ?>
                <p class="enrol-hint">
                    We’ll confirm your exact class and timing with you shortly.
                </p>
            <?php endif; ?>

            <p>
                Your student portal login has been emailed to you. If you can’t find it, check your junk
                folder or <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">message us</a> —
                quote <strong><?php echo e((string)$submission['reference_code']); ?></strong>.
            </p>
            <div class="enrol-actions">
                <a class="pub-btn pub-btn-primary" href="<?php echo rtrim(BASE_URL, '/'); ?>/login.php">
                    Log in to the student portal
                </a>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($status === 'PENDING'): ?>

        <!-- ───────────────────────── Pay ─────────────────────────────── -->
        <div class="enrol-card epay-pay">
            <h2 class="epay-h2">1 · Pay the registration fee</h2>

            <div class="epay-amount">
                <span class="epay-amount-label">Amount to pay</span>
                <span class="epay-amount-value">RM <?php echo e(number_format($amountDue, 2)); ?></span>
            </div>

            <div class="epay-qr-row">
                <?php if ($qrUrl): ?>
                    <div class="epay-qr">
                        <img src="<?php echo e($qrUrl); ?>"
                             alt="DuitNow QR code for paying <?php echo e($payee['name']); ?>">
                        <p class="epay-qr-cap">Scan with any Malaysian banking or e-wallet app</p>
                    </div>
                <?php endif; ?>

                <div class="epay-instructions">
                    <ol>
                        <?php
                        // Step 1 has to describe the payment route this page is
                        // actually offering. Claiming "scan the QR we have sent
                        // you" when no QR file is configured and none was sent
                        // tells the visitor to look for something that does not
                        // exist — the commonest way a payment page strands
                        // someone is instructions that do not match the page.
                        if ($qrUrl) {
                            $step1 = 'Open your banking or e-wallet app and scan the DuitNow QR.';
                        } elseif ($payee['account']) {
                            $step1 = 'Open your banking app and transfer to the account shown below.';
                        } else {
                            $step1 = 'Message us for our payment details — see below.';
                        }
                        ?>
                        <li><?php echo e($step1); ?></li>
                        <li>Pay <strong>RM <?php echo e(number_format($amountDue, 2)); ?></strong>.</li>
                        <li>Put your reference <strong><?php echo e((string)$submission['reference_code']); ?></strong>
                            in the payment notes if your app allows it — it makes matching instant.</li>
                        <li>Screenshot or save the receipt, then upload it below.</li>
                    </ol>

                    <?php if (!$qrUrl || $payee['account']): ?>
                        <div class="epay-bank">
                            <div class="epay-label">
                                <?php echo $qrUrl ? 'Prefer a bank transfer?' : 'Bank transfer details'; ?>
                            </div>
                            <?php if ($payee['account']): ?>
                                <p>
                                    <strong><?php echo e($payee['name']); ?></strong><br>
                                    <?php echo e($payee['bank']); ?><br>
                                    <?php echo e($payee['account']); ?>
                                </p>
                            <?php else: ?>
                                <!-- No QR file and no bank details configured: rather than
                                     show an empty box, hand the visitor a person. -->
                                <p>
                                    <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Message us on WhatsApp</a>
                                    and we’ll send you the payment details for
                                    <strong><?php echo e((string)$submission['reference_code']); ?></strong> right away.
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <?php endif; ?>

    <?php if ($canUpload): ?>

        <!-- ─────────────────────── Upload receipt ────────────────────── -->
        <div class="enrol-card epay-upload">
            <h2 class="epay-h2">
                <?php
                if ($status === 'PENDING') {
                    echo '2 · Upload your receipt';
                } elseif ($status === 'REJECTED') {
                    echo 'Upload a new receipt';
                } else {
                    echo 'Add another receipt';
                }
                ?>
            </h2>

            <?php if ($status === 'PAID'): ?>
                <p class="enrol-card-intro">
                    You’ve already sent us a receipt and nothing more is needed. Use this only if you were
                    asked for a clearer copy, or if you paid in more than one transfer.
                </p>
            <?php elseif ($status === 'AMEND'): ?>
                <p class="enrol-card-intro">
                    Your new receipt is with our team. You only need this again if you were asked for
                    something further.
                </p>
            <?php elseif ($status === 'REJECTED'): ?>
                <p class="enrol-card-intro">
                    Upload the replacement here and it goes straight back to our team for checking.
                </p>
            <?php endif; ?>

            <form method="post" enctype="multipart/form-data"
                  action="<?php echo BASE_URL; ?>/modules/public/enrol-payment.php" id="epayForm">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                <input type="hidden" name="t" value="<?php echo e($token); ?>">

                <div class="enrol-grid">
                    <div class="enrol-field enrol-field-full">
                        <label for="proof_file">Payment receipt <span class="req">*</span></label>
                        <input type="file" id="proof_file" name="proof_file" required
                               accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf">
                        <p class="enrol-hint">A screenshot or PDF from your banking app. JPG, PNG, WebP or PDF, up to 5 MB.</p>
                    </div>

                    <div class="enrol-field enrol-field-full">
                        <label for="payer_note">Payment reference or note <span class="enrol-opt">(optional)</span></label>
                        <input type="text" id="payer_note" name="payer_note" maxlength="255"
                               placeholder="e.g. transaction ID, or the name the payment came from"
                               value="<?php echo e((string)($submission['payer_note'] ?? '')); ?>">
                        <p class="enrol-hint">Helpful when the payment comes from a different name to the student’s.</p>
                    </div>
                </div>

                <div class="enrol-actions">
                    <button type="submit" class="pub-btn pub-btn-primary enrol-submit" id="epaySubmit">
                        <?php echo $status === 'PENDING' ? 'Submit my payment' : 'Upload receipt'; ?>
                    </button>
                </div>
            </form>
        </div>

    <?php endif; ?>

    <?php if ($proofs): ?>

        <!-- ──────────────────── What we have received ────────────────── -->
        <div class="enrol-card">
            <h2 class="epay-h2">Receipts we’ve received</h2>
            <ul class="epay-proofs">
                <?php foreach ($proofs as $proof): ?>
                    <li>
                        <a href="<?php echo e(enrolment_proof_url((string)$proof['filename'])); ?>"
                           target="_blank" rel="noopener noreferrer">
                            <?php echo e((string)$proof['original_name']); ?>
                        </a>
                        <span class="epay-proof-meta">
                            <?php echo e(date('j M Y, g:i a', strtotime((string)$proof['uploaded_at']))); ?>
                            · <?php echo e(number_format(((int)$proof['size_bytes']) / 1024)); ?> KB
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

    <?php endif; ?>

    <?php if (in_array($status, ['PAID', 'AMEND'], true)): ?>
        <div class="enrol-notice">
            <span class="enrol-notice-icon" aria-hidden="true">ⓘ</span>
            <div>
                <strong>What happens next.</strong> Our team checks your payment and confirms your class
                timing — usually within one working day. You’ll get an email either way.
                <strong>Bookmark this page</strong> to check back any time.
            </div>
        </div>

    <?php elseif ($status === 'CANCELLED'): ?>
        <div class="enrol-notice">
            <span class="enrol-notice-icon" aria-hidden="true">ⓘ</span>
            <div>
                <strong>This registration is closed.</strong>
                <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Message us</a> with reference
                <?php echo e((string)$submission['reference_code']); ?> if you’d like to pick it up again.
            </div>
        </div>
    <?php endif; ?>

</div>

<script>
(function () {
    // Uploading a few MB over mobile data is slow enough that people press the
    // button again. One receipt per payment is plenty.
    var form = document.getElementById('epayForm');
    var btn = document.getElementById('epaySubmit');
    if (!form || !btn) return;

    form.addEventListener('submit', function () {
        if (!form.checkValidity()) return;
        btn.disabled = true;
        btn.textContent = 'Uploading…';
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
