<?php
/**
 * Public enrolment form — PHASE 2: THE FORM AND ITS WRITE PATH.
 *
 * Step 1 of the public registration flow:
 *   1. visitor submits this form            → enrolment_submissions, PENDING   ← here
 *   2. email with a payment link            → send_enrolment_payment_email()
 *   3. visitor pays via the DuitNow QR      → enrol-payment.php
 *   4. visitor uploads proof                → enrol-payment.php
 *   5. submission flips to PAID             → enrol-payment.php
 *   6. confirmation email with status link  → send_enrolment_paid_email()
 *
 * Phase 1 of this page stored nothing; the summary was a read-back and the real
 * enrolment happened over WhatsApp. That read-back is kept — it is a genuinely
 * good confirmation step — but "Confirm and submit" now posts to this same file
 * and creates a row.
 *
 * THIS IS AN UNAUTHENTICATED INSERT ENDPOINT ON THE OPEN INTERNET. Everything
 * arriving in $_POST is hostile until proven otherwise:
 *   · every enum-ish field is checked against the maps in includes/enrolment.php
 *     — a value that is not a key is discarded, never stored and echoed back
 *   · branch/session/programme ids must resolve to ACTIVE rows, so the id is a
 *     real choice from the page rather than whatever was typed into the request
 *   · a honeypot field plus a per-IP hourly cap absorb casual scripted abuse
 *   · CSRF is enforced even though there is no session to ride, so the endpoint
 *     cannot be driven from another origin's page
 *
 * Gated by feature_public_enrollment, which ships OFF — see
 * public_enrollment_enabled(). A signed-in super admin always sees it.
 */

$pageTitle = 'Enrol in a Class';

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/enrolment.php';

$db  = new Database();
$pdo = $db->connect();

// Not released yet → send visitors back to the schedule, where the WhatsApp
// path still lives. Not a hard 404: the page genuinely exists, it just isn't
// open. Checked before the POST handler so the flag closes the write path too,
// not only the view.
if (!public_enrollment_enabled()) {
    redirect('modules/public/schedule.php');
}

$previewOnly = !is_feature_enabled('feature_public_enrollment'); // super admin previewing an unreleased page

ensure_enrolment_schema($pdo);

/* ------------------------------------------------------------- context --- */

// Which class the visitor clicked "Enrol Now" on, if any. Everything is
// re-derived from the database rather than trusted from the query string —
// the class name shown must be the real one, not whatever was in the URL.
$requestedSessionId = (int)($_GET['class_session_id'] ?? $_POST['class_session_id'] ?? 0);
$requestedClassId   = (int)($_GET['class_id'] ?? 0);

$selectedSession = null;
if ($requestedSessionId > 0 || $requestedClassId > 0) {
    $stmt = $pdo->prepare("
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_name, c.class_code, c.subject, c.capacity, c.is_online,
               b.id AS branch_id, b.branch_name,
               u.full_name AS teacher_name, t.is_public AS teacher_is_public,
               (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS enrolled_count
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
          AND (cs.id = :sid OR c.id = :cid)
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        LIMIT 1
    ");
    $stmt->execute(['sid' => $requestedSessionId, 'cid' => $requestedClassId]);
    $selectedSession = $stmt->fetch() ?: null;
}

$branches = $pdo->query("
    SELECT DISTINCT b.id, b.branch_name, b.city
    FROM branches b
    INNER JOIN classes c ON b.id = c.branch_id
    WHERE b.status = 'ACTIVE' AND c.status = 'ACTIVE'
    ORDER BY b.branch_name
")->fetchAll();

// Programme + level list for the "what would you like to study" picker.
// audience lets the form suggest children's vs adult programmes.
$programmes = $pdo->query("
    SELECT p.id, p.name, p.audience,
           GROUP_CONCAT(l.name ORDER BY l.sort_order, l.name SEPARATOR ' · ') AS levels
    FROM programmes p
    LEFT JOIN levels l ON l.programme_id = p.id AND l.status = 'ACTIVE'
    WHERE p.status = 'ACTIVE'
    GROUP BY p.id, p.name, p.audience
    ORDER BY p.audience, p.name
")->fetchAll();

// Every active weekly session, so someone who arrived without clicking a class
// can still pick one. Grouped per branch by the template.
$allSessions = $pdo->query("
    SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
           c.class_name, c.is_online, c.capacity, b.id AS branch_id, b.branch_name,
           (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS enrolled_count
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
    ORDER BY b.branch_name,
             FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'),
             cs.start_time
")->fetchAll();

$sessionsByBranch = [];
foreach ($allSessions as $s) {
    $sessionsByBranch[(int)$s['branch_id']][] = $s;
}

function enrolFmtTime(string $t): string
{
    return date('g:i a', strtotime($t));
}

function enrolSessionLabel(array $s): string
{
    $label = ucfirst(strtolower($s['day_of_week'])) . ' ' . enrolFmtTime($s['start_time'])
        . '–' . enrolFmtTime($s['end_time']) . ' · ' . $s['class_name'];

    if (!empty($s['is_online'])) {
        $label .= ' (Online)';
    }
    if ($s['capacity'] !== null && (int)$s['enrolled_count'] >= (int)$s['capacity']) {
        $label .= ' — FULL';
    }
    return $label;
}

/** Age in whole years at today's (possibly simulated) date, or null. */
function enrolAgeYears(?string $dob): ?int
{
    if (!$dob) {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d', $dob);
    if (!$d || $d->format('Y-m-d') !== $dob) {
        return null;
    }
    return (int)$d->diff(new DateTime(app_today()))->y;
}

$waUrl      = 'https://wa.me/60166228057';
$states     = enrolment_state_options();
$goals      = enrolment_goal_options();
$genders    = enrolment_gender_options();
$relations  = enrolment_relationship_options();
$formats    = enrolment_class_format_options();
$experience = enrolment_experience_options();
$referrals  = enrolment_referral_options();
$hskLevels  = enrolment_hsk_options();
$fee        = enrolment_registration_fee($pdo);

/* -------------------------------------------------------- POST handler --- */

$errors = [];
$old    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    $old = $_POST;
    $ip  = client_ip();

    /**
     * Trimmed scalar from $_POST, capped at the column width.
     * Truncating rather than rejecting is deliberate: a 300-character address
     * is a long address, not an attack, and bouncing the whole form over it
     * would lose everything else the visitor typed.
     */
    $str = function (string $key, int $max) {
        $v = trim((string)($_POST[$key] ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $max);
    };

    /** Value only if it is a key of $options, else null. The whitelist gate. */
    $pick = function (string $key, array $options) {
        $v = trim((string)($_POST[$key] ?? ''));
        return isset($options[$v]) ? $v : null;
    };

    // ── Bot traps ────────────────────────────────────────────────────────
    // "website" is invisible to people and irresistible to form-filling bots.
    // A filled honeypot is answered with the ordinary success redirect rather
    // than an error, so a bot cannot tell it was caught and retry differently.
    $honeypot = trim((string)($_POST['website'] ?? ''));

    if ($honeypot === '' && enrolment_recent_submission_count($pdo, $ip) >= enrolment_submission_rate_limit()) {
        $errors[] = 'We have received several registrations from your connection in the last hour. '
            . 'Please wait a little while, or message us on WhatsApp and we will complete it for you.';
    }

    // ── Consent: refused consent is not a validation nicety, it is the ────
    // ── lawful basis for storing any of this at all. Checked first.    ────
    $consentPdpa  = !empty($_POST['consent_pdpa']);
    $consentTerms = !empty($_POST['consent_terms']);
    $consentMedia = !empty($_POST['consent_media']);

    if (!$consentPdpa) {
        $errors[] = 'Please agree to how we use your details before submitting.';
    }
    if (!$consentTerms) {
        $errors[] = 'Please confirm you understand this is a request to enrol, not a confirmed place.';
    }

    // ── Student ──────────────────────────────────────────────────────────
    $fullName = $str('full_name', 100);
    if ($fullName === null) {
        $errors[] = 'Please enter the student’s full name.';
    }

    $dob     = $str('date_of_birth', 10);
    $ageYears = enrolAgeYears($dob);
    if ($dob === null) {
        $errors[] = 'Please enter the student’s date of birth.';
    } elseif ($ageYears === null) {
        $errors[] = 'That date of birth is not a valid date.';
    } elseif ($dob > app_today()) {
        $errors[] = 'The date of birth cannot be in the future.';
    } elseif ($ageYears > 120) {
        $errors[] = 'Please check the date of birth.';
    }

    $enrolFor = $pick('enrol_for', ['SELF' => 1, 'CHILD' => 1]) ?? 'SELF';

    // ── Contact ──────────────────────────────────────────────────────────
    $mobile = $str('mobile_number', 30);
    if ($mobile === null) {
        $errors[] = 'Please enter a mobile number we can reach you on.';
    }

    $email = $str('email', 100);
    if ($email === null) {
        $errors[] = 'Please enter an email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'That email address does not look right. The payment link is sent there, so it needs to be correct.';
    }

    $guardianEmail = $str('guardian_email', 100);
    if ($guardianEmail !== null && !filter_var($guardianEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'The parent / guardian email address does not look right.';
    }

    // ── Guardian: required by the student's actual AGE, not only by the ──
    // ── radio button. Someone can pick "Myself" and enter a DOB that    ──
    // ── makes them 12; the age wins whenever it is known. Mirrors the   ──
    // ── same rule in the page's JavaScript.                             ──
    $needsGuardian = ($enrolFor === 'CHILD') || ($ageYears !== null && $ageYears < 18);

    $guardianName     = $str('guardian_name', 100);
    $guardianRelation = $pick('guardian_relationship', $relations);
    $guardianMobile   = $str('guardian_mobile', 30);

    if ($needsGuardian) {
        if ($guardianName === null) {
            $errors[] = 'Please give us a parent or guardian’s name — it is required for a student under 18.';
        }
        if ($guardianRelation === null) {
            $errors[] = 'Please tell us the guardian’s relationship to the student.';
        }
        if ($guardianMobile === null) {
            $errors[] = 'Please give us a parent or guardian’s mobile number.';
        }
    }

    // ── Mandarin background ──────────────────────────────────────────────
    $experienceVal = $pick('experience', $experience);
    if ($experienceVal === null) {
        $errors[] = 'Please tell us how much Mandarin the student already has.';
    }

    // ── Class choice ─────────────────────────────────────────────────────
    // The id must resolve to an ACTIVE row, not merely be an integer: without
    // this, a request could attach a submission to a deleted or another
    // branch's class and the review screen would show a class that isn't real.
    $branchId = (int)($_POST['branch_id'] ?? 0);
    $validBranch = null;
    foreach ($branches as $b) {
        if ((int)$b['id'] === $branchId) {
            $validBranch = $branchId;
            break;
        }
    }
    if ($validBranch === null) {
        $errors[] = 'Please choose which branch you would like to attend.';
    }

    $sessionId      = (int)($_POST['class_session_id'] ?? 0);
    $validSessionId = null;
    foreach ($allSessions as $s) {
        if ((int)$s['class_session_id'] === $sessionId) {
            $validSessionId = $sessionId;
            break;
        }
    }

    $programmeId      = (int)($_POST['programme_id'] ?? 0);
    $validProgrammeId = null;
    foreach ($programmes as $p) {
        if ((int)$p['id'] === $programmeId) {
            $validProgrammeId = $programmeId;
            break;
        }
    }

    // A start date in the past is a typo, not a request. Dropped rather than
    // rejected — it is an optional preference, not something to fail over.
    $preferredStart = $str('preferred_start', 10);
    if ($preferredStart !== null && $preferredStart < app_today()) {
        $preferredStart = null;
    }

    // ── Goals: keep only recognised keys, then store as CSV ──────────────
    $goalKeys = [];
    foreach ((array)($_POST['goals'] ?? []) as $g) {
        if (isset($goals[$g]) && !in_array($g, $goalKeys, true)) {
            $goalKeys[] = $g;
        }
    }

    if ($honeypot === '' && !$errors) {
        $token = enrolment_new_access_token();

        try {
            $pdo->beginTransaction();

            $insert = $pdo->prepare("
                INSERT INTO enrolment_submissions (
                    access_token, status,
                    branch_id, class_session_id, programme_id, preferred_start, class_format,
                    enrol_for, full_name, preferred_name, chinese_name, date_of_birth, gender,
                    id_number, nationality, school_name,
                    guardian_name, guardian_relationship, guardian_mobile, guardian_email,
                    mobile_number, email, address1, address2, postcode, city, state,
                    experience, prior_study, hsk_level, goals,
                    referral_source, referral_name, notes,
                    consent_pdpa, consent_terms, consent_media,
                    amount_due, submitted_ip, user_agent
                ) VALUES (
                    :access_token, 'PENDING',
                    :branch_id, :class_session_id, :programme_id, :preferred_start, :class_format,
                    :enrol_for, :full_name, :preferred_name, :chinese_name, :date_of_birth, :gender,
                    :id_number, :nationality, :school_name,
                    :guardian_name, :guardian_relationship, :guardian_mobile, :guardian_email,
                    :mobile_number, :email, :address1, :address2, :postcode, :city, :state,
                    :experience, :prior_study, :hsk_level, :goals,
                    :referral_source, :referral_name, :notes,
                    :consent_pdpa, :consent_terms, :consent_media,
                    :amount_due, :submitted_ip, :user_agent
                )
            ");

            $insert->execute([
                'access_token'          => $token,
                'branch_id'             => $validBranch,
                'class_session_id'      => $validSessionId,
                'programme_id'          => $validProgrammeId,
                'preferred_start'       => $preferredStart,
                'class_format'          => $pick('class_format', $formats) ?? 'PHYSICAL',
                'enrol_for'             => $enrolFor,
                'full_name'             => $fullName,
                'preferred_name'        => $str('preferred_name', 60),
                'chinese_name'          => $str('chinese_name', 60),
                'date_of_birth'         => $dob,
                'gender'                => $pick('gender', $genders),
                'id_number'             => $str('id_number', 50),
                'nationality'           => $str('nationality', 60),
                'school_name'           => $str('school_name', 120),
                'guardian_name'         => $guardianName,
                'guardian_relationship' => $guardianRelation,
                'guardian_mobile'       => $guardianMobile,
                'guardian_email'        => $guardianEmail,
                'mobile_number'         => $mobile,
                'email'                 => $email,
                'address1'              => $str('address1', 255),
                'address2'              => $str('address2', 255),
                'postcode'              => $str('postcode', 20),
                'city'                  => $str('city', 100),
                'state'                 => $pick('state', $states),
                'experience'            => $experienceVal,
                'prior_study'           => $str('prior_study', 150),
                'hsk_level'             => $pick('hsk_level', $hskLevels),
                'goals'                 => implode(',', $goalKeys),
                'referral_source'       => $pick('referral_source', $referrals),
                'referral_name'         => $str('referral_name', 100),
                'notes'                 => $str('notes', 1000),
                'consent_pdpa'          => $consentPdpa ? 1 : 0,
                'consent_terms'         => $consentTerms ? 1 : 0,
                'consent_media'         => $consentMedia ? 1 : 0,
                // Frozen from the config value at submit time: a later fee
                // change must not reprice a registration already in flight.
                'amount_due'            => $fee,
                'submitted_ip'          => mb_substr($ip, 0, 45),
                'user_agent'            => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);

            $submissionId = (int)$pdo->lastInsertId();
            $reference    = enrolment_assign_reference_code($pdo, $submissionId);

            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // The visitor gets a plain apology; the detail goes to the error log
            // where it belongs. Echoing a PDO message onto a public page leaks
            // table and column names.
            error_log('Enrolment submission failed: ' . $ex->getMessage());
            $errors[] = 'Sorry — something went wrong saving your registration. '
                . 'Please try again, or message us on WhatsApp and we will take your details there.';
            $submissionId = 0;
        }

        if (!empty($submissionId)) {
            // Names from the lists already loaded on this page — no extra queries.
            $auditBranch = $auditClass = '';
            foreach ($branches as $b) {
                if ((int)$b['id'] === (int)$validBranch) {
                    $auditBranch = (string)$b['branch_name'];
                }
            }
            foreach ($allSessions as $s) {
                if ((int)$s['class_session_id'] === (int)$validSessionId) {
                    $auditClass = $s['class_name'] . ', ' . ucfirst(strtolower(substr($s['day_of_week'], 0, 3)))
                        . ' ' . date('g:i a', strtotime($s['start_time']));
                }
            }
            audit_log('PUBLIC_ENROLMENT_SUBMITTED', 'ENROLMENT',
                'Online registration ' . $reference . ' received from a visitor for ' . $fullName
                . ($enrolFor === 'CHILD' ? ' (child)' : '') . ' (' . $email . ')'
                . ($auditBranch !== '' ? ' — wants ' . $auditBranch : '')
                . ($auditClass !== '' ? ', class ' . $auditClass : ', no class picked')
                . '; fee due ' . audit_money($fee),
                ['entity' => ['registration', $submissionId, '#' . $submissionId . ' · ' . $fullName],
                 'branch' => $validBranch !== null ? (int)$validBranch : null]);

            // Step 2: the payment link by email. Best-effort — send_email() is a
            // no-op until the Email Notifications flag is on, and never throws.
            // The redirect below lands the visitor on that same link regardless,
            // so a mail outage cannot strand a registration.
            $sent = send_enrolment_payment_email([
                'id'             => $submissionId,
                'reference_code' => $reference,
                'access_token'   => $token,
                'full_name'      => $fullName,
                'email'          => $email,
                'guardian_email' => $guardianEmail,
                'guardian_name'  => $guardianName,
                'enrol_for'      => $enrolFor,
                'amount_due'     => $fee,
            ]);

            // Naming the addresses is deliberate. The student and guardian
            // emails both get a copy (deduplicated when they are the same
            // address — sending two identical mails reads as a broken system),
            // and spelling out where it went is the difference between a
            // visitor trusting the link arrived and re-submitting the form.
            $sentTo = implode(' and ', enrolment_notify_addresses([
                'email'          => $email,
                'guardian_email' => $guardianEmail,
            ]));

            flash_set('success', $sent
                ? 'Registration ' . $reference . ' received — we have emailed this payment link to ' . $sentTo . '.'
                : 'Registration ' . $reference . ' received. Please bookmark this page: it is where you pay and check your status.');

            redirect('modules/public/enrol-payment.php?t=' . urlencode($token));
        }
    } elseif ($honeypot !== '') {
        // Silently discarded. Same redirect a real submission gets, minus the row.
        redirect('modules/public/schedule.php');
    }
}

/* ------------------------------------------------- redisplay helpers ----- */

// On a validation failure the page re-renders with what the visitor typed.
// Without this a single bad email address costs them the whole form, which is
// the fastest way to lose an enrolment.

/** Previously submitted text value for $key, or $default on a fresh load. */
$old_v = function (string $key, string $default = '') use ($old) {
    return array_key_exists($key, $old) && is_scalar($old[$key]) ? (string)$old[$key] : $default;
};

/** ' selected' when $key was submitted as $value. */
$old_sel = function (string $key, $value) use ($old) {
    return array_key_exists($key, $old) && (string)$old[$key] === (string)$value ? ' selected' : '';
};

/** ' checked' for a radio: the submitted value, or $isDefault on a fresh load. */
$old_radio = function (string $key, $value, bool $isDefault = false) use ($old) {
    if (!array_key_exists($key, $old)) {
        return $isDefault ? ' checked' : '';
    }
    return (string)$old[$key] === (string)$value ? ' checked' : '';
};

/** ' checked' for a standalone checkbox. */
$old_check = function (string $key) use ($old) {
    return !empty($old[$key]) ? ' checked' : '';
};

/** ' checked' for one box in the goals[] group. */
$old_goal = function (string $value) use ($old) {
    return in_array($value, (array)($old['goals'] ?? []), true) ? ' checked' : '';
};

require_once __DIR__ . '/../../includes/public-header.php';
?>

<section class="pub-hero enrol-hero">
    <h1>Enrol in a Class</h1>
    <p>Tell us a little about the student and which class suits you. It takes about three minutes — our team will confirm your place and the fees before anything is charged.</p>
</section>

<div class="enrol-wrap">

    <?php if ($previewOnly): ?>
        <div class="enrol-preview-flag">
            <strong>Super admin preview.</strong> This page is not public yet — Release Control → Public Site →
            “Public Online Enrolment” switches it on for visitors. Submitting here creates a real
            registration record.
        </div>
    <?php endif; ?>

    <?php flash_render(); ?>

    <?php if ($errors): ?>
        <div class="enrol-errors" role="alert">
            <strong>We could not submit this just yet:</strong>
            <ul>
                <?php foreach ($errors as $err): ?>
                    <li><?php echo e($err); ?></li>
                <?php endforeach; ?>
            </ul>
            <p>Everything you typed is still below — please correct the points above and submit again.</p>
        </div>
    <?php endif; ?>

    <div class="enrol-notice">
        <span class="enrol-notice-icon" aria-hidden="true">ⓘ</span>
        <div>
            <strong>How this works.</strong>
            Submit this form and we will show you a payment page with a DuitNow QR, where you also upload
            your receipt. The registration fee is <strong>RM <?php echo e(number_format($fee, 2)); ?></strong>.
            Prefer to talk to a person? <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Message us on WhatsApp</a>.
        </div>
    </div>

    <form class="enrol-form" id="enrolForm" method="post"
          action="<?php echo BASE_URL; ?>/modules/public/enroll.php" novalidate>

        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

        <!-- Honeypot: hidden from people, tempting to bots. Never remove the
             label — a field with no label is a screen-reader trap. -->
        <div class="enrol-hp" aria-hidden="true">
            <label for="website">Leave this field empty</label>
            <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
        </div>

        <!-- ─────────────────────────── 1. Class ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">1</span> Which class?</legend>

            <?php if ($selectedSession): ?>
                <div class="enrol-chosen">
                    <div class="enrol-chosen-label">You selected</div>
                    <div class="enrol-chosen-name"><?php echo e($selectedSession['class_name']); ?></div>
                    <div class="enrol-chosen-meta">
                        🕒 <?php echo e(ucfirst(strtolower($selectedSession['day_of_week']))); ?>,
                        <?php echo e(enrolFmtTime($selectedSession['start_time'])); ?>–<?php echo e(enrolFmtTime($selectedSession['end_time'])); ?><br>
                        📍 <?php echo e($selectedSession['branch_name']); ?><?php echo $selectedSession['is_online'] ? ' (Online)' : ''; ?><br>
                        <?php if (!empty($selectedSession['teacher_name']) && !empty($selectedSession['teacher_is_public'])): ?>
                            👩‍🏫 <?php echo e($selectedSession['teacher_name']); ?>
                        <?php else: ?>
                            👩‍🏫 Teacher to be confirmed
                        <?php endif; ?>
                    </div>
                    <a class="enrol-chosen-change" href="<?php echo BASE_URL; ?>/modules/public/schedule.php">Choose a different class</a>
                </div>
            <?php endif; ?>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="branch_id">Preferred branch <span class="req">*</span></label>
                    <select id="branch_id" name="branch_id" required>
                        <option value="">Please choose…</option>
                        <?php foreach ($branches as $b): ?>
                            <?php
                                $branchSelected = $old
                                    ? $old_sel('branch_id', $b['id'])
                                    : ($selectedSession && (int)$selectedSession['branch_id'] === (int)$b['id'] ? ' selected' : '');
                            ?>
                            <option value="<?php echo e($b['id']); ?>"<?php echo $branchSelected; ?>>
                                <?php echo e($b['branch_name']); ?><?php echo $b['city'] ? ' — ' . e($b['city']) : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="class_session_id">Class &amp; time</label>
                    <select id="class_session_id" name="class_session_id">
                        <option value="">I’m not sure yet — please advise</option>
                        <?php foreach ($sessionsByBranch as $branchId => $sessions): ?>
                            <optgroup label="<?php echo e($sessions[0]['branch_name']); ?>" data-branch="<?php echo (int)$branchId; ?>">
                                <?php foreach ($sessions as $s): ?>
                                    <?php
                                        $sessSelected = $old
                                            ? $old_sel('class_session_id', $s['class_session_id'])
                                            : ($selectedSession && (int)$selectedSession['class_session_id'] === (int)$s['class_session_id'] ? ' selected' : '');
                                    ?>
                                    <option value="<?php echo e($s['class_session_id']); ?>"
                                            data-branch="<?php echo (int)$branchId; ?>"<?php echo $sessSelected; ?>>
                                        <?php echo e(enrolSessionLabel($s)); ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                    <p class="enrol-hint">Not sure which level fits? Leave this and we’ll recommend one after a short placement chat.</p>
                </div>

                <div class="enrol-field">
                    <label for="programme_id">Programme you’re interested in</label>
                    <select id="programme_id" name="programme_id">
                        <option value="">No preference</option>
                        <?php foreach ($programmes as $p): ?>
                            <option value="<?php echo e($p['id']); ?>" data-audience="<?php echo e($p['audience']); ?>"<?php echo $old_sel('programme_id', $p['id']); ?>>
                                <?php echo e($p['name']); ?><?php echo $p['audience'] !== 'GENERAL' ? ' (' . e(ucfirst(strtolower($p['audience']))) . ')' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="preferred_start">Preferred start date</label>
                    <input type="date" id="preferred_start" name="preferred_start"
                           min="<?php echo e(app_today()); ?>" value="<?php echo e($old_v('preferred_start')); ?>">
                </div>

                <div class="enrol-field enrol-field-full">
                    <label>Class format</label>
                    <div class="enrol-radio-row">
                        <?php foreach ($formats as $val => $label): ?>
                            <label class="enrol-radio">
                                <input type="radio" name="class_format" value="<?php echo e($val); ?>"<?php echo $old_radio('class_format', $val, $val === 'PHYSICAL'); ?>>
                                <?php echo e($label); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </fieldset>

        <!-- ────────────────────────── 2. Student ────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">2</span> Student details</legend>

            <div class="enrol-field enrol-field-full">
                <label>Who is this enrolment for? <span class="req">*</span></label>
                <div class="enrol-radio-row">
                    <label class="enrol-radio">
                        <input type="radio" name="enrol_for" value="SELF"<?php echo $old_radio('enrol_for', 'SELF', true); ?>> Myself (adult learner)
                    </label>
                    <label class="enrol-radio">
                        <input type="radio" name="enrol_for" value="CHILD"<?php echo $old_radio('enrol_for', 'CHILD'); ?>> My child or someone under my care
                    </label>
                </div>
            </div>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="full_name">Student’s full name (as per IC / passport) <span class="req">*</span></label>
                    <input type="text" id="full_name" name="full_name" maxlength="100" required autocomplete="name"
                           value="<?php echo e($old_v('full_name')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="preferred_name">Preferred name</label>
                    <input type="text" id="preferred_name" name="preferred_name" maxlength="60"
                           placeholder="What we should call the student" value="<?php echo e($old_v('preferred_name')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="chinese_name">Chinese name 中文名</label>
                    <input type="text" id="chinese_name" name="chinese_name" maxlength="60" lang="zh"
                           value="<?php echo e($old_v('chinese_name')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="date_of_birth">Date of birth <span class="req">*</span></label>
                    <input type="date" id="date_of_birth" name="date_of_birth" required
                           max="<?php echo e(app_today()); ?>" value="<?php echo e($old_v('date_of_birth')); ?>">
                    <p class="enrol-hint" id="ageHint" hidden></p>
                </div>

                <div class="enrol-field">
                    <label for="gender">Gender</label>
                    <select id="gender" name="gender">
                        <option value="">Prefer not to say</option>
                        <?php foreach ($genders as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('gender', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="id_number">IC / Passport number</label>
                    <input type="text" id="id_number" name="id_number" maxlength="50"
                           placeholder="e.g. 010203-14-5678" value="<?php echo e($old_v('id_number')); ?>">
                    <p class="enrol-hint">Needed before the first class — you can leave it blank for now.</p>
                </div>

                <div class="enrol-field">
                    <label for="nationality">Nationality</label>
                    <input type="text" id="nationality" name="nationality" maxlength="60"
                           value="<?php echo e($old_v('nationality', 'Malaysian')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="school_name">School / company <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="school_name" name="school_name" maxlength="120"
                           value="<?php echo e($old_v('school_name')); ?>">
                </div>
            </div>
        </fieldset>

        <!-- ────────────────────── 3. Parent / guardian ──────────────────── -->
        <fieldset class="enrol-card" id="guardianCard" hidden>
            <legend><span class="enrol-step">3</span> Parent / guardian</legend>
            <p class="enrol-card-intro">We need a contactable adult for any student under 18.</p>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="guardian_name">Parent / guardian name <span class="req">*</span></label>
                    <input type="text" id="guardian_name" name="guardian_name" maxlength="100" autocomplete="name"
                           value="<?php echo e($old_v('guardian_name')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="guardian_relationship">Relationship to student <span class="req">*</span></label>
                    <select id="guardian_relationship" name="guardian_relationship">
                        <option value="">Please choose…</option>
                        <?php foreach ($relations as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('guardian_relationship', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="guardian_mobile">Parent / guardian mobile <span class="req">*</span></label>
                    <input type="tel" id="guardian_mobile" name="guardian_mobile" maxlength="30"
                           placeholder="+60 12-345 6789" autocomplete="tel" value="<?php echo e($old_v('guardian_mobile')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="guardian_email">Parent / guardian email</label>
                    <input type="email" id="guardian_email" name="guardian_email" maxlength="100" autocomplete="email"
                           value="<?php echo e($old_v('guardian_email')); ?>">
                    <p class="enrol-hint">If given, the payment link is sent here too.</p>
                </div>
            </div>
        </fieldset>

        <!-- ───────────────────────── 4. Contact ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step" data-step-contact>4</span> Contact details</legend>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="mobile_number">Mobile number <span class="req">*</span></label>
                    <input type="tel" id="mobile_number" name="mobile_number" maxlength="30" required
                           placeholder="+60 12-345 6789" autocomplete="tel" value="<?php echo e($old_v('mobile_number')); ?>">
                    <p class="enrol-hint">We’ll WhatsApp you the class confirmation.</p>
                </div>

                <div class="enrol-field">
                    <label for="email">Email address <span class="req">*</span></label>
                    <input type="email" id="email" name="email" maxlength="100" required autocomplete="email"
                           value="<?php echo e($old_v('email')); ?>">
                    <p class="enrol-hint">Your payment link is sent here — please double-check it.</p>
                </div>

                <div class="enrol-field enrol-field-full">
                    <label for="address1">Address <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="address1" name="address1" maxlength="255"
                           placeholder="Street address" autocomplete="address-line1" value="<?php echo e($old_v('address1')); ?>">
                </div>

                <div class="enrol-field enrol-field-full">
                    <input type="text" id="address2" name="address2" maxlength="255"
                           placeholder="Apartment, unit, building (optional)" autocomplete="address-line2"
                           aria-label="Address line 2" value="<?php echo e($old_v('address2')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="postcode">Postcode</label>
                    <input type="text" id="postcode" name="postcode" maxlength="20"
                           inputmode="numeric" autocomplete="postal-code" value="<?php echo e($old_v('postcode')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="city">City / town</label>
                    <input type="text" id="city" name="city" maxlength="100" autocomplete="address-level2"
                           value="<?php echo e($old_v('city')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="state">State</label>
                    <select id="state" name="state" autocomplete="address-level1">
                        <option value="">Please choose…</option>
                        <?php foreach ($states as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('state', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </fieldset>

        <!-- ──────────────────── 5. Learning background ──────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step" data-step-background>5</span> Mandarin background</legend>

            <div class="enrol-field enrol-field-full">
                <label>How much Mandarin does the student already have? <span class="req">*</span></label>
                <div class="enrol-radio-col">
                    <?php foreach ($experience as $val => $label): ?>
                        <label class="enrol-radio">
                            <input type="radio" name="experience" value="<?php echo e($val); ?>" required<?php echo $old_radio('experience', $val); ?>>
                            <?php echo e($label); ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="prior_study">Where has the student studied before? <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="prior_study" name="prior_study" maxlength="150"
                           placeholder="School, centre, tutor, self-taught…" value="<?php echo e($old_v('prior_study')); ?>">
                </div>

                <div class="enrol-field">
                    <label for="hsk_level">HSK level held <span class="enrol-opt">(optional)</span></label>
                    <select id="hsk_level" name="hsk_level">
                        <option value="">None / not sure</option>
                        <?php foreach ($hskLevels as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('hsk_level', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="enrol-field enrol-field-full">
                <label>What’s the main goal? <span class="enrol-hint-inline">Choose any that apply</span></label>
                <div class="enrol-check-grid">
                    <?php foreach ($goals as $value => $label): ?>
                        <label class="enrol-check">
                            <input type="checkbox" name="goals[]" value="<?php echo e($value); ?>"<?php echo $old_goal($value); ?>
                                   data-summary-group="Main goal" data-summary-label="<?php echo e($label); ?>">
                            <?php echo e($label); ?>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        </fieldset>

        <!-- ───────────────────────── 6. Anything else ───────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step" data-step-extra>6</span> Anything else we should know?</legend>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="referral_source">How did you hear about us?</label>
                    <select id="referral_source" name="referral_source">
                        <option value="">Please choose…</option>
                        <?php foreach ($referrals as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('referral_source', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="referral_name">Who referred you? <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="referral_name" name="referral_name" maxlength="100"
                           value="<?php echo e($old_v('referral_name')); ?>">
                </div>

                <div class="enrol-field enrol-field-full">
                    <label for="notes">Questions, medical or learning needs, scheduling constraints</label>
                    <textarea id="notes" name="notes" rows="4" maxlength="1000"
                              placeholder="Anything that helps us place the student in the right class."><?php echo e($old_v('notes')); ?></textarea>
                </div>
            </div>
        </fieldset>

        <!-- ───────────────────────── 7. Consent ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step" data-step-consent>7</span> Consent</legend>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_pdpa" id="consent_pdpa" required<?php echo $old_check('consent_pdpa'); ?>
                       data-summary-group="Consent" data-summary-label="Agreed to data use (PDPA)">
                <span>
                    <strong>I agree to EDU Mandarin holding and using these details</strong> to process this
                    enrolment and contact me about classes, in line with the Personal Data Protection Act 2010.
                    <span class="req">*</span>
                </span>
            </label>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_terms" id="consent_terms" required<?php echo $old_check('consent_terms'); ?>
                       data-summary-group="Consent" data-summary-label="Understands this is a request, not a confirmed place">
                <span>
                    <strong>I understand this is a request to enrol, not a confirmed place.</strong>
                    The centre will confirm availability and fees with me before anything is charged.
                    <span class="req">*</span>
                </span>
            </label>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_media"<?php echo $old_check('consent_media'); ?>
                       data-summary-group="Consent" data-summary-label="Happy for class photos to be used">
                <span>
                    I’m happy for photos or videos taken in class to be used in EDU Mandarin’s materials.
                    <span class="enrol-opt">(optional — you can say no and still enrol)</span>
                </span>
            </label>
        </fieldset>

        <div class="enrol-actions">
            <button type="submit" class="pub-btn pub-btn-primary enrol-submit">Review my details</button>
        </div>
        <p class="enrol-actions-note">
            “Review my details” checks the form and shows you a summary first — nothing is sent until you
            confirm it on the next screen.
        </p>
    </form>

    <!-- Read-back summary, filled by JS once the form validates. The confirm
         button here is what actually posts the form. -->
    <section class="enrol-summary" id="enrolSummary" hidden aria-live="polite">
        <h2>Please check your details</h2>
        <p class="enrol-summary-lead">
            Nothing has been sent yet. Read this through — once you confirm, we will save your registration
            and take you to the payment page.
        </p>
        <dl class="enrol-summary-list" id="enrolSummaryList"></dl>
        <div class="enrol-actions">
            <button type="button" class="pub-btn pub-btn-primary enrol-submit" id="enrolConfirmBtn">
                Confirm and submit
            </button>
            <button type="button" class="pub-btn pub-btn-ghost" id="enrolEditBtn">Back to the form</button>
        </div>
        <p class="enrol-actions-note">
            Next: a payment page with our DuitNow QR, where you also upload your receipt.
            Registration fee RM <?php echo e(number_format($fee, 2)); ?>.
        </p>
    </section>
</div>

<script>
(function () {
    var form = document.getElementById('enrolForm');
    if (!form) return;

    var guardianCard = document.getElementById('guardianCard');
    var guardianFields = ['guardian_name', 'guardian_relationship', 'guardian_mobile'];
    var dobInput = document.getElementById('date_of_birth');
    var ageHint = document.getElementById('ageHint');
    var summary = document.getElementById('enrolSummary');
    var summaryList = document.getElementById('enrolSummaryList');

    function age(dobValue) {
        if (!dobValue) return null;
        var dob = new Date(dobValue + 'T00:00:00');
        if (isNaN(dob)) return null;
        var now = new Date();
        var years = now.getFullYear() - dob.getFullYear();
        var m = now.getMonth() - dob.getMonth();
        if (m < 0 || (m === 0 && now.getDate() < dob.getDate())) years--;
        return years;
    }

    // The guardian block is required by the student's actual age, not only by
    // the radio: someone can pick "Myself" and then enter a date of birth that
    // makes them 12. Age wins whenever it is known. The POST handler applies
    // exactly the same rule — this is the convenience copy, not the authority.
    function syncGuardian() {
        var forChild = form.querySelector('input[name="enrol_for"]:checked').value === 'CHILD';
        var years = age(dobInput.value);

        if (years !== null) {
            ageHint.hidden = false;
            ageHint.textContent = years >= 0 && years < 120
                ? 'Age ' + years + (years < 18 ? ' — a parent or guardian’s details are needed below.' : '')
                : 'Please check that date.';
        } else {
            ageHint.hidden = true;
        }

        var needsGuardian = forChild || (years !== null && years < 18);
        guardianCard.hidden = !needsGuardian;

        guardianFields.forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            if (needsGuardian) {
                el.setAttribute('required', 'required');
            } else {
                el.removeAttribute('required');
                el.setCustomValidity('');
            }
        });

        renumberSteps();
    }

    // Steps are numbered for the visitor, so hiding the guardian card must not
    // leave a gap in the sequence.
    function renumberSteps() {
        var visible = Array.prototype.filter.call(
            form.querySelectorAll('.enrol-card'),
            function (card) { return !card.hidden; }
        );
        visible.forEach(function (card, i) {
            var badge = card.querySelector('.enrol-step');
            if (badge) badge.textContent = String(i + 1);
        });
    }

    form.querySelectorAll('input[name="enrol_for"]').forEach(function (r) {
        r.addEventListener('change', syncGuardian);
    });
    dobInput.addEventListener('change', syncGuardian);
    dobInput.addEventListener('input', syncGuardian);

    // Narrow the class list to the chosen branch — a picker listing every
    // branch's timetable is unusable once there are more than a couple.
    var branchSelect = document.getElementById('branch_id');
    var classSelect = document.getElementById('class_session_id');

    function syncClasses() {
        var branch = branchSelect.value;
        var selectedStillValid = false;

        Array.prototype.forEach.call(classSelect.querySelectorAll('optgroup'), function (group) {
            var match = !branch || group.dataset.branch === branch;
            group.hidden = !match;
            Array.prototype.forEach.call(group.querySelectorAll('option'), function (opt) {
                opt.hidden = !match;
                opt.disabled = !match;
                if (match && opt.selected) selectedStillValid = true;
            });
        });

        if (!selectedStillValid) classSelect.value = '';
    }

    branchSelect.addEventListener('change', syncClasses);

    // Picking a class implies its branch, so keep the two in step.
    classSelect.addEventListener('change', function () {
        var opt = classSelect.selectedOptions[0];
        if (opt && opt.dataset.branch && branchSelect.value !== opt.dataset.branch) {
            branchSelect.value = opt.dataset.branch;
            syncClasses();
        }
    });

    function labelFor(field) {
        var wrap = field.closest('.enrol-field');
        var label = wrap && wrap.querySelector('label');
        if (label) return label.textContent.replace('*', '').replace('(optional)', '').trim();
        var group = field.closest('fieldset');
        return group ? group.querySelector('legend').textContent.trim() : field.name;
    }

    function readableValue(field) {
        if (field.tagName === 'SELECT') {
            // An empty value is the placeholder ("No preference", "None / not
            // sure"). Reading that back as an answer makes the summary look
            // like the visitor chose something they didn't.
            if (field.value === '') return '';
            return field.selectedOptions[0] ? field.selectedOptions[0].textContent.trim() : '';
        }
        return field.value.trim();
    }

    function buildSummary() {
        var out = [];

        function push(term, value) {
            if (value === '' || value === null || value === undefined) return;
            out.push([term, value]);
        }

        // Grouped roughly as the form reads, so the visitor can check it against
        // what they typed rather than hunting through a flat dump.
        Array.prototype.forEach.call(form.querySelectorAll('.enrol-card'), function (card) {
            if (card.hidden) return;
            var section = card.querySelector('legend').textContent.replace(/^\d+\s*/, '').trim();
            var rows = [];

            // Checkboxes are collapsed into one row per group ("Main goal",
            // "Consent") — a row per ticked box, labelled with its raw field
            // name, is unreadable, and the consent boxes would each dump their
            // whole legal paragraph as the value.
            var groups = {};
            var groupOrder = [];

            Array.prototype.forEach.call(card.querySelectorAll('input, select, textarea'), function (field) {
                if (field.type === 'radio') {
                    if (!field.checked) return;
                    rows.push([labelFor(field) || field.name, field.parentElement.textContent.trim()]);
                } else if (field.type === 'checkbox') {
                    if (!field.checked) return;
                    var group = field.dataset.summaryGroup || labelFor(field) || 'Selected';
                    var item = field.dataset.summaryLabel || field.parentElement.textContent.trim();
                    if (!groups[group]) { groups[group] = []; groupOrder.push(group); }
                    groups[group].push(item);
                } else {
                    var v = readableValue(field);
                    if (v) rows.push([labelFor(field), v]);
                }
            });

            groupOrder.forEach(function (group) {
                rows.push([group, groups[group].join(', ')]);
            });

            if (rows.length) {
                push('__section__', section);
                rows.forEach(function (r) { push(r[0], r[1]); });
            }
        });

        summaryList.innerHTML = out.map(function (row) {
            if (row[0] === '__section__') {
                return '<dt class="enrol-summary-section" colspan="2">' + escapeHtml(row[1]) + '</dt>';
            }
            return '<div class="enrol-summary-row"><dt>' + escapeHtml(row[0]) + '</dt><dd>' + escapeHtml(row[1]) + '</dd></div>';
        }).join('');
    }

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // First submit shows the read-back summary instead of posting. The real
    // post happens from the confirm button below, via form.submit() — which
    // does not fire this handler, so there is no loop to guard against.
    form.addEventListener('submit', function (evt) {
        evt.preventDefault();

        form.querySelectorAll('.enrol-invalid').forEach(function (el) {
            el.classList.remove('enrol-invalid');
        });

        if (!form.checkValidity()) {
            var firstBad = form.querySelector(':invalid');
            if (firstBad) {
                var card = firstBad.closest('.enrol-card');
                if (card && card.hidden) card.hidden = false;
                var wrap = firstBad.closest('.enrol-field') || firstBad.closest('.enrol-card');
                if (wrap) wrap.classList.add('enrol-invalid');
                firstBad.focus();
                firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstBad.reportValidity();
            }
            return;
        }

        buildSummary();
        form.hidden = true;
        summary.hidden = false;
        summary.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    var confirmBtn = document.getElementById('enrolConfirmBtn');
    confirmBtn.addEventListener('click', function () {
        // Disabled on the way out: this POST creates a registration, and a
        // double-click on a slow connection would create two.
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Submitting…';
        form.submit();
    });

    document.getElementById('enrolEditBtn').addEventListener('click', function () {
        summary.hidden = true;
        form.hidden = false;
        form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });

    syncGuardian();
    syncClasses();
})();
</script>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
