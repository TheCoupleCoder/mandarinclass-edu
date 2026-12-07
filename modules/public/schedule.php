<?php
$pageTitle = 'Weekly Class Schedule';

require_once __DIR__ . '/../../includes/public-header.php';
require_once __DIR__ . '/../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

// Whether the public enrolment form is released. Off (the default) keeps every
// "Enroll Now" on the existing WhatsApp path — see public_enrollment_enabled().
$enrolOpen = public_enrollment_enabled();

// ─── Week resolution ────────────────────────────────────────────────────
$requestedDate = $_GET['date'] ?? app_today();
$requestedTs   = strtotime($requestedDate) ?: strtotime(app_today());
$dayNum        = (int)date('N', $requestedTs);
$monday        = date('Y-m-d', strtotime('-' . ($dayNum - 1) . ' days', $requestedTs));
$sunday        = date('Y-m-d', strtotime('+6 days', strtotime($monday)));
$prevWeek      = date('Y-m-d', strtotime('-7 days', $requestedTs));
$nextWeek      = date('Y-m-d', strtotime('+7 days', $requestedTs));

$todayTs     = strtotime(app_today());
$todayMonday = date('Y-m-d', strtotime('-' . ((int)date('N', $todayTs) - 1) . ' days', $todayTs));
$isCurrentWeek = ($monday === $todayMonday);

// ─── Branches that have at least one active weekly session ─────────────
$branches = $pdo->query("
    SELECT DISTINCT b.id, b.branch_name, b.branch_code, b.city, b.state, b.address1, b.address2, b.postcode
    FROM branches b
    INNER JOIN classes c ON b.id = c.branch_id
    INNER JOIN class_sessions cs ON c.id = cs.class_id
    WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
    ORDER BY b.branch_name ASC
")->fetchAll();

$branchIds     = array_map(fn($b) => (int)$b['id'], $branches);
$requestedBranch = (int)($_GET['branch'] ?? 0);
$activeBranchId  = in_array($requestedBranch, $branchIds, true) ? $requestedBranch : (int)($branches[0]['id'] ?? 0);

// ─── All sessions for the week, grouped per branch/day in PHP ──────────
$days = [
    'MONDAY' => 'Monday', 'TUESDAY' => 'Tuesday', 'WEDNESDAY' => 'Wednesday',
    'THURSDAY' => 'Thursday', 'FRIDAY' => 'Friday', 'SATURDAY' => 'Saturday', 'SUNDAY' => 'Sunday',
];

$byBranch = [];
foreach ($branchIds as $id) {
    $byBranch[$id] = array_fill_keys(array_keys($days), []);
}

if (!empty($branchIds)) {
    $sessions = $pdo->query("
        SELECT cs.id AS class_session_id, cs.day_of_week, cs.start_time, cs.end_time,
               c.id AS class_id, c.class_name, c.class_code, c.subject, c.capacity, c.is_online,
               c.branch_id,
               u.full_name AS teacher_name, t.is_public AS teacher_is_public, ua.filename AS avatar_file,
               (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS enrolled_count
        FROM class_sessions cs
        INNER JOIN classes c ON cs.class_id = c.id
        INNER JOIN branches b ON c.branch_id = b.id
        LEFT JOIN teachers t ON c.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        LEFT JOIN user_avatars ua ON ua.user_id = u.id
        WHERE c.status = 'ACTIVE' AND cs.status = 'ACTIVE' AND b.status = 'ACTIVE'
        ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
    ")->fetchAll();

    $sessionIds = array_values(array_unique(array_map(fn($s) => (int)$s['class_session_id'], $sessions)));
    $takeovers  = get_session_teachers_for_range($pdo, $sessionIds, $monday, $sunday);

    foreach ($sessions as $s) {
        $branchId = (int)$s['branch_id'];
        if (!isset($byBranch[$branchId])) continue;
        $s['session_date'] = getSessionDateForSelectedWeek($monday, $s['day_of_week']);
        $takeoverKey = $s['class_session_id'] . '|' . $s['session_date'];
        if (!empty($takeovers[$takeoverKey])) {
            // Co-teaching: every teacher's name; the photo is the first one's.
            $occList = $takeovers[$takeoverKey];
            $s['teacher_name']      = session_teacher_names($occList);
            $s['teacher_is_public'] = $occList[0]['is_public'];
            $s['avatar_file']       = $occList[0]['avatar_file'];
        }
        // A teacher's photo is only shown where they've consented to public exposure
        // (the same `is_public` flag that gates the public teacher directory) — the
        // name still shows either way, matching the page's existing behavior.
        $s['public_avatar_file'] = $s['teacher_is_public'] ? $s['avatar_file'] : null;
        $byBranch[$branchId][$s['day_of_week']][] = $s;
    }
}

function schedFmtTime(string $t): string { return date('g:ia', strtotime($t)); }

/** Formats a branch's address fields into one display line, skipping empties. */
function schedBranchAddress(array $branch): string {
    return implode(', ', array_filter([
        $branch['address1'] ?? null, $branch['address2'] ?? null,
        $branch['city'] ?? null, $branch['state'] ?? null, $branch['postcode'] ?? null,
    ], fn($v) => $v !== null && trim((string)$v) !== ''));
}

// Approximate coordinates for the towns/areas our branches sit in. The
// `branches` table has no lat/long columns, so "nearest branch" detection
// matches these keywords against each branch's name/city/state/address
// client-side rather than doing real geocoding.
$cityCoords = [
    'kuala lumpur'  => [3.1390, 101.6869],
    'melawati'      => [3.2058, 101.7440],
    'petaling jaya' => [3.1073, 101.6067],
    'kajang'        => [2.9931, 101.7874],
    'puchong'       => [3.0219, 101.6169],
    'pandan indah'  => [3.1300, 101.7300],
    'ampang'        => [3.1500, 101.7600],
    'kota kinabalu' => [5.9804, 116.0735],
    'johor bahru'   => [1.4927, 103.7414],
];

/** Best-guess [lat, lng] for a branch by matching known area keywords, or null. */
function schedBranchCoords(array $branch, array $cityCoords): ?array {
    $haystack = mb_strtolower(implode(' ', array_filter([
        $branch['branch_name'] ?? '', $branch['city'] ?? '', $branch['state'] ?? '', $branch['address1'] ?? '',
    ])));
    foreach ($cityCoords as $keyword => $coords) {
        if ($haystack !== '' && strpos($haystack, $keyword) !== false) {
            return $coords;
        }
    }
    return null;
}
?>

<section class="pub-hero sched-hero">
    <h1>This Week's Class Schedule</h1>
    <p>Browse every ongoing class across our branches, updated live. Hover any class for full details, or find the branch nearest to you.</p>
</section>

<section class="pub-section sched-section" id="schedule">

    <?php if (empty($branches)): ?>
        <p style="text-align:center;color:var(--text-muted);padding:40px 0;">No active classes are scheduled right now. Check back soon.</p>
    <?php else: ?>

        <div class="sched-locate">
            <span id="schedLocateStatus">📍 Showing all branches — enable location to see the one nearest you.</span>
            <button type="button" id="schedLocateBtn" class="sched-locate-btn">Find branch nearest me</button>
        </div>

        <div class="branch-tabs" id="schedBranchTabs">
            <?php foreach ($branches as $b):
                $id = (int)$b['id'];
                $coords = schedBranchCoords($b, $cityCoords);
            ?>
                <button type="button"
                        class="branch-tab<?php echo $id === $activeBranchId ? ' active' : ''; ?>"
                        data-branch-id="<?php echo $id; ?>"
                        <?php if ($coords): ?>data-lat="<?php echo $coords[0]; ?>" data-lng="<?php echo $coords[1]; ?>"<?php endif; ?>>
                    <?php echo e($b['branch_name']); ?>
                    <span class="sched-near-badge" hidden>· near you</span>
                </button>
            <?php endforeach; ?>
        </div>

        <div class="sched-week-nav">
            <a href="?date=<?php echo e($prevWeek); ?>&amp;branch=<?php echo $activeBranchId; ?>" class="sched-week-link" data-weeklink>← Previous week</a>
            <div class="sched-week-label">
                <?php echo e(date('j M', strtotime($monday))); ?> – <?php echo e(date('j M Y', strtotime($sunday))); ?>
                <?php if ($isCurrentWeek): ?><span class="sched-week-current">This week</span><?php endif; ?>
            </div>
            <a href="?date=<?php echo e($nextWeek); ?>&amp;branch=<?php echo $activeBranchId; ?>" class="sched-week-link" data-weeklink>Next week →</a>
        </div>

        <?php foreach ($branches as $b):
            $id = (int)$b['id'];
            $dayData = $byBranch[$id];
            $hasAny = array_sum(array_map('count', $dayData)) > 0;
            $branchAddress = schedBranchAddress($b);
        ?>
            <div class="branch-schedule" data-branch-id="<?php echo $id; ?>" <?php echo $id === $activeBranchId ? '' : 'hidden'; ?>>
                <?php if ($branchAddress): ?>
                    <div class="sched-branch-address">📍 <?php echo e($b['branch_name']); ?> — <?php echo e($branchAddress); ?></div>
                <?php endif; ?>
                <?php if (!$hasAny): ?>
                    <p style="text-align:center;color:var(--text-muted);padding:32px 0;">No classes scheduled at <?php echo e($b['branch_name']); ?> this week.</p>
                <?php else: ?>
                    <div class="sched-week-grid">
                        <?php foreach ($days as $dayKey => $dayLabel): $daySessions = $dayData[$dayKey]; ?>
                            <div class="sched-day-col">
                                <div class="sched-day-head">
                                    <?php echo e($dayLabel); ?>
                                    <span class="sched-day-date"><?php echo e(date('j M', strtotime(getSessionDateForSelectedWeek($monday, $dayKey)))); ?></span>
                                </div>
                                <?php if (empty($daySessions)): ?>
                                    <div class="sched-day-empty">No classes</div>
                                <?php else: ?>
                                    <?php foreach ($daySessions as $s):
                                        $spotsKnown = $s['capacity'] !== null;
                                        $isFull = $spotsKnown && (int)$s['enrolled_count'] >= (int)$s['capacity'];
                                    ?>
                                        <div class="class-slot" tabindex="0">
                                            <div class="cs-time"><?php echo e(schedFmtTime($s['start_time'])); ?> – <?php echo e(schedFmtTime($s['end_time'])); ?></div>
                                            <div class="cs-name"><?php echo e($s['class_name']); ?></div>
                                            <?php if ($s['subject']): ?><div class="cs-subject"><?php echo e($s['subject']); ?></div><?php endif; ?>

                                            <div class="cs-meta">
                                                <span class="cs-avatar-wrap" title="<?php echo $s['teacher_name'] ? e($s['teacher_name']) : 'Teacher to be confirmed'; ?>">
                                                    <?php echo render_avatar($s['public_avatar_file'], $s['teacher_name'] ?: 'Teacher to be confirmed', 'cs-avatar' . ($s['teacher_name'] ? '' : ' cs-avatar-unassigned')); ?>
                                                </span>
                                                <?php if ($spotsKnown): ?>
                                                    <span class="cs-spots<?php echo $isFull ? ' full' : ''; ?>"><?php echo $isFull ? 'Full' : ((int)$s['enrolled_count'] . '/' . (int)$s['capacity']); ?></span>
                                                <?php endif; ?>
                                                <?php if ($s['is_online']): ?><span class="cs-online">Online</span><?php endif; ?>
                                            </div>

                                            <div class="class-slot-detail">
                                                <div class="csd-name"><?php echo e($s['class_name']); ?></div>
                                                <?php if ($s['subject']): ?><div class="csd-subject"><?php echo e($s['subject']); ?></div><?php endif; ?>
                                                <div class="csd-row">🕒 <?php echo e($dayLabel); ?>, <?php echo e(schedFmtTime($s['start_time'])); ?> – <?php echo e(schedFmtTime($s['end_time'])); ?></div>
                                                <div class="csd-row">👩‍🏫 <?php echo $s['teacher_name'] ? e($s['teacher_name']) : '<span class="muted-text">Teacher to be confirmed</span>'; ?></div>
                                                <div class="csd-row">📍 <?php echo e($b['branch_name']); ?><?php echo $s['is_online'] ? ' (Online)' : ''; ?><?php echo $branchAddress ? '<br><span class="muted-text">' . e($branchAddress) . '</span>' : ''; ?></div>
                                                <?php if ($spotsKnown): ?>
                                                    <div class="csd-row csd-spots<?php echo $isFull ? ' csd-full' : ''; ?>">
                                                        🎟️ <?php echo $isFull ? 'Class is full' : ((int)$s['enrolled_count'] . ' / ' . (int)$s['capacity'] . ' spots filled'); ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php // Once online enrolment is released this becomes a real link into the
                                                      // form, carrying the session so the class is pre-selected. Until then it
                                                      // stays a button that opens the WhatsApp "coming soon" modal below. ?>
                                                <?php if ($enrolOpen && !$isFull): ?>
                                                    <a class="csd-enroll-btn" href="<?php echo BASE_URL; ?>/modules/public/enroll.php?class_session_id=<?php echo (int)$s['class_session_id']; ?>">
                                                        Enroll Now
                                                    </a>
                                                <?php else: ?>
                                                    <button type="button" class="csd-enroll-btn" data-enroll-class="<?php echo e($s['class_name']); ?>" <?php echo $isFull ? 'disabled' : ''; ?>>
                                                        <?php echo $isFull ? 'Class Full' : 'Enroll Now'; ?>
                                                    </button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

    <?php endif; ?>
</section>

<section class="pub-cta-band">
    <h2>Ready to join a class?</h2>
    <?php if ($enrolOpen): ?>
        <p>Fill in the enrolment form and we’ll confirm your place and the fees before anything is charged.</p>
        <div class="pub-cta">
            <a class="pub-btn pub-btn-primary" href="<?php echo BASE_URL; ?>/modules/public/enroll.php">Enrol Online</a>
            <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">Or WhatsApp +60 16-622 8057</a>
        </div>
    <?php else: ?>
        <p>Online enrollment is launching soon. In the meantime, message us on WhatsApp to reserve your spot.</p>
        <div class="pub-cta">
            <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">WhatsApp +60 16-622 8057</a>
        </div>
    <?php endif; ?>
</section>

<?php if (!$enrolOpen): ?>
<!-- Enroll "coming soon" modal — only rendered while online enrolment is unreleased -->
<div class="sched-modal-backdrop" id="schedEnrollModal" hidden>
    <div class="sched-modal">
        <button type="button" class="sched-modal-close" id="schedModalClose" aria-label="Close">&times;</button>
        <h3>Online enrollment is on its way</h3>
        <p>We're not quite ready to take bookings for <strong id="schedModalClassName">this class</strong> online yet. Message us on WhatsApp and we'll reserve your spot right away.</p>
        <a class="pub-btn pub-btn-wa" href="https://wa.me/60166228057" target="_blank" rel="noopener">WhatsApp Us</a>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var tabs = Array.prototype.slice.call(document.querySelectorAll('#schedBranchTabs .branch-tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.branch-schedule'));
    var weekLinks = Array.prototype.slice.call(document.querySelectorAll('[data-weeklink]'));

    function setQueryParam(url, key, value) {
        var u = new URL(url, window.location.href);
        u.searchParams.set(key, value);
        return u.toString();
    }

    function activateBranch(id) {
        id = String(id);
        tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.branchId === id); });
        panels.forEach(function (p) { p.hidden = p.dataset.branchId !== id; });
        weekLinks.forEach(function (a) { a.href = setQueryParam(a.href, 'branch', id); });
        var url = setQueryParam(window.location.href, 'branch', id);
        window.history.replaceState(null, '', url);
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () { activateBranch(tab.dataset.branchId); });
    });

    // ─── Nearest-branch detection (progressive enhancement) ───────────
    var statusEl = document.getElementById('schedLocateStatus');
    var locateBtn = document.getElementById('schedLocateBtn');

    function haversineKm(lat1, lng1, lat2, lng2) {
        var R = 6371, dLat = (lat2 - lat1) * Math.PI / 180, dLng = (lng2 - lng1) * Math.PI / 180;
        var a = Math.sin(dLat / 2) ** 2 + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
        return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    }

    function findNearest(userLat, userLng) {
        var best = null, bestDist = Infinity;
        tabs.forEach(function (t) {
            if (!t.dataset.lat) return;
            var d = haversineKm(userLat, userLng, parseFloat(t.dataset.lat), parseFloat(t.dataset.lng));
            if (d < bestDist) { bestDist = d; best = t; }
        });
        return best;
    }

    function locateNearest() {
        if (!navigator.geolocation) {
            statusEl.textContent = '📍 Location isn\'t supported on this browser — showing all branches.';
            return;
        }
        statusEl.textContent = '📍 Detecting your nearest branch…';
        navigator.geolocation.getCurrentPosition(function (pos) {
            var nearest = findNearest(pos.coords.latitude, pos.coords.longitude);
            if (nearest) {
                tabs.forEach(function (t) { t.querySelector('.sched-near-badge').hidden = (t !== nearest); });
                activateBranch(nearest.dataset.branchId);
                statusEl.textContent = '📍 Showing classes nearest you: ' + nearest.textContent.replace('· near you', '').trim();
            } else {
                statusEl.textContent = '📍 Couldn\'t match a nearby branch — showing all branches.';
            }
        }, function () {
            statusEl.textContent = '📍 Location unavailable — showing all branches. Pick one below.';
        }, { timeout: 6000 });
    }

    locateBtn.addEventListener('click', locateNearest);

    // Only auto-detect if the visitor hasn't already picked a branch this pageview.
    if (!window.location.search.includes('branch=')) {
        locateNearest();
    }

    // Tap-to-toggle detail panel for touch devices (no :hover there).
    document.querySelectorAll('.class-slot').forEach(function (slot) {
        slot.addEventListener('click', function (e) {
            if (e.target.closest('.csd-enroll-btn')) return;
            slot.classList.toggle('open');
        });
    });

    // ─── Enroll "coming soon" modal ────────────────────────────────────
    // Absent once online enrolment is released: the buttons become real links
    // into the enrolment form, so there is no modal to wire up.
    var modal = document.getElementById('schedEnrollModal');
    var modalClassName = document.getElementById('schedModalClassName');

    if (modal && modalClassName) {
        document.querySelectorAll('.csd-enroll-btn').forEach(function (btn) {
            if (btn.disabled) return;
            btn.addEventListener('click', function () {
                modalClassName.textContent = btn.dataset.enrollClass || 'this class';
                modal.hidden = false;
            });
        });

        var closeModal = function () { modal.hidden = true; };
        document.getElementById('schedModalClose').addEventListener('click', closeModal);
        modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
    }
});
</script>

<?php require_once __DIR__ . '/../../includes/public-footer.php'; ?>
