<?php
/**
 * Public teacher application form ("Teach with us").
 *
 * Writes ONE row to teacher_applications with status NEW and nothing else. No
 * user, no teacher, no login — an Admin creates those from
 * modules/admin/teachers/application.php after reviewing it.
 *
 * THIS IS AN UNAUTHENTICATED INSERT ENDPOINT ON THE OPEN INTERNET, guarded the
 * same way as enroll.php:
 *   · enum-ish fields are checked against the maps in
 *     includes/teacher-applications.php — anything else is discarded
 *   · preferred branches must be ACTIVE branch ids
 *   · a honeypot field plus a per-IP hourly cap absorb casual scripted abuse
 *   · CSRF is enforced so the endpoint cannot be driven from another origin
 *   · no file uploads, on purpose — a CV can be requested at interview
 *
 * Gated by feature_teacher_applications, which ships OFF — see
 * teacher_applications_enabled(). A signed-in super admin always sees it.
 */

$pageTitle = 'Teach With Us';

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/enrolment.php';          // shared gender / state maps
require_once __DIR__ . '/../../includes/teacher-applications.php';

$db  = new Database();
$pdo = $db->connect();

// Checked before the POST handler so the flag closes the write path too.
if (!teacher_applications_enabled()) {
    redirect('modules/public/teachers.php');
}

$previewOnly = empty(get_feature_flags()['feature_teacher_applications']); // super admin previewing

ensure_teacher_applications_schema($pdo);

$branches    = teacher_application_branch_options($pdo);
$genders     = enrolment_gender_options();
$states      = enrolment_state_options();
$formats     = teacher_application_format_options();
$employments = teacher_application_employment_options();
$waUrl       = 'https://wa.me/60166228057';

$submitted = isset($_GET['sent']);

/* -------------------------------------------------------- POST handler --- */

$errors = [];
$old    = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    $old = $_POST;
    $ip  = client_ip();

    /** Trimmed scalar capped at the column width — truncate, don't reject. */
    $str = function (string $key, int $max) {
        $v = trim((string)($_POST[$key] ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $max);
    };

    /** Value only if it is a key of $options, else null. */
    $pick = function (string $key, array $options) {
        $v = trim((string)($_POST[$key] ?? ''));
        return isset($options[$v]) ? $v : null;
    };

    // A filled honeypot gets the ordinary success redirect, minus the row.
    $honeypot = trim((string)($_POST['website'] ?? ''));

    if ($honeypot === '' && teacher_application_recent_count($pdo, $ip) >= teacher_application_rate_limit()) {
        $errors[] = 'We have received several applications from your connection in the last hour. '
            . 'Please try again later, or message us on WhatsApp.';
    }

    $consentPdpa   = !empty($_POST['consent_pdpa']);
    $consentPublic = !empty($_POST['consent_public']);
    if (!$consentPdpa) {
        $errors[] = 'Please agree to how we use your details before submitting.';
    }

    $fullName = $str('full_name', 100);
    if ($fullName === null) {
        $errors[] = 'Please enter your full name.';
    }

    $email = $str('email', 100);
    if ($email === null) {
        $errors[] = 'Please enter an email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'That email address does not look right — it is how we will contact you.';
    }

    $mobile = $str('mobile_number', 30);
    if ($mobile === null) {
        $errors[] = 'Please enter a mobile number.';
    } elseif (!preg_match('/^[0-9+\-\s()]{7,30}$/', $mobile)) {
        $errors[] = 'That mobile number does not look right.';
    }

    $validBranchIds = array_map('intval', array_column($branches, 'id'));
    $branchIds = array_values(array_intersect(
        array_unique(array_map('intval', (array)($_POST['branch_ids'] ?? []))),
        $validBranchIds
    ));

    $format     = $pick('teaching_format', $formats) ?? 'EITHER';
    $employment = $pick('employment_type', $employments) ?? 'EITHER';
    if (!$branchIds && $format === 'PHYSICAL') {
        $errors[] = 'Please choose at least one branch you could teach at in person.';
    }

    $years = (int)($_POST['years_of_experience'] ?? 0);
    if ($years < 0 || $years > 60) {
        $errors[] = 'Please check your years of teaching experience.';
    }

    $qualifications = $str('qualifications', 2000);
    if ($qualifications === null) {
        $errors[] = 'Please tell us about your qualifications.';
    }

    $videoUrl = $str('intro_video_url', 255);
    if ($videoUrl !== null && !teacher_video_url_is_valid($videoUrl)) {
        $errors[] = 'The intro video link must be a YouTube or Vimeo link (or leave it blank).';
    }

    if ($honeypot === '' && !$errors) {
        try {
            $pdo->prepare("
                INSERT INTO teacher_applications (
                    status, full_name, chinese_name, email, mobile_number, gender, city, state,
                    preferred_branch_ids, teaching_format, employment_type, specialization,
                    years_of_experience, qualifications, languages, biography, availability,
                    intro_video_url, consent_pdpa, consent_public, submitted_ip, user_agent
                ) VALUES (
                    'NEW', :full_name, :chinese_name, :email, :mobile_number, :gender, :city, :state,
                    :branches, :format, :employment, :specialization,
                    :years, :qualifications, :languages, :biography, :availability,
                    :video, :consent_pdpa, :consent_public, :ip, :ua
                )
            ")->execute([
                'full_name'      => $fullName,
                'chinese_name'   => $str('chinese_name', 60),
                'email'          => $email,
                'mobile_number'  => $mobile,
                'gender'         => $pick('gender', $genders),
                'city'           => $str('city', 100),
                'state'          => $pick('state', $states),
                'branches'       => implode(',', $branchIds),
                'format'         => $format,
                'employment'     => $employment,
                'specialization' => $str('specialization', 150),
                'years'          => $years,
                'qualifications' => $qualifications,
                'languages'      => $str('languages', 150),
                'biography'      => $str('biography', 3000),
                'availability'   => $str('availability', 500),
                'video'          => $videoUrl,
                'consent_pdpa'   => 1,
                'consent_public' => $consentPublic ? 1 : 0,
                'ip'             => $ip,
                'ua'             => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ]);
            $applicationId = (int)$pdo->lastInsertId();
            $reference     = teacher_application_assign_reference_code($pdo, $applicationId);

            $auditBranches = [];
            foreach ($branches as $b) {
                if (in_array((int)$b['id'], $branchIds, true)) {
                    $auditBranches[] = (string)$b['branch_name'];
                }
            }
            audit_log('TEACHER_APPLICATION', 'TEACHERS',
                'Teacher application ' . $reference . ' received from a visitor, ' . $fullName . ' (' . $email . ')'
                . ' — teaching: ' . (teacher_application_format_options()[$format] ?? (string)$format)
                . ($auditBranches ? ', branches: ' . implode(', ', $auditBranches) : ''),
                ['entity' => ['teacher', 0, 'Applicant ' . $fullName . ' (' . $reference . ')'],
                 'branch' => count($branchIds) === 1 ? (int)$branchIds[0] : null]);

            send_teacher_application_received_email([
                'id'             => $applicationId,
                'reference_code' => $reference,
                'full_name'      => $fullName,
                'email'          => $email,
            ]);

            flash_set('success', 'Application ' . $reference . ' received — thank you! '
                . 'Our team will review it and contact you if there is a good fit.');
            redirect('modules/public/teach-with-us.php?sent=1');
        } catch (Throwable $e) {
            error_log('Teacher application insert failed: ' . $e->getMessage());
            $errors[] = 'Something went wrong saving your application. Please try again, or message us on WhatsApp.';
        }
    } elseif ($honeypot !== '') {
        redirect('modules/public/teach-with-us.php?sent=1');
    }
}

/* ------------------------------------------------- redisplay helpers ----- */

$old_v = function (string $key, string $default = '') use ($old) {
    return array_key_exists($key, $old) && is_scalar($old[$key]) ? (string)$old[$key] : $default;
};
$old_sel = function (string $key, $value) use ($old) {
    return array_key_exists($key, $old) && (string)$old[$key] === (string)$value ? ' selected' : '';
};
$old_radio = function (string $key, $value, bool $isDefault = false) use ($old) {
    if (!array_key_exists($key, $old)) {
        return $isDefault ? ' checked' : '';
    }
    return (string)$old[$key] === (string)$value ? ' checked' : '';
};
$old_check = function (string $key) use ($old) {
    return !empty($old[$key]) ? ' checked' : '';
};
$old_branch = function (int $id) use ($old) {
    return in_array((string)$id, array_map('strval', (array)($old['branch_ids'] ?? [])), true) ? ' checked' : '';
};

require_once __DIR__ . '/../../includes/public-header.php';
?>

<section class="pub-hero enrol-hero">
    <h1>Teach With Us</h1>
    <p>We are always looking for passionate Mandarin teachers. Tell us about yourself — it takes about five minutes, and our team reads every application personally.</p>
</section>

<div class="enrol-wrap">

    <?php if ($previewOnly): ?>
        <div class="enrol-preview-flag">
            <strong>Super admin preview.</strong> This page is not public yet — Release Control → Public Site →
            “Public Teacher Applications” switches it on for visitors. Submitting here creates a real
            application record.
        </div>
    <?php endif; ?>

    <?php flash_render(); ?>

    <?php if ($submitted): ?>
        <div class="enrol-notice">
            <span class="enrol-notice-icon" aria-hidden="true">✓</span>
            <div>
                <strong>What happens next.</strong>
                We review applications in the order they arrive. If your experience fits an opening, we will
                email or call you to arrange a chat. There is nothing else you need to do.
                <br><br>
                <a href="<?php echo BASE_URL; ?>/modules/public/teachers.php">Back to our teachers</a>
            </div>
        </div>
    <?php else: ?>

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
            Submitting this form does not create an account. Our team reviews it and, if there is a fit,
            contacts you for an interview. Questions first? <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Message us on WhatsApp</a>.
        </div>
    </div>

    <form class="enrol-form" id="teachForm" method="post"
          action="<?php echo BASE_URL; ?>/modules/public/teach-with-us.php" novalidate>

        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

        <!-- Honeypot: hidden from people, tempting to bots. Keep the label. -->
        <div class="enrol-hp" aria-hidden="true">
            <label for="website">Leave this field empty</label>
            <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
        </div>

        <!-- ─────────────────────────── 1. About you ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">1</span> About you</legend>
            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="full_name">Full name <span class="req">*</span></label>
                    <input type="text" id="full_name" name="full_name" maxlength="100" required autocomplete="name"
                           value="<?php echo e($old_v('full_name')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="chinese_name">Chinese name <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="chinese_name" name="chinese_name" maxlength="60"
                           value="<?php echo e($old_v('chinese_name')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="email">Email <span class="req">*</span></label>
                    <input type="email" id="email" name="email" maxlength="100" required autocomplete="email"
                           value="<?php echo e($old_v('email')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="mobile_number">Mobile number <span class="req">*</span></label>
                    <input type="tel" id="mobile_number" name="mobile_number" maxlength="30" required autocomplete="tel"
                           placeholder="e.g. 012-345 6789" value="<?php echo e($old_v('mobile_number')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="gender">Gender <span class="enrol-opt">(optional)</span></label>
                    <select id="gender" name="gender">
                        <option value="">Prefer not to say</option>
                        <?php foreach ($genders as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('gender', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="enrol-field">
                    <label for="city">City / area you live in <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="city" name="city" maxlength="100"
                           value="<?php echo e($old_v('city')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="state">State <span class="enrol-opt">(optional)</span></label>
                    <select id="state" name="state">
                        <option value="">Please choose…</option>
                        <?php foreach ($states as $val => $label): ?>
                            <option value="<?php echo e($val); ?>"<?php echo $old_sel('state', $val); ?>><?php echo e($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </fieldset>

        <!-- ─────────────────────────── 2. Where & how ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">2</span> Where and how you would teach</legend>
            <div class="enrol-grid">
                <div class="enrol-field enrol-field-full">
                    <label>Teaching format</label>
                    <div class="enrol-radio-row">
                        <?php foreach ($formats as $val => $label): ?>
                            <label class="enrol-radio">
                                <input type="radio" name="teaching_format" value="<?php echo e($val); ?>"<?php echo $old_radio('teaching_format', $val, $val === 'EITHER'); ?>>
                                <?php echo e($label); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="enrol-field enrol-field-full">
                    <label>Preferred branches</label>
                    <div class="enrol-check-grid">
                        <?php foreach ($branches as $b): ?>
                            <label class="enrol-check">
                                <input type="checkbox" name="branch_ids[]" value="<?php echo (int)$b['id']; ?>"<?php echo $old_branch((int)$b['id']); ?>>
                                <span><?php echo e($b['branch_name']); ?><?php echo $b['city'] ? ' — ' . e($b['city']) : ''; ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <p class="enrol-hint">Leave all unticked if you only want to teach online. Choose at least one if you picked “In person”.</p>
                </div>

                <div class="enrol-field enrol-field-full">
                    <label>Looking for</label>
                    <div class="enrol-radio-row">
                        <?php foreach ($employments as $val => $label): ?>
                            <label class="enrol-radio">
                                <input type="radio" name="employment_type" value="<?php echo e($val); ?>"<?php echo $old_radio('employment_type', $val, $val === 'EITHER'); ?>>
                                <?php echo e($label); ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="enrol-field enrol-field-full">
                    <label for="availability">When are you available? <span class="enrol-opt">(optional)</span></label>
                    <textarea id="availability" name="availability" rows="2" maxlength="500"
                              placeholder="e.g. Weekday evenings after 7 pm, Saturday mornings"><?php echo e($old_v('availability')); ?></textarea>
                </div>
            </div>
        </fieldset>

        <!-- ─────────────────────────── 3. Experience ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">3</span> Your teaching experience</legend>
            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="years_of_experience">Years teaching Mandarin <span class="req">*</span></label>
                    <input type="number" id="years_of_experience" name="years_of_experience" min="0" max="60" required
                           value="<?php echo e($old_v('years_of_experience', '0')); ?>">
                </div>
                <div class="enrol-field">
                    <label for="specialization">Specialisation <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="specialization" name="specialization" maxlength="150"
                           placeholder="e.g. Kids, HSK prep, conversational, business"
                           value="<?php echo e($old_v('specialization')); ?>">
                </div>
                <div class="enrol-field enrol-field-full">
                    <label for="languages">Languages you can teach in <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="languages" name="languages" maxlength="150"
                           placeholder="e.g. Mandarin, English, Bahasa Melayu"
                           value="<?php echo e($old_v('languages')); ?>">
                </div>
                <div class="enrol-field enrol-field-full">
                    <label for="qualifications">Qualifications and certificates <span class="req">*</span></label>
                    <textarea id="qualifications" name="qualifications" rows="3" maxlength="2000" required
                              placeholder="Degrees, teaching certificates (e.g. CTCSOL), HSK/PSC level, relevant training"><?php echo e($old_v('qualifications')); ?></textarea>
                </div>
                <div class="enrol-field enrol-field-full">
                    <label for="biography">Tell us about yourself and your teaching <span class="enrol-opt">(optional)</span></label>
                    <textarea id="biography" name="biography" rows="5" maxlength="3000"
                              placeholder="Where you have taught, the students you enjoy teaching, your teaching style"><?php echo e($old_v('biography')); ?></textarea>
                </div>
                <div class="enrol-field enrol-field-full">
                    <label for="intro_video_url">Short intro video link <span class="enrol-opt">(optional)</span></label>
                    <input type="url" id="intro_video_url" name="intro_video_url" maxlength="255"
                           placeholder="YouTube or Vimeo link" value="<?php echo e($old_v('intro_video_url')); ?>">
                    <p class="enrol-hint">A one-minute self-introduction helps us a lot, but it is not required.</p>
                </div>
            </div>
        </fieldset>

        <!-- ─────────────────────────── 4. Consent ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step">4</span> Consent</legend>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_pdpa" required<?php echo $old_check('consent_pdpa'); ?>>
                <span>
                    <strong>I agree to EDU Mandarin holding and using these details</strong> to review my application
                    and contact me about teaching opportunities, in line with the Personal Data Protection Act 2010.
                    <span class="req">*</span>
                </span>
            </label>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_public"<?php echo $old_check('consent_public'); ?>>
                <span>
                    If I am hired, I am happy for my name, photo and teaching profile to appear on the EDU Mandarin website.
                    <span class="enrol-opt">(optional — you can say no and still apply)</span>
                </span>
            </label>
        </fieldset>

        <div class="enrol-actions">
            <button type="submit" class="pub-btn pub-btn-primary enrol-submit" id="teachSubmitBtn">Submit application</button>
        </div>
    </form>
    <?php endif; ?>
</div>

<?php if (!$submitted): ?>
<script>
(function () {
    var form = document.getElementById('teachForm');
    if (!form) return;
    var btn = document.getElementById('teachSubmitBtn');

    form.addEventListener('submit', function (evt) {
        form.querySelectorAll('.enrol-invalid').forEach(function (el) { el.classList.remove('enrol-invalid'); });

        if (!form.checkValidity()) {
            evt.preventDefault();
            var firstBad = form.querySelector(':invalid');
            if (firstBad) {
                var wrap = firstBad.closest('.enrol-field') || firstBad.closest('.enrol-card');
                if (wrap) wrap.classList.add('enrol-invalid');
                firstBad.focus();
                firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstBad.reportValidity();
            }
            return;
        }
        // This POST creates a record — a double-click must not create two.
        btn.disabled = true;
        btn.textContent = 'Submitting…';
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
