<?php
require_once __DIR__ . '/../../includes/auth.php';      // session + config + helpers (no login required)
require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

// Intro-video columns are feature-gated and may be auto-created at runtime;
// ensure they exist before selecting them so the query never errors.
$videoFeatureOn = teacher_videos_enabled();
if ($videoFeatureOn) {
    ensure_teacher_video_columns($pdo); // DDL — so intro_video_* are present in t.*
}

$videoSelect  = $videoFeatureOn ? ", t.intro_video_url, t.intro_video_file" : "";
$videoGroupBy = $videoFeatureOn ? ", t.intro_video_url, t.intro_video_file" : "";

$tStmt = $pdo->prepare("
    SELECT
        t.id,
        t.specialization,
        t.years_of_experience,
        t.qualifications,
        t.biography,
        u.full_name,
        ua.filename AS avatar_file,
        GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ') AS branches
        {$videoSelect}
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    LEFT JOIN user_avatars ua ON ua.user_id = u.id
    LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
    LEFT JOIN branches b ON tb.branch_id = b.id AND b.status = 'ACTIVE'
    WHERE t.id = :id AND t.status = 'ACTIVE' AND u.status = 'ACTIVE' AND t.is_public = 1
    GROUP BY t.id, t.specialization, t.years_of_experience, t.qualifications, t.biography, u.full_name, ua.filename
        {$videoGroupBy}
    LIMIT 1
");
$tStmt->execute(['id' => $id]);
$teacher = $tStmt->fetch();

// Redirect before any output if the teacher isn't public/active.
if (!$teacher) {
    redirect('modules/public/teachers.php');
}

// Public schedule: day + time + subject only (no students, no internal data).
// Classes no longer have one fixed teacher, so "this teacher's schedule" means
// online classes at branches they're assigned to (teacher_branches).
$days = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
$schStmt = $pdo->prepare("
    SELECT cs.day_of_week, cs.start_time, cs.end_time, c.id AS class_id, c.class_name, b.branch_name
    FROM class_sessions cs
    INNER JOIN classes c ON cs.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id AND b.status = 'ACTIVE'
    WHERE c.branch_id IN (SELECT branch_id FROM teacher_branches WHERE teacher_id = :tid)
      AND c.is_online = 1 AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
    ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
");
$schStmt->execute(['tid' => $id]);

$sessionsByDay = array_fill_keys($days, []);
$scheduleCount = 0;
foreach ($schStmt->fetchAll() as $s) {
    $sessionsByDay[$s['day_of_week']][] = $s;
    $scheduleCount++;
}

// Teacher intro video (feature-gated). render_teacher_video() returns a sandboxed
// iframe for a YouTube/Vimeo link, a <video> tag for an uploaded file, or ''.
$teacherVideoHtml = $videoFeatureOn
    ? render_teacher_video($teacher['intro_video_url'] ?? null, $teacher['intro_video_file'] ?? null)
    : '';

$pageTitle = $teacher['full_name'];

require_once __DIR__ . '/../../includes/public-header.php';

$cardColors = ['#8b451e','#b36633','#c47253','#7a3a12','#a05228','#d4814a','#6e3415'];
?>

<section class="pub-section">
    <p style="margin-bottom:18px;"><a href="<?php echo BASE_URL; ?>/modules/public/teachers.php#teachers">← Back to all teachers</a></p>

    <div class="content-card">
        <div class="pub-profile-head">
            <?php echo render_avatar($teacher['avatar_file'], $teacher['full_name'], 'avatar-lg'); ?>
            <div>
                <h2 style="margin:0 0 4px;font-family:'Playfair Display',serif;"><?php echo e($teacher['full_name']); ?></h2>
                <?php if ($teacher['specialization']): ?>
                    <p style="margin:0 0 4px;color:var(--primary);font-weight:600;"><?php echo e($teacher['specialization']); ?></p>
                <?php endif; ?>
                <?php if ((int)$teacher['years_of_experience'] > 0): ?>
                    <p class="muted-text" style="margin:0;"><?php echo (int)$teacher['years_of_experience']; ?> years of teaching experience</p>
                <?php endif; ?>
                <?php if ($teacher['branches']): ?>
                    <p class="muted-text" style="margin:4px 0 0;">📍 <?php echo e($teacher['branches']); ?></p>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($teacher['biography']): ?>
            <h3 style="margin-top:22px;">About</h3>
            <p><?php echo nl2br(e($teacher['biography'])); ?></p>
        <?php endif; ?>

        <?php if ($teacher['qualifications']): ?>
            <h3>Qualifications</h3>
            <p><?php echo nl2br(e($teacher['qualifications'])); ?></p>
        <?php endif; ?>
    </div>

    <?php if ($teacherVideoHtml !== ''): ?>
        <div class="content-card">
            <h3 style="margin-top:0;">Introduction</h3>
            <p class="muted-text" style="margin-bottom:18px;">A short hello from <?php echo e($teacher['full_name']); ?>.</p>
            <?php echo $teacherVideoHtml; ?>
        </div>
    <?php endif; ?>

    <?php if ($scheduleCount > 0): ?>
        <div class="content-card">
            <h3 style="margin-top:0;">Online Class Schedule</h3>
            <p class="muted-text" style="margin-bottom:18px;">Online classes currently taught by <?php echo e($teacher['full_name']); ?>.</p>

            <?php $activeDays = array_filter($sessionsByDay, fn($s) => !empty($s)); ?>
            <div class="kanban-board">
                <?php foreach ($activeDays as $day => $sessions): ?>
                <div class="kanban-col">
                    <div class="kanban-col-header">
                        <span class="kanban-col-title"><?php echo ucfirst(strtolower($day)); ?></span>
                        <span class="kanban-col-count"><?php echo count($sessions); ?></span>
                    </div>
                    <?php foreach ($sessions as $s): ?>
                    <?php $accent = $cardColors[$s['class_id'] % count($cardColors)]; ?>
                    <div class="kanban-card" style="border-left-color:<?php echo $accent; ?>;">
                        <div class="kanban-card-title"><?php echo e($s['class_name']); ?></div>
                        <div class="kanban-card-meta">
                            <span style="color:<?php echo $accent; ?>;">&#9679;</span>
                            <?php echo e($s['branch_name']); ?>
                        </div>
                        <div class="kanban-card-footer">
                            <span class="kanban-card-time">
                                <?php echo e(substr($s['start_time'], 0, 5)); ?> – <?php echo e(substr($s['end_time'], 0, 5)); ?>
                            </span>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="pub-cta" style="margin-top:8px;">
        <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">Enquire on WhatsApp</a>
        <a class="pub-btn pub-btn-primary" style="background:var(--primary);color:#fff;" href="mailto:info@mandarinclass.my">Email Us</a>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
