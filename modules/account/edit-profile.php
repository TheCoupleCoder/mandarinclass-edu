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

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Profile</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Teacher'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert-success"><?php echo e($success); ?></div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

            <!-- Personal Information -->
            <div class="content-card">
                <div class="page-title-row">
                    <div>
                        <h2>Personal Information</h2>
                        <p class="muted-text">Update your personal details below.</p>
                    </div>
                    <div style="display:flex;gap:10px;">
                        <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="btn-dark">
                            Cancel
                        </a>
                        <button type="submit" class="primary-btn">Save Changes</button>
                    </div>
                </div>

                <div class="detail-grid">
                    <div class="detail-item">
                        <label>Full Name *</label>
                        <input name="full_name" required class="form-control"
                               value="<?php echo e($user['full_name']); ?>">
                    </div>

                    <div class="detail-item">
                        <label>Mobile Number</label>
                        <input name="mobile_number" class="form-control"
                               value="<?php echo e($user['mobile_number']); ?>">
                    </div>

                    <div class="detail-item">
                        <label>Gender</label>
                        <select name="gender" class="form-control">
                            <option value="">— Select —</option>
                            <?php foreach (['MALE' => 'Male', 'FEMALE' => 'Female', 'OTHER' => 'Other'] as $val => $label): ?>
                                <option value="<?php echo $val; ?>" <?php echo ($user['gender'] === $val) ? 'selected' : ''; ?>>
                                    <?php echo $label; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="detail-item">
                        <label>Date of Birth</label>
                        <input type="date" name="date_of_birth" class="form-control"
                               value="<?php echo e($user['date_of_birth']); ?>">
                    </div>

                    <div class="detail-item">
                        <label>ID Number</label>
                        <input name="id_number" class="form-control"
                               value="<?php echo e($user['id_number']); ?>">
                    </div>
                </div>
            </div>

            <!-- Address -->
            <div class="content-card">
                <h2>Address</h2>

                <div class="detail-grid">
                    <div class="detail-item full-width">
                        <label>Address Line 1</label>
                        <input name="address1" class="form-control"
                               value="<?php echo e($user['address1']); ?>">
                    </div>
                    <div class="detail-item full-width">
                        <label>Address Line 2</label>
                        <input name="address2" class="form-control"
                               value="<?php echo e($user['address2']); ?>">
                    </div>
                    <div class="detail-item full-width">
                        <label>Address Line 3</label>
                        <input name="address3" class="form-control"
                               value="<?php echo e($user['address3']); ?>">
                    </div>
                    <div class="detail-item full-width">
                        <label>Address Line 4</label>
                        <input name="address4" class="form-control"
                               value="<?php echo e($user['address4']); ?>">
                    </div>
                    <div class="detail-item">
                        <label>City</label>
                        <input name="city" class="form-control"
                               value="<?php echo e($user['city'] ?? ''); ?>">
                    </div>
                    <div class="detail-item">
                        <label>State</label>
                        <input name="state" class="form-control"
                               value="<?php echo e($user['state'] ?? ''); ?>">
                    </div>
                    <div class="detail-item">
                        <label>Postcode</label>
                        <input name="postcode" class="form-control"
                               value="<?php echo e($user['postcode']); ?>">
                    </div>
                    <div class="detail-item">
                        <label>Country</label>
                        <input name="country" class="form-control"
                               value="<?php echo e($user['country']); ?>">
                    </div>
                </div>
            </div>

            <!-- Teacher Profile -->
            <div class="content-card">
                <h2>Teacher Profile</h2>
                <p class="muted-text" style="margin-bottom:20px;">
                    These details are visible to students and admins.
                </p>

                <div class="detail-grid">
                    <div class="detail-item">
                        <label>Specialization</label>
                        <input name="specialization" class="form-control"
                               placeholder="e.g. IGCSE Mandarin, Adult Mandarin"
                               value="<?php echo e($teacher['specialization']); ?>">
                    </div>

                    <div class="detail-item">
                        <label>Years of Experience</label>
                        <input type="number" name="years_of_experience" min="0" class="form-control"
                               value="<?php echo e($teacher['years_of_experience']); ?>">
                    </div>

                    <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;">
                        <input type="checkbox" name="is_public" value="1" <?php echo !empty($teacher['is_public']) ? 'checked' : ''; ?>>
                        Show this teacher on the public website
                    </label>

                    <div class="detail-item full-width">
                        <label>Qualifications</label>
                        <textarea name="qualifications" rows="4" class="form-control"><?php echo e($teacher['qualifications']); ?></textarea>
                    </div>

                    <div class="detail-item full-width">
                        <label>Biography</label>
                        <textarea name="biography" rows="5" class="form-control"><?php echo e($teacher['biography']); ?></textarea>
                    </div>

                    <?php if ($videosEnabled): ?>
                    <div class="detail-item full-width">
                        <label>Introduction Video</label>
                        <p class="muted-text" style="margin:0 0 10px;">
                            A short self-introduction. Paste a YouTube or Vimeo link, or upload a video file
                            (MP4 / WebM, max 50&nbsp;MB). For longer videos, use a link.
                        </p>

                        <?php $currentVideo = render_teacher_video($teacher['intro_video_url'] ?? null, $teacher['intro_video_file'] ?? null); ?>
                        <?php if ($currentVideo !== ''): ?>
                            <div style="max-width:480px;margin-bottom:12px;"><?php echo $currentVideo; ?></div>
                            <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;margin-bottom:14px;">
                                <input type="checkbox" name="remove_video" value="1">
                                Remove current video
                            </label>
                        <?php endif; ?>

                        <label>Video link (YouTube or Vimeo)</label>
                        <input type="url" name="intro_video_url" class="form-control"
                               placeholder="https://youtu.be/..."
                               value="<?php echo e($teacher['intro_video_url'] ?? ''); ?>">

                        <label style="margin-top:12px;">…or upload a file</label>
                        <input type="file" name="intro_video_file" accept="video/mp4,video/webm" class="form-control">
                        <p class="muted-text" style="margin-top:6px;font-size:13px;">
                            Uploading a file replaces any existing video and clears the link.
                        </p>
                    </div>
                    <?php endif; ?>
                </div>

                <div style="margin-top:24px;display:flex;gap:10px;">
                    <button type="submit" class="primary-btn">Save Changes</button>
                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="btn-dark">Cancel</a>
                </div>
            </div>

        </form>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
