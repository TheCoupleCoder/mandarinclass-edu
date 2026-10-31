<?php
$pageTitle = 'Our Teachers';

require_once __DIR__ . '/../../includes/public-header.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/teacher-applications.php';

$db  = new Database();
$pdo = $db->connect();

$teacherCount = (int)$pdo->query("SELECT COUNT(*) FROM teachers WHERE status = 'ACTIVE'")->fetchColumn();
$branchCount  = (int)$pdo->query("SELECT COUNT(*) FROM branches WHERE status = 'ACTIVE'")->fetchColumn();

$branches = $pdo->query("
    SELECT id, branch_name, branch_code
    FROM branches WHERE status = 'ACTIVE' ORDER BY branch_name ASC
")->fetchAll();

// Branch filter
$branchFilter = (int)($_GET['branch'] ?? 0);

// Shuffle seed — stable within a session so pagination is consistent,
// but each new session sees a fresh order. ?shuffle=1 forces a new order.
if (isset($_GET['shuffle']) || !isset($_SESSION['teacher_shuffle_seed'])) {
    $_SESSION['teacher_shuffle_seed'] = mt_rand(1, 2147483647);
}
$seed = $_SESSION['teacher_shuffle_seed'];

// Intro-video columns are feature-gated and may be auto-created at runtime;
// ensure they exist before selecting them so the query never errors.
$videoFeatureOn = teacher_videos_enabled();
if ($videoFeatureOn) {
    ensure_teacher_video_columns($pdo); // DDL — so intro_video_* are present in t.*
}
$videoSelect  = $videoFeatureOn ? ", t.intro_video_url, t.intro_video_file" : "";
$videoGroupBy = $videoFeatureOn ? ", t.intro_video_url, t.intro_video_file" : "";

// Fetch all active teachers (with optional branch filter)
$fetchSql = "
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
    WHERE t.status = 'ACTIVE' AND u.status = 'ACTIVE' AND t.is_public = 1
";
$fetchParams = [];
if ($branchFilter > 0) {
    $fetchSql .= " AND EXISTS (
        SELECT 1 FROM teacher_branches tb2
        WHERE tb2.teacher_id = t.id AND tb2.branch_id = :branch_id
    )";
    $fetchParams['branch_id'] = $branchFilter;
}
$fetchSql .= " GROUP BY t.id, t.specialization, t.years_of_experience, t.qualifications, t.biography, u.full_name, ua.filename{$videoGroupBy}";

$fetchStmt = $pdo->prepare($fetchSql);
$fetchStmt->execute($fetchParams);
$allTeachers = $fetchStmt->fetchAll();

// Deterministic Fisher-Yates shuffle using the session seed
mt_srand($seed);
for ($i = count($allTeachers) - 1; $i > 0; $i--) {
    $j = mt_rand(0, $i);
    [$allTeachers[$i], $allTeachers[$j]] = [$allTeachers[$j], $allTeachers[$i]];
}

// Pagination
$perPage = 9; // 3×3 grid
$totalTeachers = count($allTeachers);
$totalPages = max(1, (int)ceil($totalTeachers / $perPage));
$page = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$teachers = array_slice($allTeachers, ($page - 1) * $perPage, $perPage);

/** Build a pagination / filter URL (omits defaults to keep URLs clean). */
function pagUrl(int $p, int $branch): string {
    $args = [];
    if ($p > 1)      $args['page']   = $p;
    if ($branch > 0) $args['branch'] = $branch;
    $qs = $args ? '?' . http_build_query($args) : '?';
    return $qs . '#teachers';
}

// Online class sessions for teachers on this page
$onlineByTeacher = [];
$pageTeacherIds  = array_map(fn($t) => (int)$t['id'], $teachers);
if (!empty($pageTeacherIds)) {
    $ph = implode(',', array_fill(0, count($pageTeacherIds), '?'));
    $onlineStmt = $pdo->prepare("
        SELECT c.teacher_id, c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM classes c
        INNER JOIN class_sessions cs ON cs.class_id = c.id
        WHERE c.teacher_id IN ($ph)
          AND c.is_online = 1 AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    ");
    $onlineStmt->execute($pageTeacherIds);
    foreach ($onlineStmt->fetchAll() as $r) {
        $onlineByTeacher[(int)$r['teacher_id']][] = $r;
    }
}

/** Format time as e.g. 8:00pm */
function pubFmtTime(string $t): string { return date('g:ia', strtotime($t)); }

/** Truncate plain text with ellipsis. */
function truncate(string $text, int $max = 110): string {
    $text = trim($text);
    if (mb_strlen($text) <= $max) return e($text);
    return e(mb_substr($text, 0, $max)) . '…';
}
?>

<section class="pub-hero">
    <h1>Learn Mandarin with Malaysia's trusted school</h1>
    <p>Qualified, caring native teachers · HSK exam preparation · online &amp; in-person classes — guiding students of all ages since 2005.</p>
    <div class="pub-cta">
        <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">WhatsApp Us</a>
        <a class="pub-btn pub-btn-primary" href="#teachers">Meet Our Teachers</a>
    </div>
</section>

<div class="pub-trust">
    <div><div class="num">2005</div><div class="lbl">Teaching since</div></div>
    <div><div class="num"><?php echo $teacherCount; ?></div><div class="lbl">Qualified teachers</div></div>
    <div><div class="num"><?php echo $branchCount; ?></div><div class="lbl">Branch<?php echo $branchCount === 1 ? '' : 'es'; ?></div></div>
</div>

<!-- ─── TEACHERS ─────────────────────────────────────────────────── -->
<section class="pub-section" id="teachers">
    <h2>Meet Our Teachers</h2>
    <p class="lead">Experienced, qualified, and passionate about helping you learn Mandarin.</p>

    <?php if (!empty($branches)): ?>
    <div class="branch-tabs">
        <a href="<?php echo pagUrl(1, 0); ?>"
           class="branch-tab<?php echo $branchFilter === 0 ? ' active' : ''; ?>">All branches</a>
        <?php foreach ($branches as $b): ?>
            <a href="<?php echo pagUrl(1, (int)$b['id']); ?>"
               class="branch-tab<?php echo $branchFilter === (int)$b['id'] ? ' active' : ''; ?>">
                <?php echo e($b['branch_name']); ?>
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (empty($teachers)): ?>
        <p style="text-align:center;color:var(--text-muted);padding:40px 0;">
            No teachers found<?php echo $branchFilter ? ' for this branch' : ''; ?>. Check back soon.
        </p>
    <?php else: ?>

        <div class="teacher-grid">
            <?php foreach ($teachers as $t): ?>
                <?php
                $online = array_slice($onlineByTeacher[(int)$t['id']] ?? [], 0, 3);
                // Show a badge when the teacher has a playable intro video: a valid
                // YouTube/Vimeo embed link, or an uploaded file. Feature-gated.
                $hasVideo = $videoFeatureOn && (
                    teacher_video_url_is_valid($t['intro_video_url'] ?? null)
                    || !empty($t['intro_video_file'])
                );
                ?>
                <div class="teacher-card">
                    <?php echo render_avatar($t['avatar_file'], $t['full_name'], 'avatar-lg'); ?>
                    <div class="t-name">
                        <?php echo e($t['full_name']); ?>
                        <?php if ($hasVideo): ?>
                            <span class="t-video-badge" title="Has an introduction video">▶ Intro</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($t['specialization']): ?>
                        <div class="t-spec"><?php echo e($t['specialization']); ?></div>
                    <?php endif; ?>
                    <?php if ((int)$t['years_of_experience'] > 0): ?>
                        <div class="t-meta"><?php echo (int)$t['years_of_experience']; ?> yrs experience</div>
                    <?php endif; ?>
                    <?php if ($t['branches']): ?>
                        <div class="t-meta">📍 <?php echo e($t['branches']); ?></div>
                    <?php endif; ?>

                    <?php
                    $bio = trim($t['biography'] ?: $t['qualifications'] ?? '');
                    if ($bio):
                    ?>
                        <p class="t-bio"><?php echo truncate($bio, 110); ?></p>
                    <?php endif; ?>

                    <?php if (!empty($online)): ?>
                        <div class="t-online-label">Online classes</div>
                        <div class="t-times">
                            <?php foreach ($online as $o): ?>
                                <span class="t-time" title="<?php echo e($o['class_name']); ?>">
                                    <?php echo e(ucfirst(strtolower(substr($o['day_of_week'], 0, 3)))); ?>
                                    <?php echo e(pubFmtTime($o['start_time'])); ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="t-profile-btn">
                        <a href="<?php echo BASE_URL; ?>/modules/public/teacher.php?id=<?php echo e($t['id']); ?>">
                            View Profile &amp; Schedule →
                        </a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:28px;flex-wrap:wrap;gap:12px;">
            <p style="margin:0;color:var(--text-muted);font-size:13px;">
                Showing <?php echo (($page - 1) * $perPage) + 1; ?>–<?php echo min($page * $perPage, $totalTeachers); ?>
                of <?php echo $totalTeachers; ?> teacher<?php echo $totalTeachers === 1 ? '' : 's'; ?>
                &nbsp;·&nbsp;
                <a href="<?php echo pagUrl(1, $branchFilter); ?>&amp;shuffle=1"
                   style="color:var(--text-muted);">🔀 Shuffle order</a>
            </p>

            <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                    <a href="<?php echo pagUrl($page - 1, $branchFilter); ?>">← Prev</a>
                <?php else: ?>
                    <span class="disabled">← Prev</span>
                <?php endif; ?>

                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <?php if ($p === $page): ?>
                        <span class="current"><?php echo $p; ?></span>
                    <?php else: ?>
                        <a href="<?php echo pagUrl($p, $branchFilter); ?>"><?php echo $p; ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?php echo pagUrl($page + 1, $branchFilter); ?>">Next →</a>
                <?php else: ?>
                    <span class="disabled">Next →</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>
</section>

<!-- ─── WHY LEARN WITH US ────────────────────────────────────────── -->
<section class="pub-section" style="background:var(--card-bg);">
    <h2>Why learn with us</h2>
    <p class="lead">An exclusive centre dedicated to teaching Mandarin as a second language — built around expert teachers and genuine care for every student.</p>
    <div class="pub-features">
        <div class="pub-feature">
            <h3>Qualified native teachers</h3>
            <p>Learn from degree-holding teachers, including graduates of leading Chinese universities.</p>
        </div>
        <div class="pub-feature">
            <h3>HSK exam preparation</h3>
            <p>Structured coaching to help you pass the HSK proficiency exams with confidence.</p>
        </div>
        <div class="pub-feature">
            <h3>Online &amp; in-person</h3>
            <p>Join online classes from anywhere, or learn face-to-face at one of our branches.</p>
        </div>
        <div class="pub-feature">
            <h3>Beginner to advanced</h3>
            <p>From your very first character to advanced fluency — courses for every level.</p>
        </div>
        <div class="pub-feature">
            <h3>Free unlimited flashcards</h3>
            <p>Reinforce every lesson with free revision flashcards after class.</p>
        </div>
        <div class="pub-feature">
            <h3>Caring, personal approach</h3>
            <p>Small classes and attentive teachers who care about your progress.</p>
        </div>
    </div>
</section>

<!-- ─── ABOUT ────────────────────────────────────────────────────── -->
<section class="pub-section" id="about">
    <h2>About EDU Mandarin</h2>
    <p class="lead" style="font-style:italic;">"We Care About Your Chinese (Mandarin) Language"</p>
    <p>
        <strong>EDU Mandarin</strong> is an exclusive learning centre specializing in teaching Mandarin as a second language,
        fully owned by <strong>Mandarin Discovery Private Limited Company</strong> (1066400-M).
        We began operations in early 2005 and are registered as a Language Centre (BZ1H 1230)
        with the Ministry of Education Malaysia. Our headquarters is in
        <strong>Taman Melawati, Kuala Lumpur</strong>, with branches in Petaling Jaya, Kajang,
        Puchong, Pandan Indah, Kota Kinabalu, and Johor Bahru.
    </p>
    <p>
        We serve complete beginners through to advanced learners — including Malay students in Chinese
        primary schools, character-learning courses for oral speakers, and online classes via Skype.
        All students receive <strong>free unlimited flashcards</strong> for online revision after class,
        and we offer HSK examination services, Chinese learning materials, professional translation,
        and international student advisory services.
    </p>
    <p>
        Contact us today for a <strong>FREE Mandarin learning consultation</strong> — everyone is welcome.
    </p>
</section>

<!-- ─── BRANCHES ─────────────────────────────────────────────────── -->
<section class="pub-section" id="branches" style="background:var(--card-bg);border-radius:16px;">
    <h2>Our Branches</h2>
    <p class="lead">Find a centre near you, or join us online from anywhere.</p>

    <?php if (empty($branches)): ?>
        <p style="text-align:center;color:var(--text-muted);">Branch details coming soon.</p>
    <?php else: ?>
        <div class="branch-list">
            <?php foreach ($branches as $b): ?>
                <div class="branch-item">
                    <div class="b-name"><?php echo e($b['branch_name']); ?></div>
                    <div class="b-code"><?php echo e($b['branch_code']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<!-- ─── CTA BAND ──────────────────────────────────────────────────── -->
<section class="pub-cta-band">
    <h2>Ready to start learning Mandarin?</h2>
    <p>Message us on WhatsApp for class schedules, fees, and a free consultation.</p>
    <div class="pub-cta">
        <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">WhatsApp +60 16-622 8057</a>
        <a class="pub-btn pub-btn-primary" href="mailto:info@mandarinclass.my">Email Us</a>
    </div>
    <?php if (teacher_applications_enabled()): ?>
        <p style="margin-top:18px;">Are you a Mandarin teacher? <a href="<?php echo BASE_URL; ?>/modules/public/teach-with-us.php">Teach with us →</a></p>
    <?php endif; ?>
</section>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
