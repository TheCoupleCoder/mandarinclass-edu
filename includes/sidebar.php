<?php
$currentRole = current_user_role();
$currentPage = basename($_SERVER['PHP_SELF']);
$isSuper     = $currentRole === ROLE_SUPER_ADMIN;
$isBranchAdmin = $currentRole === ROLE_BRANCH_ADMIN;

/**
 * Returns 'active' when the current request path contains $needle.
 * Path-substring match so it ignores any base-path prefix (e.g. /portal)
 * and highlights the menu item for every page within a module folder.
 */
if (!function_exists('nav_active')) {
    function nav_active(string $needle): string
    {
        return strpos($_SERVER['PHP_SELF'] ?? '', $needle) !== false ? 'active' : '';
    }
}

/** Build one menu <li>. $match defaults to $href (substring matched for highlight). */
if (!function_exists('nav_li')) {
    function nav_li(string $label, string $href, ?string $match = null): string
    {
        $cls = nav_active($match ?? $href);
        return '<li><a href="' . BASE_URL . $href . '" class="' . $cls . '">' . $label . '</a></li>';
    }
}

// ── Build the menu as labelled groups. Groups with no visible items (e.g. when a
//    feature flag hides every link inside) are skipped at render time. ───────────
$groups = []; // each: ['label' => string, 'items' => string[] of <li>]

if (is_admin_role($currentRole)) {

    // Flat, always-visible menu (portal redesign): nine task-based items, no
    // fold-out groups. Older pages stay reachable from the page they belong to
    // (e.g. Branches, Packages, Users, Audit, Backup now live under Settings).
    // The two "waiting for you" counts are cheap indexed COUNTs, branch-scoped.
    $navBadgeReg = 0;
    $navBadgeProof = 0;
    try {
        require_once __DIR__ . '/../config/database.php';
        $navPdo = (new Database())->connect();
        if (can('view', 'module_students')) {
            $navP = [];
            $navQ = $navPdo->prepare("SELECT COUNT(*) FROM enrolment_submissions WHERE status IN ('PAID', 'AMEND')" . branch_scope_sql('branch_id', $navP));
            $navQ->execute($navP);
            $navBadgeReg = (int)$navQ->fetchColumn();
        }
        if (can('view', 'module_billing')) {
            $navP = [];
            $navQ = $navPdo->prepare("SELECT COUNT(*) FROM payment_proofs pp WHERE pp.status = 'PENDING'" . branch_scope_student_sql('pp.student_id', $navP));
            $navQ->execute($navP);
            $navBadgeProof = (int)$navQ->fetchColumn();
        }
    } catch (Throwable $e) {
        // A missing table on an older install must never break the menu.
    }
    $navBadge = static fn(int $n): string => $n > 0 ? ' <span class="rd-badge">' . $n . '</span>' : '';

    if ($isBranchAdmin) {
        // Simplified branch admin menu: six task-based items. Everything used
        // less often (registrations list, class timetable, reports, prices,
        // branch details, feedback, profile) lives on the "More" page.
        $u = static fn(string $p): string => BASE_URL . $p;
        $main = [nav_li('Home', '/modules/admin/dashboard.php')];
        if (can('view', 'module_students')) {
            $stActive = nav_active('/modules/admin/students/') ?: nav_active('/modules/admin/enrolments/');
            $main[] = '<li><a href="' . $u('/modules/admin/students/index.php') . '" class="rd-nav ' . $stActive . '">Students' . $navBadge($navBadgeReg) . '</a></li>';
        }
        if (can('view', 'module_attendance')) {
            $main[] = nav_li('Classes &amp; attendance', '/modules/admin/attendance/index.php', '/modules/admin/attendance/');
        }
        if (can('view', 'module_billing')) {
            $payActive = nav_active('/modules/admin/billing/') ?: nav_active('/modules/admin/packages/credit');
            $main[] = '<li><a href="' . $u('/modules/admin/billing/index.php') . '" class="rd-nav ' . $payActive . '">Payments' . $navBadge($navBadgeProof) . '</a></li>';
        }
        if (can('view', 'module_teachers')) {
            $main[] = nav_li('Teachers', '/modules/admin/teachers/index.php', '/modules/admin/teachers/');
        }
        $moreActive = nav_active('/modules/admin/more.php') ?: nav_active('/modules/admin/classes/') ?: nav_active('/modules/admin/online-classes/')
            ?: nav_active('/modules/admin/reports/') ?: nav_active('/modules/admin/settings/') ?: nav_active('/modules/admin/branches/')
            ?: nav_active('/modules/admin/packages/index.php') ?: nav_active('/modules/admin/packages/fees.php') ?: nav_active('/modules/admin/users/') ?: nav_active('/modules/admin/audit/')
            ?: nav_active('/modules/account/');
        $main[] = '<li><a href="' . $u('/modules/admin/more.php') . '" class="' . $moreActive . '">More</a></li>';
        $groups[] = ['label' => '', 'items' => $main];
    }

    if (!$isBranchAdmin) {
    $main = [nav_li('Today', '/modules/admin/dashboard.php')];
    if (can('view', 'module_students')) {
        $main[] = '<li><a href="' . BASE_URL . '/modules/admin/students/index.php" class="rd-nav ' . nav_active('/modules/admin/students/') . '">Students</a></li>';
        $main[] = '<li><a href="' . BASE_URL . '/modules/admin/enrolments/index.php" class="rd-nav ' . nav_active('/modules/admin/enrolments/') . '">Registrations' . $navBadge($navBadgeReg) . '</a></li>';
    }
    if (can('view', 'module_classes')) {
        $clsActive = nav_active('/modules/admin/classes/') ?: nav_active('/modules/admin/online-classes/');
        $main[] = '<li><a href="' . BASE_URL . '/modules/admin/classes/index.php" class="' . $clsActive . '">Classes</a></li>';
    }
    if (can('view', 'module_attendance')) $main[] = nav_li('Attendance', '/modules/admin/attendance/index.php', '/modules/admin/attendance/');
    if (can('view', 'module_teachers')) {
        // Badge = public teacher applications awaiting review; ADMIN / SUPER_ADMIN only.
        $navBadgeApps = 0;
        if (isset($navPdo) && in_array($currentRole, [ROLE_SUPER_ADMIN, ROLE_ADMIN], true)) {
            try {
                $navBadgeApps = (int)$navPdo->query("SELECT COUNT(*) FROM teacher_applications WHERE status = 'NEW'")->fetchColumn();
            } catch (Throwable $e) {
                // Table not created yet on this install.
            }
        }
        $main[] = nav_li('Teachers' . $navBadge($navBadgeApps), '/modules/admin/teachers/index.php', '/modules/admin/teachers/');
    }
    if (can('view', 'module_billing')) {
        $payActive = nav_active('/modules/admin/billing/') ?: nav_active('/modules/admin/packages/credit');
        $main[] = '<li><a href="' . BASE_URL . '/modules/admin/billing/index.php" class="rd-nav ' . $payActive . '">Payments' . $navBadge($navBadgeProof) . '</a></li>';
    }
    if (can('view', 'module_reports')) $main[] = nav_li('Reports', '/modules/admin/reports/index.php', '/modules/admin/reports/');

    $hasSettings = can('view', 'module_branches') || can('view', 'module_packages') || can('view', 'module_users')
        || can('view', 'module_audit') || !$isBranchAdmin;
    if ($hasSettings) {
        $setActive = nav_active('/modules/admin/settings/') ?: nav_active('/modules/admin/branches/')
            ?: nav_active('/modules/admin/packages/index.php') ?: nav_active('/modules/admin/packages/programmes.php')
            ?: nav_active('/modules/admin/packages/levels.php') ?: nav_active('/modules/admin/packages/fees.php')
            ?: nav_active('/modules/admin/packages/create.php') ?: nav_active('/modules/admin/packages/edit.php')
            ?: nav_active('/modules/admin/users/') ?: nav_active('/modules/admin/audit/') ?: nav_active('/modules/admin/security/')
            ?: nav_active('/modules/admin/backup/') ?: nav_active('/modules/admin/staging/') ?: nav_active('/modules/admin/features/') ?: nav_active('/modules/admin/email-test.php')
            ?: nav_active('/modules/admin/time-travel.php');
        $main[] = '<li><a href="' . BASE_URL . '/modules/admin/settings/index.php" class="' . $setActive . '">Settings</a></li>';
    }
    $groups[] = ['label' => '', 'items' => $main];
    } // end !$isBranchAdmin

} elseif ($currentRole === ROLE_TEACHER) {

    // Flat teacher menu (portal redesign). "My classes" covers in-person and
    // online classes; the old "My Availability" page now lives inside it.
    $teach = [nav_li('Dashboard', '/modules/teacher/dashboard.php')];
    if (can('view', 'module_classes')) {
        $tcActive = nav_active('/modules/teacher/classes/') ?: nav_active('/modules/teacher/availability/');
        $teach[] = '<li><a href="' . BASE_URL . '/modules/teacher/classes/index.php" class="' . $tcActive . '">My classes</a></li>';
    }
    if (can('view', 'module_attendance')) $teach[] = nav_li('Attendance', '/modules/admin/attendance/index.php', '/modules/admin/attendance/');
    $teach[] = nav_li('My hours', '/modules/teacher/hours.php');
    if (can('view', 'module_students')) $teach[] = nav_li('Students', '/modules/admin/students/index.php', '/modules/admin/students/');
    $groups[] = ['label' => '', 'items' => $teach];

} elseif ($currentRole === ROLE_STUDENT) {

    $groups[] = ['label' => '', 'items' => [
        nav_li('Dashboard', '/modules/student/dashboard.php'),
    ]];

    $learn = [];
    if (can('view', 'module_classes'))        $learn[] = nav_li('My Classes', '/modules/student/classes/index.php', '/modules/student/classes/');
    if (can('view', 'module_online_classes')) $learn[] = nav_li('Online Classes', '/modules/student/online-classes/index.php', '/modules/student/online-classes/');
    if (can('view', 'module_billing'))        $learn[] = nav_li('Payment History', '/modules/student/payments/index.php', '/modules/student/payments/');
    $groups[] = ['label' => 'My Learning', 'items' => $learn];
}

// Portal switcher (permission redesign, phase 4): only for people who hold
// roles in more than one portal, e.g. a teacher who also works the front desk.
$switchPortals = function_exists('access_switchable_portals') ? access_switchable_portals() : [];
if (count($switchPortals) > 1) {
    $portalNames = ['office' => 'Office', 'teacher' => 'Teaching', 'student' => 'Learning'];
    $here = $_SESSION['access_portal'] ?? '';
    $items = [];
    foreach ($switchPortals as $sp) {
        if ($sp === $here) {
            $items[] = '<li><a href="#" class="active" aria-current="true" onclick="return false;">' . e($portalNames[$sp]) . ' (now)</a></li>';
            continue;
        }
        $items[] = '<li><form method="post" action="' . BASE_URL . '/modules/account/switch-portal.php" style="margin:0;">'
            . '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">'
            . '<button type="submit" name="portal" value="' . e($sp) . '" class="sidebar-switch-btn" '
            . 'style="all:unset;box-sizing:border-box;cursor:pointer;display:flex;width:100%;padding:12px 14px;color:#d8cabb;font-size:14px;font-weight:500;border-radius:var(--radius-sm);">Switch to ' . e($portalNames[$sp]) . '</button>'
            . '</form></li>';
    }
    $groups[] = ['label' => 'Portal', 'items' => $items];
}

// Account group — always last. Staff get it flat (My profile covers editing
// details and the password); students keep their original grouped menu.
if ($currentRole === ROLE_STUDENT) {
    $groups[] = ['label' => 'Account', 'items' => [
        nav_li('My Profile', '/modules/account/profile.php'),
        nav_li('Change Password', '/modules/account/change-password.php'),
        '<li><a href="' . BASE_URL . '/logout.php">Logout</a></li>',
    ]];
} elseif ($isBranchAdmin) {
    // Feedback and My profile are on the "More" page for a branch admin.
    $groups[] = ['label' => '', 'items' => [
        '<li class="rd-nav-sep"></li>',
        '<li><a href="' . BASE_URL . '/logout.php">Log out</a></li>',
    ]];
} else {
    $profActive = nav_active('/modules/account/feedback.php') ? '' : nav_active('/modules/account/');
    $groups[] = ['label' => '', 'items' => [
        '<li class="rd-nav-sep"></li>',
        nav_li('Feedback', '/modules/account/feedback.php'),
        '<li><a href="' . BASE_URL . '/modules/account/profile.php" class="' . $profActive . '">My profile</a></li>',
        '<li><a href="' . BASE_URL . '/logout.php">Log out</a></li>',
    ]];
}
?>

<button class="sidebar-toggle" id="sidebarToggle" aria-label="Open menu">
    <span></span><span></span><span></span>
</button>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="sidebar" id="appSidebar">
    <button class="sidebar-close" id="sidebarClose" aria-label="Close menu">&times;</button>

    <div class="sidebar-logo">
        <h2>EDU Mandarin (KL) 吉隆坡卓越汉语</h2>
        <p>
            <?php echo e((function_exists('access_acting_role_name') ? access_acting_role_name() : null) ?? role_label((string)$currentRole)); ?>
            <?php if ($isBranchAdmin): ?>
                <?php $scopeName = current_branch_name(); ?>
                <br><span class="sidebar-branch-scope"><?php echo e($scopeName ?? 'No branch assigned'); ?></span>
            <?php endif; ?>
        </p>
    </div>

    <ul class="sidebar-menu">
        <?php foreach ($groups as $group): ?>
            <?php
            // Roles & permissions: drop any menu link whose page this person
            // can't open, so the menu never offers what the page refuses.
            $items = array_filter($group['items'], static function ($li) {
                if (!$li) {
                    return false;
                }
                return !preg_match('/<a\s[^>]*href="([^"#]+)"/', $li, $m) || can_open(html_entity_decode($m[1]));
            });
            ?>
            <?php if (empty($items)) continue; ?>
            <?php if ($group['label'] === ''): ?>
                <?php echo implode("\n            ", $items); ?>
            <?php else: ?>
                <?php $sectionOpen = strpos(implode('', $items), 'class="active"') !== false; ?>
                <li class="sidebar-section-wrap">
                    <details class="sidebar-section" data-section="<?php echo e($group['label']); ?>"<?php echo $sectionOpen ? ' open' : ''; ?>>
                        <summary class="sidebar-group"><?php echo e($group['label']); ?></summary>
                        <ul class="sidebar-sublist">
                            <?php echo implode("\n                            ", $items); ?>
                        </ul>
                    </details>
                </li>
            <?php endif; ?>
        <?php endforeach; ?>

        <li class="sidebar-a11y">
            <div class="a11y-title">Text size</div>
            <div class="a11y-row">
                <button type="button" class="a11y-s1" onclick="uiSetTextSize('normal')" aria-label="Normal text size">A</button>
                <button type="button" class="a11y-s2" onclick="uiSetTextSize('large')" aria-label="Large text size">A+</button>
                <button type="button" class="a11y-s3" onclick="uiSetTextSize('xlarge')" aria-label="Extra large text size">A++</button>
            </div>
            <button type="button" onclick="uiToggleContrast()">High contrast</button>
        </li>
    </ul>
</aside>

<script>
(function () {
    var body     = document.body;
    var toggle   = document.getElementById('sidebarToggle');
    var closeBtn = document.getElementById('sidebarClose');
    var backdrop = document.getElementById('sidebarBackdrop');

    function openMenu()  { body.classList.add('sidebar-open'); }
    function closeMenu() { body.classList.remove('sidebar-open'); }

    if (toggle)   toggle.addEventListener('click', openMenu);
    if (closeBtn) closeBtn.addEventListener('click', closeMenu);
    if (backdrop) backdrop.addEventListener('click', closeMenu);

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeMenu();
    });

    // Reset state if resized back to desktop
    window.addEventListener('resize', function () {
        if (window.innerWidth > 900) closeMenu();
    });
})();

// Accessibility: text size & high contrast (persisted in a cookie for 1 year)
function uiSetCookie(name, value) {
    document.cookie = name + '=' + value + ';path=/;max-age=31536000;samesite=Lax';
}
function uiSetTextSize(size) {
    document.body.classList.remove('ui-large', 'ui-xlarge');
    if (size === 'large')  document.body.classList.add('ui-large');
    if (size === 'xlarge') document.body.classList.add('ui-xlarge');
    uiSetCookie('ui_textsize', size);
}
function uiToggleContrast() {
    var on = document.body.classList.toggle('ui-contrast');
    uiSetCookie('ui_contrast', on ? '1' : '0');
}
</script>
