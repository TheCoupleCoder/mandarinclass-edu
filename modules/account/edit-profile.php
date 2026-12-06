<?php
$pageTitle = 'Edit Profile';

require_once __DIR__ . '/../../includes/header.php';
require_login();

if (current_user_role() !== ROLE_TEACHER) {
    redirect('modules/account/profile.php');
}

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_teacher_video_columns($pdo); // DDL — outside any transaction

$videosEnabled = teacher_videos_enabled();

$userId = $_SESSION['user_id'] ?? 0;

ensure_user_address_columns($pdo); // city / state address columns

$userStmt = $pdo->prepare("
    SELECT id, full_name, mobile_number, gender, date_of_birth,
           id_number, address1, address2, address3, address4, city, state, postcode, country
    FROM users
    WHERE id = :id
    LIMIT 1
");
$userStmt->execute(['id' => $userId]);
$user = $userStmt->fetch();

if (!$user) {
    render_error_page('User profile not found.', 404);
}

$teacherStmt = $pdo->prepare("
    SELECT id, specialization, years_of_experience, qualifications, biography, is_public,
           intro_video_url, intro_video_file
    FROM teachers
    WHERE user_id = :user_id
    LIMIT 1
");
$teacherStmt->execute(['user_id' => $userId]);
$teacher = $teacherStmt->fetch();

if (!$teacher) {
    redirect('modules/account/profile.php');
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fullName          = trim($_POST['full_name']          ?? '');
    $mobileNumber      = trim($_POST['mobile_number']      ?? '');
    $gender            = $_POST['gender']                  ?? '';
    $dateOfBirth       = $_POST['date_of_birth'] !== ''    ? $_POST['date_of_birth'] : null;
    $idNumber          = trim($_POST['id_number']          ?? '');
    $address1          = trim($_POST['address1']           ?? '');
    $address2          = trim($_POST['address2']           ?? '');
    $address3          = trim($_POST['address3']           ?? '');
    $address4          = trim($_POST['address4']           ?? '');
    $city              = trim($_POST['city']               ?? '');
    $state             = trim($_POST['state']              ?? '');
    $postcode          = trim($_POST['postcode']           ?? '');
    $country           = trim($_POST['country']            ?? '');
    $specialization    = trim($_POST['specialization']     ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $qualifications    = trim($_POST['qualifications']     ?? '');
    $biography         = trim($_POST['biography']         ?? '');
    $is_public         = isset($_POST['is_public']) ? 1 : 0;

    if ($fullName === '') {
        $error = 'Full name is required.';
    } elseif (!in_array($gender, ['', 'MALE', 'FEMALE', 'OTHER'], true)) {
        $error = 'Invalid gender selection.';
    }

    // Intro video (hybrid: link OR upload). Resolved before the DB write so a
    // failed upload aborts cleanly. Defaults keep the current value unchanged.
    $newVideoUrl       = $teacher['intro_video_url'];
    $newVideoFile      = $teacher['intro_video_file'];
    $videoFileToDelete = null;

    if ($error === '' && $videosEnabled) {
        $submittedUrl = trim($_POST['intro_video_url'] ?? '');
        $hasUpload    = isset($_FILES['intro_video_file'])
            && (($_FILES['intro_video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

        if (isset($_POST['remove_video'])) {
            $videoFileToDelete = $teacher['intro_video_file'];
            $newVideoUrl  = null;
            $newVideoFile = null;
        } elseif ($hasUpload) {
            try {
                $newVideoFile      = save_teacher_video_upload($_FILES['intro_video_file'], (int)$teacher['id']);
                $newVideoUrl       = null;
                $videoFileToDelete = $teacher['intro_video_file']; // replaced by the new upload
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        } elseif ($submittedUrl !== '') {
            if (!teacher_video_url_is_valid($submittedUrl)) {
                $error = 'Enter a valid YouTube or Vimeo link, or upload a file instead.';
            } else {
                $newVideoUrl       = $submittedUrl;
                $newVideoFile      = null;
                $videoFileToDelete = $teacher['intro_video_file']; // switched from upload to a link
            }
        }
    }

    if ($error === '') {
        try {
            $pdo->beginTransaction();

            $pdo->prepare("
                UPDATE users
                SET full_name      = :full_name,
                    mobile_number  = :mobile_number,
                    gender         = :gender,
                    date_of_birth  = :date_of_birth,
                    id_number      = :id_number,
                    address1       = :address1,
                    address2       = :address2,
                    address3       = :address3,
                    address4       = :address4,
                    city           = :city,
                    state          = :state,
                    postcode       = :postcode,
                    country        = :country
                WHERE id = :id
            ")->execute([
                'full_name'      => $fullName,
                'mobile_number'  => $mobileNumber,
                'gender'         => $gender ?: null,
                'date_of_birth'  => $dateOfBirth,
                'id_number'      => $idNumber,
                'address1'       => $address1,
                'address2'       => $address2,
                'address3'       => $address3,
                'address4'       => $address4,
                'city'           => $city,
                'state'          => $state,
                'postcode'       => $postcode,
                'country'        => $country,
                'id'             => $userId,
            ]);

            $pdo->prepare("
                UPDATE teachers
                SET specialization     = :specialization,
                    years_of_experience = :years_of_experience,
                    qualifications     = :qualifications,
                    biography          = :biography,
                    is_public          = :is_public,
                    intro_video_url    = :intro_video_url,
                    intro_video_file   = :intro_video_file
                WHERE user_id = :user_id
            ")->execute([
                'specialization'     => $specialization,
                'years_of_experience' => $yearsOfExperience,
                'qualifications'     => $qualifications,
                'biography'          => $biography,
                'is_public'          => $is_public,
                'intro_video_url'    => $newVideoUrl,
                'intro_video_file'   => $newVideoFile,
                'user_id'            => $userId,
            ]);

            $pdo->commit();

            if ($videoFileToDelete && $videoFileToDelete !== $newVideoFile) {
                delete_teacher_video_file($videoFileToDelete);
            }

            $_SESSION['full_name'] = $fullName;

            audit_log('EDIT_PROFILE', 'ACCOUNT', 'Teacher updated own profile.');

            $success = 'Profile updated successfully.';

            // Refresh data
            $userStmt->execute(['id' => $userId]);
            $user = $userStmt->fetch();

            $teacherStmt->execute(['user_id' => $userId]);
            $teacher = $teacherStmt->fetch();

        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update profile. Please try again.';
        }
    }
}

// Preview data for the "how the website shows you" panel.
$brStmt = $pdo->prepare("SELECT GROUP_CONCAT(b.branch_name ORDER BY b.branch_name SEPARATOR ', ')
    FROM teacher_branches tb JOIN branches b ON b.id = tb.branch_id AND b.status = 'ACTIVE' WHERE tb.teacher_id = :t");
$brStmt->execute(['t' => $teacher['id']]);
$teacherBranches = (string)$brStmt->fetchColumn();
$avatarHtml = render_avatar(get_user_avatar($pdo, (int)$userId), $user['full_name'], 'avatar-lg');
$currentVideo = $videosEnabled ? render_teacher_video($teacher['intro_video_url'] ?? null, $teacher['intro_video_file'] ?? null) : '';
$videoLabel = !empty($teacher['intro_video_file']) ? 'Uploaded file' : (!empty($teacher['intro_video_url']) ? $teacher['intro_video_url'] : '');
$pub = '<span class="rd-tag-public">Public</span>';

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div><a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="rd-back">← My profile</a><h1>Edit profile</h1></div>
    </div>

    <div class="page-content">
        <?php if ($error): ?><div class="alert-error"><?php echo e($error); ?></div><?php endif; ?>
        <?php if ($success): ?><div class="alert-success"><?php echo e($success); ?> <a href="<?php echo BASE_URL; ?>/modules/account/profile.php">Back to my profile</a></div><?php endif; ?>

        <form method="post" enctype="multipart/form-data" id="profileForm">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

            <div class="rd-row rd-between" style="margin-bottom:18px;">
                <div class="rd-muted">Fields tagged <?php echo $pub; ?> show on the website's Our Teachers page.</div>
                <div class="rd-row">
                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="rd-btn rd-btn-dark">Cancel</a>
                    <button type="submit" class="rd-btn rd-btn-primary">Save changes</button>
                </div>
            </div>

            <div class="rd-master">
                <div class="rd-master-detail rd-stack">

                    <section class="rd-card" aria-labelledby="tpT">
                        <h2 class="rd-h2" id="tpT">Teacher profile</h2>
                        <div class="rd-sub">These details are visible to students and admins.</div>
                        <div class="rd-grid" style="margin-top:16px;">
                            <label class="rd-check rd-full" style="background:var(--input-bg);border-radius:12px;padding:14px;align-items:flex-start;font-weight:600;">
                                <input type="checkbox" name="is_public" value="1" id="pubToggle" <?php echo !empty($teacher['is_public']) ? 'checked' : ''; ?>>
                                <span>Show me on the public website<br><span class="rd-hint" style="font-weight:500;">Turn off to hide your profile and video from the Our Teachers page.</span></span>
                            </label>
                            <div class="rd-field"><label for="spec">Specialisation <?php echo $pub; ?></label>
                                <input id="spec" name="specialization" class="rd-input" placeholder="e.g. IGCSE Mandarin, Adult Mandarin" value="<?php echo e($teacher['specialization']); ?>"></div>
                            <div class="rd-field"><label for="yrs">Years of experience <?php echo $pub; ?></label>
                                <input id="yrs" type="number" name="years_of_experience" min="0" class="rd-input" value="<?php echo e($teacher['years_of_experience']); ?>"></div>
                            <div class="rd-field rd-full"><label for="qual">Qualifications <?php echo $pub; ?></label>
                                <textarea id="qual" name="qualifications" rows="3" class="rd-input"><?php echo e($teacher['qualifications']); ?></textarea></div>
                            <div class="rd-field rd-full"><label for="bio">Biography <?php echo $pub; ?></label>
                                <textarea id="bio" name="biography" rows="5" class="rd-input"><?php echo e($teacher['biography']); ?></textarea></div>
                        </div>
                    </section>

                    <?php if ($videosEnabled): ?>
                    <section class="rd-card" aria-labelledby="ivT">
                        <h2 class="rd-h2" id="ivT">Introduction video <span class="rd-tag-public" style="font-family:'Inter',Arial,sans-serif;">Public</span></h2>
                        <div class="rd-sub">A short self-introduction. Paste a YouTube or Vimeo link, or upload a video file (MP4 / WebM, up to 50 MB).</div>

                        <?php if ($currentVideo !== ''): ?>
                            <div class="rd-panel" style="margin-top:16px;align-items:center;">
                                <div style="width:240px;max-width:100%;flex:none;"><?php echo $currentVideo; ?></div>
                                <div class="rd-grow">
                                    <div style="font-weight:600;color:var(--text-main);">Current video</div>
                                    <div class="rd-muted" style="overflow-wrap:anywhere;"><?php echo e($videoLabel); ?></div>
                                    <label class="rd-check"><input type="checkbox" name="remove_video" value="1"> Remove current video</label>
                                </div>
                            </div>
                        <?php endif; ?>

                        <div class="rd-stack" style="gap:12px;margin-top:16px;">
                            <div class="rd-label"><?php echo $currentVideo !== '' ? 'Replace with a new video' : 'Add a video'; ?></div>
                            <div class="rd-seg" role="group" aria-label="Video source">
                                <button type="button" class="js-vmode" data-mode="link" aria-pressed="true">Paste a link</button>
                                <button type="button" class="js-vmode" data-mode="file" aria-pressed="false">Upload a file</button>
                            </div>
                            <div class="rd-field js-vpanel" data-mode="link">
                                <label for="vurl">YouTube or Vimeo link</label>
                                <input id="vurl" type="url" name="intro_video_url" class="rd-input" placeholder="https://youtu.be/..." value="<?php echo e($teacher['intro_video_url'] ?? ''); ?>">
                                <span class="rd-hint js-vmsg">Best for longer videos. Unlisted YouTube videos work too.</span>
                            </div>
                            <div class="rd-field js-vpanel" data-mode="file" hidden>
                                <label for="vfile">Video file</label>
                                <input id="vfile" type="file" name="intro_video_file" accept="video/mp4,video/webm" class="rd-input" style="padding:8px;">
                                <span class="rd-hint">MP4 or WebM, up to 50 MB. Uploading a file replaces the current video and clears the link.</span>
                            </div>
                        </div>
                    </section>
                    <?php endif; ?>

                    <section class="rd-card" aria-labelledby="piT">
                        <h2 class="rd-h2" id="piT">Personal information</h2>
                        <div class="rd-sub">Only you and the office can see these, except your name.</div>
                        <div class="rd-grid" style="margin-top:16px;">
                            <div class="rd-field"><label for="fn">Full name <span class="rd-req">*</span> <?php echo $pub; ?></label><input id="fn" name="full_name" required class="rd-input" value="<?php echo e($user['full_name']); ?>"></div>
                            <div class="rd-field"><label for="mob">Mobile number</label><input id="mob" name="mobile_number" class="rd-input" value="<?php echo e($user['mobile_number']); ?>"></div>
                            <div class="rd-field"><label for="gen">Gender</label>
                                <select id="gen" name="gender" class="rd-input"><option value="">— Select —</option>
                                    <?php foreach (['MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other'] as $val => $label): ?>
                                        <option value="<?php echo $val; ?>" <?php echo ($user['gender'] === $val) ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                    <?php endforeach; ?>
                                </select></div>
                            <div class="rd-field"><label for="dob">Date of birth</label><input id="dob" type="date" name="date_of_birth" class="rd-input" value="<?php echo e($user['date_of_birth']); ?>"></div>
                            <div class="rd-field"><label for="idn">ID number</label><input id="idn" name="id_number" class="rd-input" value="<?php echo e($user['id_number']); ?>"></div>
                        </div>
                    </section>

                    <section class="rd-card" aria-labelledby="adT">
                        <h2 class="rd-h2" id="adT">Address</h2>
                        <div class="rd-grid" style="margin-top:16px;">
                            <?php for ($n = 1; $n <= 4; $n++): ?>
                                <div class="rd-field rd-full"><label for="a<?php echo $n; ?>">Address line <?php echo $n; ?></label><input id="a<?php echo $n; ?>" name="address<?php echo $n; ?>" class="rd-input" value="<?php echo e($user['address' . $n]); ?>"></div>
                            <?php endfor; ?>
                            <div class="rd-field"><label for="cty">City</label><input id="cty" name="city" class="rd-input" value="<?php echo e($user['city'] ?? ''); ?>"></div>
                            <div class="rd-field"><label for="stt">State</label><input id="stt" name="state" class="rd-input" value="<?php echo e($user['state'] ?? ''); ?>"></div>
                            <div class="rd-field"><label for="pc">Postcode</label><input id="pc" name="postcode" class="rd-input" value="<?php echo e($user['postcode']); ?>"></div>
                            <div class="rd-field"><label for="ctr">Country</label><input id="ctr" name="country" class="rd-input" value="<?php echo e($user['country']); ?>"></div>
                        </div>
                    </section>

                    <div class="rd-row" style="justify-content:flex-end;">
                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="rd-btn rd-btn-dark">Cancel</a>
                        <button type="submit" class="rd-btn rd-btn-primary">Save changes</button>
                    </div>
                </div>

                <aside class="rd-stack" style="flex:1 1 300px;min-width:0;gap:10px;">
                    <div class="rd-label" style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);">Preview — how the website shows you</div>
                    <div class="rd-card js-preview" style="background:#fff;display:flex;flex-direction:column;gap:12px;">
                        <div class="rd-row" style="flex-wrap:nowrap;align-items:center;gap:14px;">
                            <?php echo $avatarHtml; ?>
                            <div style="min-width:0;">
                                <div class="js-p-name" style="font-family:'Playfair Display',serif;font-size:20px;font-weight:700;color:var(--text-main);"><?php echo e($user['full_name']); ?></div>
                                <div class="js-p-spec" style="color:var(--primary);font-weight:600;font-size:14px;"><?php echo e($teacher['specialization']); ?></div>
                                <div class="rd-muted rd-small"><span class="js-p-yrs"><?php echo (int)$teacher['years_of_experience']; ?></span> years of experience<?php echo $teacherBranches !== '' ? ' · ' . e($teacherBranches) : ''; ?></div>
                            </div>
                        </div>
                        <div class="rd-video js-p-video" <?php echo $currentVideo === '' ? 'hidden' : ''; ?>>Intro video</div>
                        <div class="js-p-bio" style="font-size:13px;line-height:1.5;white-space:pre-line;"><?php echo e($teacher['biography']); ?></div>
                    </div>
                    <div class="rd-notice js-p-hidden" <?php echo !empty($teacher['is_public']) ? 'hidden' : ''; ?>>Hidden: you won't appear on the website until "Show me on the public website" is on.</div>
                </aside>
            </div>
        </form>
    </div>

<script>
(function () {
    function $(s) { return document.querySelector(s); }
    function bind(input, target, fallback) {
        var i = $(input), t = $(target);
        if (!i || !t) { return; }
        i.addEventListener('input', function () { t.textContent = i.value || fallback || ''; });
    }
    bind('#fn', '.js-p-name'); bind('#spec', '.js-p-spec'); bind('#yrs', '.js-p-yrs', '0'); bind('#bio', '.js-p-bio');
    var pub = $('#pubToggle');
    function paintPub() { $('.js-p-hidden').hidden = pub.checked; $('.js-preview').style.opacity = pub.checked ? '' : '.45'; }
    pub.addEventListener('change', paintPub); paintPub();

    document.querySelectorAll('.js-vmode').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.js-vmode').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
            document.querySelectorAll('.js-vpanel').forEach(function (p) { p.hidden = p.getAttribute('data-mode') !== b.getAttribute('data-mode'); });
        });
    });
    // Same patterns as teacher_video_embed_src() on the server.
    var url = $('#vurl'), msg = $('.js-vmsg');
    function kind(u) {
        if (/(youtube\.com\/(watch\?(.*&)?v=|embed\/|shorts\/)|youtu\.be\/)[A-Za-z0-9_-]{11}/.test(u)) { return 'YouTube'; }
        if (/vimeo\.com\/(video\/)?\d+/.test(u)) { return 'Vimeo'; }
        return null;
    }
    if (url) {
        url.addEventListener('input', function () {
            var v = url.value.trim(), k = kind(v);
            if (!v) { msg.textContent = 'Best for longer videos. Unlisted YouTube videos work too.'; msg.style.color = ''; }
            else if (k) { msg.textContent = '✓ ' + k + ' link recognised. It replaces the current video when you save.'; msg.style.color = 'var(--rd-ok-fg)'; $('.js-p-video').hidden = false; }
            else { msg.textContent = 'This link won’t play. Use a YouTube (youtube.com or youtu.be) or Vimeo link.'; msg.style.color = 'var(--danger-dark)'; }
        });
    }
    var file = $('#vfile');
    if (file) { file.addEventListener('change', function () { if (file.files.length) { $('.js-p-video').hidden = false; } }); }
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
