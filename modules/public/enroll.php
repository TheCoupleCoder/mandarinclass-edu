<?php
/**
 * Public enrolment form — PHASE 1: THE FORM ONLY.
 *
 * Nothing here submits or stores anything yet. The form validates in the
 * browser and then shows the visitor a read-back summary of everything they
 * entered, with the WhatsApp fallback to actually complete the enrolment.
 * Phase 2 adds the POST handler and an enrolment_submissions table; until then
 * there is deliberately no server-side write path, so there is nothing here
 * that can be abused to create records.
 *
 * Field names are chosen to match the columns they will eventually land in
 * (users.full_name / date_of_birth / id_number / mobile_number / address1… ,
 * students.enrollment_date, and a guardian row on users with role PARENT), so
 * phase 2 is a mapping exercise rather than a redesign.
 *
 * Gated by feature_public_enrollment, which ships OFF — see
 * public_enrollment_enabled(). A signed-in super admin always sees it.
 */

$pageTitle = 'Enrol in a Class';

require_once __DIR__ . '/../../includes/public-header.php';
require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

// Not released yet → send visitors back to the schedule, where the WhatsApp
// "coming soon" path still lives. Not a hard 404: the page genuinely exists,
// it just isn't open.
if (!public_enrollment_enabled()) {
    redirect('modules/public/schedule.php');
}

$previewOnly = !is_feature_enabled('feature_public_enrollment'); // super admin previewing an unreleased page

/* ------------------------------------------------------------- context --- */

// Which class the visitor clicked "Enrol Now" on, if any. Everything is
// re-derived from the database rather than trusted from the query string —
// the class name shown must be the real one, not whatever was in the URL.
$requestedSessionId = (int)($_GET['class_session_id'] ?? 0);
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

$waUrl = 'https://wa.me/60166228057';

// Malaysian states — a free-text state field produces "KL", "K.L.", "Kuala
// Lumpur" and "Wilayah Persekutuan" for the same place, which is painful to
// clean up later.
$states = [
    'Johor', 'Kedah', 'Kelantan', 'Melaka', 'Negeri Sembilan', 'Pahang',
    'Perak', 'Perlis', 'Pulau Pinang', 'Sabah', 'Sarawak', 'Selangor',
    'Terengganu', 'W.P. Kuala Lumpur', 'W.P. Labuan', 'W.P. Putrajaya',
    'Outside Malaysia',
];
?>

<section class="pub-hero enrol-hero">
    <h1>Enrol in a Class</h1>
    <p>Tell us a little about the student and which class suits you. It takes about three minutes — our team will confirm your place and the fees before anything is charged.</p>
</section>

<div class="enrol-wrap">

    <?php if ($previewOnly): ?>
        <div class="enrol-preview-flag">
            <strong>Super admin preview.</strong> This page is not public yet — Release Control → Public Site →
            “Public Online Enrolment” switches it on for visitors.
        </div>
    <?php endif; ?>

    <div class="enrol-notice">
        <span class="enrol-notice-icon" aria-hidden="true">ⓘ</span>
        <div>
            <strong>Online submission isn’t switched on yet.</strong>
            You can fill in the form below and review your details, but it can’t be sent to us from here just yet.
            To secure your place today, <a href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">message us on WhatsApp</a>
            and we’ll take it from there.
        </div>
    </div>

    <form class="enrol-form" id="enrolForm" novalidate>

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
                            <option value="<?php echo e($b['id']); ?>"
                                <?php echo $selectedSession && (int)$selectedSession['branch_id'] === (int)$b['id'] ? 'selected' : ''; ?>>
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
                            <?php
                                $branchName = $sessions[0]['branch_name'];
                            ?>
                            <optgroup label="<?php echo e($branchName); ?>" data-branch="<?php echo (int)$branchId; ?>">
                                <?php foreach ($sessions as $s): ?>
                                    <option value="<?php echo e($s['class_session_id']); ?>"
                                            data-branch="<?php echo (int)$branchId; ?>"
                                        <?php echo $selectedSession && (int)$selectedSession['class_session_id'] === (int)$s['class_session_id'] ? 'selected' : ''; ?>>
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
                            <option value="<?php echo e($p['id']); ?>" data-audience="<?php echo e($p['audience']); ?>">
                                <?php echo e($p['name']); ?><?php echo $p['audience'] !== 'GENERAL' ? ' (' . e(ucfirst(strtolower($p['audience']))) . ')' : ''; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="preferred_start">Preferred start date</label>
                    <input type="date" id="preferred_start" name="preferred_start"
                           min="<?php echo e(app_today()); ?>" value="">
                </div>

                <div class="enrol-field enrol-field-full">
                    <label>Class format</label>
                    <div class="enrol-radio-row">
                        <label class="enrol-radio"><input type="radio" name="class_format" value="PHYSICAL" checked> In person at the centre</label>
                        <label class="enrol-radio"><input type="radio" name="class_format" value="ONLINE"> Online</label>
                        <label class="enrol-radio"><input type="radio" name="class_format" value="EITHER"> Either is fine</label>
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
                        <input type="radio" name="enrol_for" value="SELF" checked> Myself (adult learner)
                    </label>
                    <label class="enrol-radio">
                        <input type="radio" name="enrol_for" value="CHILD"> My child or someone under my care
                    </label>
                </div>
            </div>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="full_name">Student’s full name (as per IC / passport) <span class="req">*</span></label>
                    <input type="text" id="full_name" name="full_name" maxlength="100" required autocomplete="name">
                </div>

                <div class="enrol-field">
                    <label for="preferred_name">Preferred name</label>
                    <input type="text" id="preferred_name" name="preferred_name" maxlength="60"
                           placeholder="What we should call the student">
                </div>

                <div class="enrol-field">
                    <label for="chinese_name">Chinese name 中文名</label>
                    <input type="text" id="chinese_name" name="chinese_name" maxlength="60" lang="zh">
                </div>

                <div class="enrol-field">
                    <label for="date_of_birth">Date of birth <span class="req">*</span></label>
                    <input type="date" id="date_of_birth" name="date_of_birth" required
                           max="<?php echo e(app_today()); ?>">
                    <p class="enrol-hint" id="ageHint" hidden></p>
                </div>

                <div class="enrol-field">
                    <label for="gender">Gender</label>
                    <select id="gender" name="gender">
                        <option value="">Prefer not to say</option>
                        <option value="MALE">Male</option>
                        <option value="FEMALE">Female</option>
                        <option value="OTHER">Other</option>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="id_number">IC / Passport number</label>
                    <input type="text" id="id_number" name="id_number" maxlength="50"
                           placeholder="e.g. 010203-14-5678">
                    <p class="enrol-hint">Needed before the first class — you can leave it blank for now.</p>
                </div>

                <div class="enrol-field">
                    <label for="nationality">Nationality</label>
                    <input type="text" id="nationality" name="nationality" maxlength="60" value="Malaysian">
                </div>

                <div class="enrol-field">
                    <label for="school_name">School / company <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="school_name" name="school_name" maxlength="120">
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
                    <input type="text" id="guardian_name" name="guardian_name" maxlength="100" autocomplete="name">
                </div>

                <div class="enrol-field">
                    <label for="guardian_relationship">Relationship to student <span class="req">*</span></label>
                    <select id="guardian_relationship" name="guardian_relationship">
                        <option value="">Please choose…</option>
                        <option value="MOTHER">Mother</option>
                        <option value="FATHER">Father</option>
                        <option value="GRANDPARENT">Grandparent</option>
                        <option value="GUARDIAN">Legal guardian</option>
                        <option value="OTHER">Other</option>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="guardian_mobile">Parent / guardian mobile <span class="req">*</span></label>
                    <input type="tel" id="guardian_mobile" name="guardian_mobile" maxlength="30"
                           placeholder="+60 12-345 6789" autocomplete="tel">
                </div>

                <div class="enrol-field">
                    <label for="guardian_email">Parent / guardian email</label>
                    <input type="email" id="guardian_email" name="guardian_email" maxlength="100" autocomplete="email">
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
                           placeholder="+60 12-345 6789" autocomplete="tel">
                    <p class="enrol-hint">We’ll WhatsApp you the class confirmation.</p>
                </div>

                <div class="enrol-field">
                    <label for="email">Email address <span class="req">*</span></label>
                    <input type="email" id="email" name="email" maxlength="100" required autocomplete="email">
                </div>

                <div class="enrol-field enrol-field-full">
                    <label for="address1">Address <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="address1" name="address1" maxlength="255"
                           placeholder="Street address" autocomplete="address-line1">
                </div>

                <div class="enrol-field enrol-field-full">
                    <input type="text" id="address2" name="address2" maxlength="255"
                           placeholder="Apartment, unit, building (optional)" autocomplete="address-line2"
                           aria-label="Address line 2">
                </div>

                <div class="enrol-field">
                    <label for="postcode">Postcode</label>
                    <input type="text" id="postcode" name="postcode" maxlength="20"
                           inputmode="numeric" autocomplete="postal-code">
                </div>

                <div class="enrol-field">
                    <label for="city">City / town</label>
                    <input type="text" id="city" name="city" maxlength="100" autocomplete="address-level2">
                </div>

                <div class="enrol-field">
                    <label for="state">State</label>
                    <select id="state" name="state" autocomplete="address-level1">
                        <option value="">Please choose…</option>
                        <?php foreach ($states as $st): ?>
                            <option value="<?php echo e($st); ?>"><?php echo e($st); ?></option>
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
                    <label class="enrol-radio"><input type="radio" name="experience" value="NONE" required> Complete beginner — no Mandarin at all</label>
                    <label class="enrol-radio"><input type="radio" name="experience" value="BASIC"> Knows some words and phrases</label>
                    <label class="enrol-radio"><input type="radio" name="experience" value="INTERMEDIATE"> Can hold a simple conversation</label>
                    <label class="enrol-radio"><input type="radio" name="experience" value="ADVANCED"> Comfortable speaking, wants to improve reading/writing</label>
                </div>
            </div>

            <div class="enrol-grid">
                <div class="enrol-field">
                    <label for="prior_study">Where has the student studied before? <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="prior_study" name="prior_study" maxlength="150"
                           placeholder="School, centre, tutor, self-taught…">
                </div>

                <div class="enrol-field">
                    <label for="hsk_level">HSK level held <span class="enrol-opt">(optional)</span></label>
                    <select id="hsk_level" name="hsk_level">
                        <option value="">None / not sure</option>
                        <?php foreach (['HSK 1', 'HSK 2', 'HSK 3', 'HSK 4', 'HSK 5', 'HSK 6'] as $hsk): ?>
                            <option value="<?php echo e($hsk); ?>"><?php echo e($hsk); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="enrol-field enrol-field-full">
                <label>What’s the main goal? <span class="enrol-hint-inline">Choose any that apply</span></label>
                <div class="enrol-check-grid">
                    <?php
                    $goals = [
                        'SCHOOL'   => 'Support school work',
                        'EXAM'     => 'Sit the HSK exam',
                        'BUSINESS' => 'Work / business use',
                        'TRAVEL'   => 'Travel & daily conversation',
                        'HERITAGE' => 'Family / heritage language',
                        'INTEREST' => 'Personal interest',
                    ];
                    foreach ($goals as $value => $label): ?>
                        <label class="enrol-check">
                            <input type="checkbox" name="goals[]" value="<?php echo e($value); ?>"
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
                        <option value="GOOGLE">Google search</option>
                        <option value="FACEBOOK">Facebook</option>
                        <option value="INSTAGRAM">Instagram</option>
                        <option value="FRIEND">Friend or family</option>
                        <option value="EXISTING_STUDENT">I’m already a student here</option>
                        <option value="WALK_IN">Walked past the centre</option>
                        <option value="OTHER">Other</option>
                    </select>
                </div>

                <div class="enrol-field">
                    <label for="referral_name">Who referred you? <span class="enrol-opt">(optional)</span></label>
                    <input type="text" id="referral_name" name="referral_name" maxlength="100">
                </div>

                <div class="enrol-field enrol-field-full">
                    <label for="notes">Questions, medical or learning needs, scheduling constraints</label>
                    <textarea id="notes" name="notes" rows="4" maxlength="1000"
                              placeholder="Anything that helps us place the student in the right class."></textarea>
                </div>
            </div>
        </fieldset>

        <!-- ───────────────────────── 7. Consent ─────────────────────────── -->
        <fieldset class="enrol-card">
            <legend><span class="enrol-step" data-step-consent>7</span> Consent</legend>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_pdpa" id="consent_pdpa" required
                       data-summary-group="Consent" data-summary-label="Agreed to data use (PDPA)">
                <span>
                    <strong>I agree to EDU Mandarin holding and using these details</strong> to process this
                    enrolment and contact me about classes, in line with the Personal Data Protection Act 2010.
                    <span class="req">*</span>
                </span>
            </label>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_terms" id="consent_terms" required
                       data-summary-group="Consent" data-summary-label="Understands this is a request, not a confirmed place">
                <span>
                    <strong>I understand this is a request to enrol, not a confirmed place.</strong>
                    The centre will confirm availability and fees with me before anything is charged.
                    <span class="req">*</span>
                </span>
            </label>

            <label class="enrol-check enrol-check-block">
                <input type="checkbox" name="consent_media"
                       data-summary-group="Consent" data-summary-label="Happy for class photos to be used">
                <span>
                    I’m happy for photos or videos taken in class to be used in EDU Mandarin’s materials.
                    <span class="enrol-opt">(optional — you can say no and still enrol)</span>
                </span>
            </label>
        </fieldset>

        <div class="enrol-actions">
            <button type="submit" class="pub-btn pub-btn-primary enrol-submit">Review my details</button>
            <a class="pub-btn pub-btn-wa" href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Or WhatsApp us</a>
        </div>
        <p class="enrol-actions-note">
            “Review my details” checks the form and shows you a summary. It doesn’t send anything yet —
            online submission is coming in the next release.
        </p>
    </form>

    <!-- Read-back summary, filled by JS once the form validates -->
    <section class="enrol-summary" id="enrolSummary" hidden aria-live="polite">
        <h2>Here’s what you entered</h2>
        <p class="enrol-summary-lead">
            Nothing has been sent yet. Copy this across to WhatsApp, or keep this page open —
            once online submission goes live, this is exactly what we’ll receive.
        </p>
        <dl class="enrol-summary-list" id="enrolSummaryList"></dl>
        <div class="enrol-actions">
            <a class="pub-btn pub-btn-wa" href="<?php echo e($waUrl); ?>" target="_blank" rel="noopener">Send it to us on WhatsApp</a>
            <button type="button" class="pub-btn pub-btn-ghost" id="enrolEditBtn">Back to the form</button>
        </div>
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
    // makes them 12. Age wins whenever it is known.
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

    form.addEventListener('submit', function (evt) {
        // There is no endpoint yet — phase 2 removes this and posts instead.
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
