<?php
$pageTitle = 'Edit Teacher';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('edit', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_teacher_video_columns($pdo); // DDL — outside any transaction

$videosEnabled = teacher_videos_enabled();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT t.*, u.full_name, u.email
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$teacher = $stmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

$branchStmt = $pdo->query("
    SELECT id, branch_code, branch_name
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name ASC
");
$branches = $branchStmt->fetchAll();

$assignedStmt = $pdo->prepare("
    SELECT branch_id
    FROM teacher_branches
    WHERE teacher_id = :teacher_id
");
$assignedStmt->execute(['teacher_id' => $id]);
$assignedBranchIds = array_column($assignedStmt->fetchAll(), 'branch_id');

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $employeeCode = strtoupper(trim($_POST['employee_code'] ?? ''));
    $biography = trim($_POST['biography'] ?? '');
    $qualifications = trim($_POST['qualifications'] ?? '');
    $yearsOfExperience = (int)($_POST['years_of_experience'] ?? 0);
    $specialization = trim($_POST['specialization'] ?? '');
    $hourlyRate = $_POST['hourly_rate'] !== '' ? $_POST['hourly_rate'] : null;
    $joinDate = $_POST['join_date'] !== '' ? $_POST['join_date'] : null;
    $status = $_POST['status'] ?? 'ACTIVE';
    $isPublic = isset($_POST['is_public']) ? 1 : 0;
    $branchIds = $_POST['branch_ids'] ?? [];

    // Intro video (hybrid: link OR upload). Resolved before the DB write so a
    // failed upload aborts cleanly. Defaults keep the current value unchanged.
    $newVideoUrl       = $teacher['intro_video_url'];
    $newVideoFile      = $teacher['intro_video_file'];
    $videoFileToDelete = null;

    if ($employeeCode === '') {
        $error = 'Employee code is required.';
    } elseif (empty($branchIds)) {
        $error = 'Please assign at least one branch.';
    }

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
                $newVideoFile      = save_teacher_video_upload($_FILES['intro_video_file'], $id);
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

            $stmt = $pdo->prepare("
                UPDATE teachers
                SET
                    employee_code = :employee_code,
                    biography = :biography,
                    qualifications = :qualifications,
                    years_of_experience = :years_of_experience,
                    specialization = :specialization,
                    hourly_rate = :hourly_rate,
                    join_date = :join_date,
                    status = :status,
                    is_public = :is_public,
                    intro_video_url = :intro_video_url,
                    intro_video_file = :intro_video_file
                WHERE id = :id
            ");

            $stmt->execute([
                'employee_code' => $employeeCode,
                'biography' => $biography,
                'qualifications' => $qualifications,
                'years_of_experience' => $yearsOfExperience,
                'specialization' => $specialization,
                'hourly_rate' => $hourlyRate,
                'join_date' => $joinDate,
                'status' => $status,
                'is_public' => $isPublic,
                'intro_video_url' => $newVideoUrl,
                'intro_video_file' => $newVideoFile,
                'id' => $id
            ]);

            $deleteStmt = $pdo->prepare("
                DELETE FROM teacher_branches
                WHERE teacher_id = :teacher_id
            ");
            $deleteStmt->execute(['teacher_id' => $id]);

            $insertStmt = $pdo->prepare("
                INSERT INTO teacher_branches (teacher_id, branch_id)
                VALUES (:teacher_id, :branch_id)
            ");

            foreach ($branchIds as $branchId) {
                $insertStmt->execute([
                    'teacher_id' => $id,
                    'branch_id' => (int)$branchId
                ]);
            }

            $pdo->commit();

            if ($videoFileToDelete && $videoFileToDelete !== $newVideoFile) {
                delete_teacher_video_file($videoFileToDelete);
            }

            audit_log('UPDATE_TEACHER', 'TEACHERS', 'Updated teacher ID ' . $id . ' (' . $teacher['full_name'] . ')');

            redirect('modules/admin/teachers/index.php');
        } catch (PDOException $e) {
            $pdo->rollBack();
            $error = 'Failed to update teacher.';
        }
    }
}

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Edit Teacher</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <?php if ($error): ?>
                <div class="alert-error">
                    <?php echo e($error); ?>
                </div>
            <?php endif; ?>

            <p>
                Teacher Account:
                <strong><?php echo e($teacher['full_name']); ?></strong>
                (<?php echo e($teacher['email']); ?>)
            </p>

            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

                <label>Employee Code *</label>
                <input name="employee_code" value="<?php echo e($teacher['employee_code']); ?>" required
                       class="form-control">

                <label>Branches *</label>
                <div class="checkbox-group">
                    <?php foreach ($branches as $branch): ?>
                        <label class="checkbox-item">
                            <input
                                type="checkbox"
                                name="branch_ids[]"
                                value="<?php echo e($branch['id']); ?>"
                                <?php echo in_array($branch['id'], $assignedBranchIds) ? 'checked' : ''; ?>
                            >
                            <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                        </label>
                    <?php endforeach; ?>
                </div>

                <label>Specialization</label>
                <input name="specialization" value="<?php echo e($teacher['specialization']); ?>"
                       class="form-control">

                <label>Years of Experience</label>
                <input type="number" name="years_of_experience" min="0"
                       value="<?php echo e($teacher['years_of_experience']); ?>"
                       class="form-control">

                <label>Hourly Rate</label>
                <input type="number" step="0.01" name="hourly_rate"
                       value="<?php echo e($teacher['hourly_rate']); ?>"
                       class="form-control">

                <label>Join Date</label>
                <input type="date" name="join_date" value="<?php echo e($teacher['join_date']); ?>"
                       class="form-control">

                <label>Status</label>
                <select name="status" class="form-control">
                    <option value="ACTIVE" <?php echo $teacher['status'] === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                    <option value="INACTIVE" <?php echo $teacher['status'] === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                </select>

                <label class="checkbox-item" style="display:flex;align-items:center;gap:8px;margin-top:12px;">
                    <input type="checkbox" name="is_public" value="1" <?php echo !empty($teacher['is_public']) ? 'checked' : ''; ?>>
                    Show this teacher on the public website
                </label>

                <label>Qualifications</label>
                <textarea name="qualifications" rows="4"
                          class="form-control"><?php echo e($teacher['qualifications']); ?></textarea>

                <label>Biography</label>
                <textarea name="biography" rows="5"
                          class="form-control-lg"><?php echo e($teacher['biography']); ?></textarea>

                <?php if ($videosEnabled): ?>
                <label>Introduction Video</label>
                <p class="muted-text" style="margin:0 0 10px;">
                    Self-introduction video. Paste a YouTube or Vimeo link, or upload a file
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

                <input type="url" name="intro_video_url" class="form-control"
                       placeholder="https://youtu.be/... (YouTube or Vimeo link)"
                       value="<?php echo e($teacher['intro_video_url'] ?? ''); ?>">
                <input type="file" name="intro_video_file" accept="video/mp4,video/webm"
                       class="form-control" style="margin-top:10px;">
                <p class="muted-text" style="margin-top:6px;font-size:13px;">
                    Uploading a file replaces any existing video and clears the link.
                </p>
                <?php endif; ?>

                <button type="submit" class="primary-btn">
                    Update Teacher
                </button>

                <a href="index.php" class="ml-10">Cancel</a>
            </form>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>