<?php

require_once __DIR__ . '/../../includes/auth.php';
require_login();

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$userId = (int)($_SESSION['user_id'] ?? 0);
$error  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();

    // Remove photo: drop the row and the file, back to the initials avatar.
    if (($_POST['action'] ?? '') === 'remove') {
        ensure_avatar_table($pdo);
        $oldFile = get_user_avatar($pdo, $userId);
        if ($oldFile) {
            $pdo->prepare("DELETE FROM user_avatars WHERE user_id = :uid")->execute(['uid' => $userId]);
            $oldPath = avatar_fs_dir() . '/' . basename($oldFile);
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
            audit_log('REMOVE_AVATAR', 'ACCOUNT', 'User removed their profile picture.');
            flash_set('success', 'Profile picture removed.');
        }
        redirect('modules/account/profile.php');
    }

    $dataUrl = $_POST['cropped_image'] ?? '';

    if (!preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl)) {
        $error = 'Invalid image data. Please choose and crop a photo first.';
    } else {
        $base64 = substr($dataUrl, strpos($dataUrl, ',') + 1);
        $binary = base64_decode($base64, true);

        if ($binary === false) {
            $error = 'Could not read the image data.';
        } elseif (strlen($binary) > 6 * 1024 * 1024) {
            $error = 'The image is too large. Please use a smaller photo.';
        } elseif (!function_exists('imagecreatefromstring')) {
            $error = 'Image processing is unavailable on the server (GD extension missing).';
        } else {
            $src = @imagecreatefromstring($binary);

            if (!$src) {
                $error = 'The file is not a valid image.';
            } else {
                $w = imagesx($src);
                $h = imagesy($src);

                if ($w < 1 || $h < 1 || $w > 6000 || $h > 6000) {
                    imagedestroy($src);
                    $error = 'Image dimensions are not supported.';
                } else {
                    $size  = 400;
                    $dst   = imagecreatetruecolor($size, $size);
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefill($dst, 0, 0, $white);
                    imagecopyresampled($dst, $src, 0, 0, 0, 0, $size, $size, $w, $h);
                    imagedestroy($src);

                    $dir = avatar_fs_dir();
                    if (!is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                    }

                    if (!is_dir($dir) || !is_writable($dir)) {
                        imagedestroy($dst);
                        $error = 'The server cannot save the image. The uploads folder is not writable.';
                    } else {
                        $filename = 'avatar_' . bin2hex(random_bytes(16)) . '.jpg';
                        $path     = $dir . '/' . $filename;

                        if (!imagejpeg($dst, $path, 88)) {
                            imagedestroy($dst);
                            $error = 'Failed to save the image. Please try again.';
                        } else {
                            imagedestroy($dst);

                            ensure_avatar_table($pdo);
                            $oldFile = get_user_avatar($pdo, $userId);

                            $pdo->prepare("
                                INSERT INTO user_avatars (user_id, filename)
                                VALUES (:uid, :fn)
                                ON DUPLICATE KEY UPDATE filename = VALUES(filename)
                            ")->execute(['uid' => $userId, 'fn' => $filename]);

                            if ($oldFile && $oldFile !== $filename) {
                                $oldPath = $dir . '/' . basename($oldFile);
                                if (is_file($oldPath)) {
                                    @unlink($oldPath);
                                }
                            }

                            audit_log('UPLOAD_AVATAR', 'ACCOUNT', 'User updated their profile picture.');

                            flash_set('success', 'Profile picture updated successfully.');
                            redirect('modules/account/profile.php');
                        }
                    }
                }
            }
        }
    }
}

$currentAvatar = get_user_avatar($pdo, $userId);

$pageTitle = 'Profile Picture';
require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.css">

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'My Profile', 'href' => BASE_URL . '/modules/account/profile.php'],
                ['label' => 'Profile Picture'],
            ];
            require __DIR__ . '/../../includes/partials/breadcrumb.php';
            ?>
            <h1>Profile Picture</h1>
        </div>
    </div>

    <div class="page-content">

        <?php if ($error): ?>
            <div class="alert-error"><?php echo e($error); ?></div>
        <?php endif; ?>

        <div class="content-card" style="max-width:640px;">
            <h2>Update Your Photo</h2>
            <p class="muted-text" style="margin-bottom:22px;">
                Choose a photo, then drag and zoom to frame it inside the square.
            </p>

            <div class="profile-identity" style="margin-bottom:24px;">
                <?php echo render_avatar($currentAvatar, $_SESSION['full_name'] ?? '', 'avatar-lg'); ?>
                <div>
                    <div class="detail-label">Current Photo</div>
                    <div class="detail-value">
                        <?php echo $currentAvatar ? 'You have a profile picture set.' : 'No photo uploaded yet.'; ?>
                    </div>
                </div>
            </div>

            <form method="post" id="avatarForm">
                <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                <input type="hidden" name="cropped_image" id="croppedInput">

                <label class="upload-dropzone" id="dropzone" for="fileInput">
                    <strong>Click to choose a photo</strong><br>
                    <span style="font-size:13px;">JPG, PNG or WebP</span>
                </label>
                <input type="file" id="fileInput" accept="image/*" style="display:none;">

                <div class="cropper-stage" id="cropperStage" style="display:none;">
                    <img id="cropImage" alt="">
                </div>

                <div id="cropControls" style="display:none;gap:8px;margin-bottom:18px;flex-wrap:wrap;">
                    <button type="button" class="btn-dark" id="rotateLeft">⟲ Rotate Left</button>
                    <button type="button" class="btn-dark" id="rotateRight">⟳ Rotate Right</button>
                    <button type="button" class="btn-dark" id="zoomIn">+ Zoom In</button>
                    <button type="button" class="btn-dark" id="zoomOut">− Zoom Out</button>
                    <button type="button" class="btn-dark" id="resetCrop">Reset</button>
                </div>

                <div style="display:flex;gap:10px;margin-top:8px;flex-wrap:wrap;">
                    <button type="submit" class="primary-btn" id="saveBtn" disabled>Save Photo</button>
                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php" class="btn-dark">Cancel</a>
                    <?php if ($currentAvatar): ?>
                        <button type="submit" form="removeAvatarForm" class="btn-dark">Remove Photo</button>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($currentAvatar): ?>
                <form method="post" id="removeAvatarForm" onsubmit="return confirm('Remove your profile picture? Your initials will show instead.');">
                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                    <input type="hidden" name="action" value="remove">
                </form>
            <?php endif; ?>
        </div>
    </div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.6.1/cropper.min.js"></script>
<script>
(function () {
    var cropper      = null;
    var fileInput    = document.getElementById('fileInput');
    var image        = document.getElementById('cropImage');
    var stage        = document.getElementById('cropperStage');
    var controls     = document.getElementById('cropControls');
    var dropzone     = document.getElementById('dropzone');
    var saveBtn      = document.getElementById('saveBtn');
    var croppedInput = document.getElementById('croppedInput');
    var form         = document.getElementById('avatarForm');

    fileInput.addEventListener('change', function (e) {
        var file = e.target.files[0];
        if (!file) return;

        if (!file.type.match(/^image\//)) {
            alert('Please choose an image file.');
            return;
        }
        if (file.size > 8 * 1024 * 1024) {
            alert('Please choose an image smaller than 8 MB.');
            return;
        }

        var reader = new FileReader();
        reader.onload = function (ev) {
            image.src = ev.target.result;
            stage.style.display = 'block';
            controls.style.display = 'flex';
            dropzone.style.display = 'none';

            if (cropper) cropper.destroy();
            cropper = new Cropper(image, {
                aspectRatio: 1,
                viewMode: 1,
                autoCropArea: 1,
                dragMode: 'move',
                background: false
            });
            saveBtn.disabled = false;
        };
        reader.readAsDataURL(file);
    });

    document.getElementById('rotateLeft').addEventListener('click',  function () { cropper && cropper.rotate(-90); });
    document.getElementById('rotateRight').addEventListener('click', function () { cropper && cropper.rotate(90); });
    document.getElementById('zoomIn').addEventListener('click',      function () { cropper && cropper.zoom(0.1); });
    document.getElementById('zoomOut').addEventListener('click',     function () { cropper && cropper.zoom(-0.1); });
    document.getElementById('resetCrop').addEventListener('click',   function () { cropper && cropper.reset(); });

    form.addEventListener('submit', function (e) {
        if (!cropper) {
            e.preventDefault();
            alert('Please choose a photo first.');
            return;
        }
        var canvas = cropper.getCroppedCanvas({
            width: 400,
            height: 400,
            imageSmoothingEnabled: true,
            imageSmoothingQuality: 'high'
        });
        croppedInput.value = canvas.toDataURL('image/jpeg', 0.9);
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
