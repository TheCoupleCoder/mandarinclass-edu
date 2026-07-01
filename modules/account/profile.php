<?php
// Set page title BEFORE header.php outputs <title> — determined from GET params.
// Line 175 later refines $pageTitle using the actual DB role for the <h1> heading.
if (isset($_GET['teacher_id']) && (int)$_GET['teacher_id'] > 0) {
    $pageTitle = 'View Teacher';
} elseif (isset($_GET['student_id']) && (int)$_GET['student_id'] > 0) {
    $pageTitle = 'View Student';
} elseif (isset($_GET['user_id']) && (int)$_GET['user_id'] > 0) {
    $pageTitle = 'View User';
} else {
    $pageTitle = 'My Profile';
}

require_once __DIR__ . '/../../includes/header.php';
require_login();

require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentRole   = current_user_role();
$isAdmin       = in_array($currentRole, [ROLE_SUPER_ADMIN, ROLE_ADMIN], true);

/* -------------------------------------------------------------------------
   Resolve whose profile we're viewing.
   No params  => your own profile (any role).
   ?teacher_id / ?student_id => admin/super-admin viewing someone else.
------------------------------------------------------------------------- */
$viewTeacherId = isset($_GET['teacher_id']) ? (int)$_GET['teacher_id'] : 0;
$viewStudentId = isset($_GET['student_id']) ? (int)$_GET['student_id'] : 0;
$viewUserId    = isset($_GET['user_id'])    ? (int)$_GET['user_id']    : 0;

$isSelf       = true;
$targetUserId = $currentUserId;
$backLink     = null;
$editLink     = null;
$editLabel    = '';

if ($viewTeacherId > 0 || $viewStudentId > 0 || $viewUserId > 0) {
    if (!$isAdmin) {
        redirect('modules/account/profile.php'); // only staff may view others
    }

    if ($viewTeacherId > 0) {
        $r = $pdo->prepare("SELECT user_id FROM teachers WHERE id = :id LIMIT 1");
        $r->execute(['id' => $viewTeacherId]);
        $owner = $r->fetchColumn();
        if (!$owner) {
            redirect('modules/admin/teachers/index.php');
        }
        $targetUserId = (int)$owner;
        $backLink  = BASE_URL . '/modules/admin/teachers/index.php';
        $editLink  = BASE_URL . '/modules/admin/teachers/edit.php?id=' . $viewTeacherId;
        $editLabel = 'Edit Teacher';
    } elseif ($viewStudentId > 0) {
        $r = $pdo->prepare("SELECT user_id FROM students WHERE id = :id LIMIT 1");
        $r->execute(['id' => $viewStudentId]);
        $owner = $r->fetchColumn();
        if (!$owner) {
            redirect('modules/admin/students/index.php');
        }
        $targetUserId = (int)$owner;
        $backLink  = BASE_URL . '/modules/admin/students/index.php';
        $editLink  = BASE_URL . '/modules/admin/students/edit.php?id=' . $viewStudentId;
        $editLabel = 'Edit Student';
    } else {
        // Viewing by user id (e.g. from the Users list).
        $targetUserId = $viewUserId;
        $backLink  = BASE_URL . '/modules/admin/users/index.php';
        $editLink  = BASE_URL . '/modules/admin/users/edit.php?id=' . $viewUserId;
        $editLabel = 'Edit User';
    }

    // Viewing your own record falls back to the normal self view.
    $isSelf = ($targetUserId === $currentUserId);
}

ensure_user_address_columns($pdo); // city / state address columns

$userStmt = $pdo->prepare("
    SELECT id, username, full_name, email, role, country,
           address1, address2, address3, address4, city, state, postcode,
           id_number, gender, mobile_number, date_of_birth,
           status, last_login, created_at, updated_at
    FROM users
    WHERE id = :id
    LIMIT 1
");
$userStmt->execute(['id' => $targetUserId]);
$user = $userStmt->fetch();

if (!$user) {
    redirect($isSelf ? 'index.php' : 'modules/admin/dashboard.php');
}

$role = $user['role'];

$teacherProfile    = null;
$studentProfile    = null;
$sessionsByDay     = array_fill_keys($days, []);
$scheduleCount     = 0;
$enrollmentHistory = [];

/* ---------------- Teacher data ---------------- */
if ($role === ROLE_TEACHER) {
    if (teacher_videos_enabled()) {
        ensure_teacher_video_columns($pdo); // DDL — so intro_video_* are present in t.*
    }
    $tStmt = $pdo->prepare("
        SELECT t.*, GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches
        FROM teachers t
        LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
        LEFT JOIN branches b ON tb.branch_id = b.id
        WHERE t.user_id = :user_id
        GROUP BY t.id
        LIMIT 1
    ");
    $tStmt->execute(['user_id' => $targetUserId]);
    $teacherProfile = $tStmt->fetch();

    if ($teacherProfile) {
        $sStmt = $pdo->prepare("
            SELECT cs.id AS session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_name, c.class_code, b.branch_name,
                   COUNT(sc.student_id) AS student_count
            FROM class_sessions cs
            INNER JOIN classes c  ON cs.class_id = c.id
            INNER JOIN branches b ON c.branch_id = b.id
            LEFT  JOIN student_classes sc ON c.id = sc.class_id
            WHERE c.teacher_id = :teacher_id AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            GROUP BY cs.id, cs.day_of_week, cs.start_time, cs.end_time, c.id, c.class_name, c.class_code, b.branch_name
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $sStmt->execute(['teacher_id' => $teacherProfile['id']]);
        foreach ($sStmt->fetchAll() as $s) {
            $sessionsByDay[$s['day_of_week']][] = $s;
            $scheduleCount++;
        }
    }
}

/* ---------------- Student data ---------------- */
if ($role === ROLE_STUDENT) {
    $stStmt = $pdo->prepare("
        SELECT s.*,
               GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
               GROUP_CONCAT(DISTINCT c.class_name  SEPARATOR ', ') AS classes
        FROM students s
        LEFT JOIN student_branches sb ON s.id = sb.student_id
        LEFT JOIN branches b ON sb.branch_id = b.id
        LEFT JOIN student_classes sc ON s.id = sc.student_id
        LEFT JOIN classes c ON sc.class_id = c.id
        WHERE s.user_id = :user_id
        GROUP BY s.id
        LIMIT 1
    ");
    $stStmt->execute(['user_id' => $targetUserId]);
    $studentProfile = $stStmt->fetch();

    if ($studentProfile) {
        $schStmt = $pdo->prepare("
            SELECT cs.id AS session_id, cs.day_of_week, cs.start_time, cs.end_time,
                   c.id AS class_id, c.class_name, c.class_code, b.branch_name,
                   u.full_name AS teacher_name
            FROM student_classes scx
            INNER JOIN classes c        ON scx.class_id = c.id
            INNER JOIN class_sessions cs ON c.id = cs.class_id
            INNER JOIN branches b       ON c.branch_id = b.id
            LEFT JOIN teachers t        ON c.teacher_id = t.id
            LEFT JOIN users u           ON t.user_id = u.id
            WHERE scx.student_id = :student_id AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
        ");
        $schStmt->execute(['student_id' => $studentProfile['id']]);
        foreach ($schStmt->fetchAll() as $s) {
            $sessionsByDay[$s['day_of_week']][] = $s;
            $scheduleCount++;
        }

        ensure_enrollment_history_table($pdo);
        $enrollmentHistory = get_enrollment_history($pdo, (int)$studentProfile['id']);
    }
}

$avatarFile   = get_user_avatar($pdo, $targetUserId);
$flashSuccess = ($isSelf && isset($_GET['uploaded'])) ? 'Profile picture updated successfully.' : '';

// Teacher intro video (feature-gated). render_teacher_video() returns a sandboxed
// iframe for a YouTube/Vimeo link, a <video> tag for an uploaded file, or ''.
$videoFeatureOn   = teacher_videos_enabled();
$teacherIsPublic  = $teacherProfile ? ((int)($teacherProfile['is_public'] ?? 0) === 1) : false;
$teacherVideoHtml = ($teacherProfile && $videoFeatureOn)
    ? render_teacher_video($teacherProfile['intro_video_url'] ?? null, $teacherProfile['intro_video_file'] ?? null)
    : '';
// Show the section when there's a video to play, or (for a teacher viewing their
// own profile) a prompt to add one. Hidden entirely when the feature is off.
$showVideoSection = $teacherProfile && $videoFeatureOn && ($teacherVideoHtml !== '' || $isSelf);

$pageTitle = $isSelf ? 'My Profile' : ($role === ROLE_TEACHER ? 'View Teacher' : ($role === ROLE_STUDENT ? 'View Student' : 'View Profile'));

$cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];

require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1><?php echo e($pageTitle); ?></h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'User'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">

        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>

        <div class="content-card">
            <div class="page-title-row">
                <div class="profile-identity">
                    <?php echo render_avatar($avatarFile, $user['full_name'], 'avatar-lg'); ?>
                    <div>
                        <h2 style="margin-bottom:4px;"><?php echo e($user['full_name']); ?></h2>
                        <p class="muted-text" style="margin:0 0 10px;">
                            <?php echo e($user['role']); ?> account profile
                        </p>
                        <?php if ($isSelf): ?>
                            <a href="<?php echo BASE_URL; ?>/modules/account/upload-avatar.php" class="btn-link">
                                <?php echo $avatarFile ? 'Change Photo' : 'Upload Photo'; ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="display:flex;gap:10px;">
                    <?php if ($isSelf): ?>
                        <?php if ($currentRole === ROLE_TEACHER): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php" class="btn-dark">Edit Profile</a>
                        <?php endif; ?>
                        <a href="<?php echo BASE_URL; ?>/modules/account/change-password.php" class="primary-btn">Change Password</a>
                    <?php else: ?>
                        <?php if ($editLink): ?>
                        <a href="<?php echo $editLink; ?>" class="btn-dark"><?php echo e($editLabel); ?></a>
                        <?php endif; ?>
                        <?php if ($backLink): ?>
                        <a href="<?php echo $backLink; ?>" class="primary-btn">Back</a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="dashboard-grid">
                <div class="dashboard-card">
                    <h3>Role</h3>
                    <div class="number number-md"><?php echo e($user['role']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Status</h3>
                    <div class="number number-md"><?php echo e($user['status']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Username</h3>
                    <div class="number number-md"><?php echo e($user['username']); ?></div>
                </div>
                <div class="dashboard-card">
                    <h3>Last Login</h3>
                    <div class="number number-sm"><?php echo e($user['last_login'] ?? '-'); ?></div>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Account Details</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Full Name</span>
                    <span class="detail-value"><?php echo e($user['full_name']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Username</span>
                    <span class="detail-value"><?php echo e($user['username']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Email</span>
                    <span class="detail-value"><?php echo e($user['email']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Mobile Number</span>
                    <span class="detail-value"><?php echo e($user['mobile_number'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Gender</span>
                    <span class="detail-value"><?php echo e($user['gender'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Date of Birth</span>
                    <span class="detail-value"><?php echo e($user['date_of_birth'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">ID Number</span>
                    <span class="detail-value"><?php echo e($user['id_number'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Account Created</span>
                    <span class="detail-value"><?php echo e($user['created_at'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Last Updated</span>
                    <span class="detail-value"><?php echo e($user['updated_at'] ?: '—'); ?></span>
                </div>
            </div>
        </div>

        <div class="content-card">
            <h2>Address</h2>
            <div class="detail-grid">
                <?php if ($user['address1'] || $user['address2'] || $user['address3'] || $user['address4']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Street Address</span>
                    <span class="detail-value">
                        <?php
                        $lines = array_filter([$user['address1'], $user['address2'], $user['address3'], $user['address4']]);
                        echo e(implode(', ', $lines));
                        ?>
                    </span>
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">City</span>
                    <span class="detail-value"><?php echo e(($user['city'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">State</span>
                    <span class="detail-value"><?php echo e(($user['state'] ?? '') ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Postcode</span>
                    <span class="detail-value"><?php echo e($user['postcode'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Country</span>
                    <span class="detail-value"><?php echo e($user['country'] ?: '—'); ?></span>
                </div>
            </div>
        </div>

        <?php if ($teacherProfile): ?>
        <div class="content-card">
            <h2>Teacher Profile</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Employee Code</span>
                    <span class="detail-value"><?php echo e($teacherProfile['employee_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($teacherProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Specialization</span>
                    <span class="detail-value"><?php echo e($teacherProfile['specialization'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Years of Experience</span>
                    <span class="detail-value"><?php echo e($teacherProfile['years_of_experience']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Hourly Rate</span>
                    <span class="detail-value">RM<?php echo number_format((float)$teacherProfile['hourly_rate'], 2); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Join Date</span>
                    <span class="detail-value"><?php echo e($teacherProfile['join_date'] ?: '—'); ?></span>
                </div>
                <?php if ($teacherProfile['qualifications']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Qualifications</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['qualifications'])); ?></span>
                </div>
                <?php endif; ?>
                <?php if ($teacherProfile['biography']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Biography</span>
                    <span class="detail-value"><?php echo nl2br(e($teacherProfile['biography'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($showVideoSection): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Intro Video</h2>
                    <p class="muted-text" style="margin:0;">A short self-introduction video.</p>
                </div>
            </div>

            <?php if ($teacherVideoHtml !== ''): ?>
                <div style="max-width:760px;margin-top:6px;">
                    <?php echo $teacherVideoHtml; ?>
                </div>
                <?php if ($isSelf && !$teacherIsPublic): ?>
                    <p class="muted-text" style="margin-top:12px;">
                        This video appears on your public profile only when “Show on public directory” is enabled.
                        <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php">Edit profile</a>
                    </p>
                <?php endif; ?>
            <?php else: ?>
                <p class="muted-text">
                    You haven't added an intro video yet.
                    <a href="<?php echo BASE_URL; ?>/modules/account/edit-profile.php">Add one in Edit Profile</a>.
                </p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Student Profile</h2>
            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Student Code</span>
                    <span class="detail-value"><?php echo e($studentProfile['student_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Enrollment Date</span>
                    <span class="detail-value"><?php echo e($studentProfile['enrollment_date'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Branches</span>
                    <span class="detail-value"><?php echo e($studentProfile['branches'] ?: '—'); ?></span>
                </div>
                <div class="detail-item full-width">
                    <span class="detail-label">Classes</span>
                    <span class="detail-value"><?php echo e($studentProfile['classes'] ?: '—'); ?></span>
                </div>
                <?php if ($studentProfile['remarks']): ?>
                <div class="detail-item full-width">
                    <span class="detail-label">Remarks</span>
                    <span class="detail-value"><?php echo nl2br(e($studentProfile['remarks'])); ?></span>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($teacherProfile || $studentProfile): ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Weekly Schedule</h2>
                    <p class="muted-text">Active class sessions <?php echo $studentProfile ? 'this student is enrolled in' : 'assigned to this teacher'; ?>.</p>
                </div>
                <span class="pill pill-success"><?php echo $scheduleCount; ?> session<?php echo $scheduleCount !== 1 ? 's' : ''; ?></span>
            </div>

            <?php if ($scheduleCount === 0): ?>
                <div class="kanban-empty">No active class sessions.</div>
            <?php else: ?>
                <?php $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s)); ?>
                <div class="kanban-board">
                    <?php foreach ($activeDays as $day => $sessions): ?>
                    <div class="kanban-col">
                        <div class="kanban-col-header">
                            <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                            <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                        </div>

                        <?php foreach ($sessions as $s): ?>
                        <?php $accentColor = $cardColors[$s['class_id'] % count($cardColors)]; ?>
                        <div class="kanban-card" style="border-left-color:<?php echo $accentColor; ?>;">
                            <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                            <div class="kanban-card-code"><?php echo e($s['class_code']); ?></div>
                            <div class="kanban-card-meta">
                                <span style="color:<?php echo $accentColor; ?>;">&#9679;</span>
                                <?php echo e($s['branch_name']); ?>
                            </div>
                            <div class="kanban-card-footer">
                                <span class="kanban-card-time">
                                    <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                                </span>
                                <span class="kanban-card-students">
                                    <?php if ($studentProfile): ?>
                                        <?php echo e($s['teacher_name'] ?? '—'); ?>
                                    <?php else: ?>
                                        <?php echo e($s['student_count']); ?> student<?php echo (int)$s['student_count'] !== 1 ? 's' : ''; ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($studentProfile): ?>
        <div class="content-card">
            <h2>Enrollment History</h2>
            <p class="muted-text" style="margin-bottom:18px;">
                Every period this student was enrolled in a class. An open period (no end date) means they are currently enrolled.
            </p>

            <?php if (empty($enrollmentHistory)): ?>
                <p class="muted-text">No enrollment history recorded.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Class</th>
                            <th>Branch</th>
                            <th>Joined</th>
                            <th>Left</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrollmentHistory as $period): ?>
                            <tr>
                                <td data-label="Class">
                                    <?php echo e($period['class_name']); ?>
                                    <br><small><?php echo e($period['class_code']); ?></small>
                                </td>
                                <td data-label="Branch"><?php echo e($period['branch_name']); ?></td>
                                <td data-label="Joined"><?php echo e(date('Y-m-d H:i', strtotime($period['start_date']))); ?></td>
                                <td data-label="Left"><?php echo e($period['end_date'] ? date('Y-m-d H:i', strtotime($period['end_date'])) : '—'); ?></td>
                                <td data-label="Status">
                                    <?php if ($period['end_date'] === null): ?>
                                        <span class="pill pill-success">Active</span>
                                    <?php else: ?>
                                        <span class="pill pill-neutral">Ended</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
