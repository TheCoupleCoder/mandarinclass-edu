<?php
$pageTitle = 'Our Teachers';

require_once __DIR__ . '/../../includes/public-header.php';
require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_avatar_table($pdo);          // safe avatar join
ensure_online_class_columns($pdo);  // is_online column for the online schedule

$teacherCount = (int)$pdo->query("SELECT COUNT(*) FROM teachers WHERE status = 'ACTIVE'")->fetchColumn();
$branchCount  = (int)$pdo->query("SELECT COUNT(*) FROM branches WHERE status = 'ACTIVE'")->fetchColumn();

// Pagination
$perPage = 6;
$totalTeachers = (int)$pdo->query("
    SELECT COUNT(*) FROM teachers t INNER JOIN users u ON t.user_id = u.id
    WHERE t.status = 'ACTIVE' AND u.status = 'ACTIVE'
")->fetchColumn();
$totalPages = max(1, (int)ceil($totalTeachers / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) { $page = $totalPages; }
$offset = ($page - 1) * $perPage;

$teachers = $pdo->query("
    SELECT
        t.id,
        t.specialization,
        t.years_of_experience,
        t.qualifications,
        t.biography,
        u.full_name,
        ua.filename AS avatar_file,
        GROUP_CONCAT(DISTINCT b.branch_name ORDER BY b.branch_name SEPARATOR ', ') AS branches
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    LEFT JOIN user_avatars ua ON ua.user_id = u.id
    LEFT JOIN teacher_branches tb ON t.id = tb.teacher_id
    LEFT JOIN branches b ON tb.branch_id = b.id AND b.status = 'ACTIVE'
    WHERE t.status = 'ACTIVE' AND u.status = 'ACTIVE'
    GROUP BY t.id, t.specialization, t.years_of_experience, t.qualifications, t.biography, u.full_name, ua.filename
    ORDER BY u.full_name ASC
    LIMIT $offset, $perPage
")->fetchAll();

// Online class availability for the teachers shown on this page.
$onlineByTeacher = [];
$pageTeacherIds = array_map(fn($t) => (int)$t['id'], $teachers);
if (!empty($pageTeacherIds)) {
    $ph = implode(',', array_fill(0, count($pageTeacherIds), '?'));
    $onlineStmt = $pdo->prepare("
        SELECT c.teacher_id, c.class_name, cs.day_of_week, cs.start_time, cs.end_time
        FROM classes c
        INNER JOIN class_sessions cs ON cs.class_id = c.id
        WHERE c.teacher_id IN ($ph) AND c.is_online = 1 AND c.status = 'ACTIVE' AND cs.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    ");
    $onlineStmt->execute($pageTeacherIds);
    foreach ($onlineStmt->fetchAll() as $r) {
        $onlineByTeacher[(int)$r['teacher_id']][] = $r;
    }
}

/** Friendly public time label, e.g. 8:00pm. */
function pubFmtTime(string $t): string { return date('g:ia', strtotime($t)); }

$branches = $pdo->query("
    SELECT branch_name, branch_code
    FROM branches
    WHERE status = 'ACTIVE'
    ORDER BY branch_name ASC
")->fetchAll();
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
    <div><div class="num">MOE</div><div class="lbl">Ministry-registered</div></div>
</div>

<section class="pub-section" id="about">
    <h2>About EDU Mandarin</h2>
    <p class="lead" style="font-style:italic;">“We Care About Your Chinese (Mandarin) Language”</p>
    <p>
        <strong>EDU Mandarin</strong> is an exclusive learning centre specializing in
        teaching Mandarin as a second language. It is fully owned by
        <strong>Mandarin Discovery Private Limited Company</strong>.
        We began our operations in early 2005 by renting classrooms around Kuala Lumpur,
        at a time when Mandarin learning had yet to become widely popular.
    </p>
    <p>
        Mandarin Discovery Private Limited (1066400-M) was established on
        <strong>16 October 2013</strong> and was successfully registered as a
        Language Centre (Pusat Bahasa Mandarin Discovery) (BZ1H 1230) with the
        Ministry of Education Malaysia to conduct language and educational programs.
    </p>
    <p>
        Our headquarters is located in <strong>Taman Melawati, Kuala Lumpur</strong>,
        with branches and partner centres in Petaling Jaya, Kajang, Puchong,
        Pandan Indah, Kota Kinabalu, and Johor Bahru.
    </p>
    <p>
        We specialize in teaching Mandarin as a second language for
        beginners, intermediate learners, and advanced students.
    </p>

    <h3>Our Services</h3>

    <ol>
        <li>
            Mandarin courses for beginners with no prior Mandarin background.
        </li>
        <li>
            Mandarin courses for Malay students enrolled in Chinese primary schools.
        </li>
        <li>
            Mandarin enhancement courses for students with limited Mandarin learning experience.
        </li>
        <li>
            Chinese character courses for learners who can speak and understand Mandarin
            but are unable to read Chinese characters.
        </li>
        <li>
            Online learning via Skype for students who live far from our branches.
        </li>
        <li>
            HSK examination services, including trial examinations, registration,
            and pre-examination consultation.
        </li>
        <li>
            Sales of Chinese learning materials, including books, CDs,
            and HSK examination resources.
        </li>
        <li>
            Professional translation and interpretation services for businesses
            and individuals across different languages and cultures.
        </li>
        <li>
            Agency services for international students who wish to pursue
            higher education and language studies in Malaysia, including
            application assistance, academic advising, and visa support.
        </li>
    </ol>

    <h3>Why Learn With Us?</h3>
    <p>
        All students receive <strong>FREE unlimited flashcards</strong> for
        online revision and practice after class.
    </p>
    <p>
        Everyone is welcome to join us, regardless of whether you have previous
        formal Mandarin education. Contact us today for a
        <strong>FREE Mandarin learning and teaching consultation.</strong>
    </p>
</section>

<section class="pub-section">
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

<section class="pub-section" id="teachers">
    <h2>Meet Our Teachers</h2>
    <p class="lead">
        Experienced, qualified, and passionate about helping you learn Mandarin.
        <?php if ($totalTeachers > 0): ?>
            <br><small><?php echo $totalTeachers; ?> teacher<?php echo $totalTeachers === 1 ? '' : 's'; ?> · page <?php echo $page; ?> of <?php echo $totalPages; ?></small>
        <?php endif; ?>
    </p>

    <?php if (empty($teachers)): ?>
        <p class="empty-calendar-message" style="text-align:center;">Our teacher profiles are coming soon.</p>
    <?php else: ?>
        <div class="teacher-list">
            <?php foreach ($teachers as $t): ?>
                <?php $online = $onlineByTeacher[(int)$t['id']] ?? []; ?>
                <div class="teacher-row">
                    <div class="t-side">
                        <?php echo render_avatar($t['avatar_file'], $t['full_name'], 'avatar-lg'); ?>
                        <div class="t-name"><?php echo e($t['full_name']); ?></div>
                        <?php if ($t['specialization']): ?><div class="t-spec"><?php echo e($t['specialization']); ?></div><?php endif; ?>
                        <?php if ((int)$t['years_of_experience'] > 0): ?><div class="t-meta"><?php echo (int)$t['years_of_experience']; ?> yrs experience</div><?php endif; ?>
                        <?php if ($t['branches']): ?><div class="t-meta">📍 <?php echo e($t['branches']); ?></div><?php endif; ?>
                    </div>
                    <div class="t-detail">
                        <?php if ($t['qualifications']): ?>
                            <h4>Qualifications</h4>
                            <p class="t-body"><?php echo nl2br(e($t['qualifications'])); ?></p>
                        <?php endif; ?>

                        <?php if ($t['biography']): ?>
                            <h4>Biography</h4>
                            <p class="t-body"><?php echo nl2br(e($t['biography'])); ?></p>
                        <?php endif; ?>

                        <h4>Online Class Times</h4>
                        <?php if (empty($online)): ?>
                            <p class="t-body t-time-none">No online classes scheduled right now.</p>
                        <?php else: ?>
                            <div class="t-times">
                                <?php foreach ($online as $o): ?>
                                    <span class="t-time" title="<?php echo e($o['class_name']); ?>">
                                        <?php echo e(ucfirst(strtolower(substr($o['day_of_week'], 0, 3)))); ?>
                                        <?php echo e(pubFmtTime($o['start_time'])); ?>–<?php echo e(pubFmtTime($o['end_time'])); ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <a class="t-profile-link" href="<?php echo BASE_URL; ?>/modules/public/teacher.php?id=<?php echo e($t['id']); ?>">View full profile &amp; schedule →</a>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="pagination">
                <?php if ($page > 1): ?>
                    <a href="?page=<?php echo $page - 1; ?>#teachers">← Prev</a>
                <?php else: ?>
                    <span class="disabled">← Prev</span>
                <?php endif; ?>

                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <?php if ($p === $page): ?>
                        <span class="current"><?php echo $p; ?></span>
                    <?php else: ?>
                        <a href="?page=<?php echo $p; ?>#teachers"><?php echo $p; ?></a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="?page=<?php echo $page + 1; ?>#teachers">Next →</a>
                <?php else: ?>
                    <span class="disabled">Next →</span>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<section class="pub-section" id="branches" style="background:var(--card-bg);border-radius:16px;">
    <h2>Our Branches</h2>
    <p class="lead">Find a centre near you, or join us online from anywhere.</p>

    <?php if (empty($branches)): ?>
        <p class="empty-calendar-message" style="text-align:center;">Branch details coming soon.</p>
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

<section class="pub-cta-band">
    <h2>Ready to start learning Mandarin?</h2>
    <p>Message us on WhatsApp for class schedules, fees, and a free consultation.</p>
    <div class="pub-cta">
        <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">WhatsApp +60 16-622 8057</a>
        <a class="pub-btn pub-btn-primary" href="mailto:info@mandarinclass.my">Email Us</a>
    </div>
</section>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
