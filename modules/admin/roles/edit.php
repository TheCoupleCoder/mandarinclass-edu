<?php
/**
 * Settings → Roles & permissions → one role (new or existing).
 * The role is shown as a plain tick list of tasks. Behind the scenes each
 * area still has one level (None / View / Edit / Full) plus extra ticks:
 * "See X" = View, "Add and change X" = Edit, "Delete X" = Full, and a tick
 * that needs a level raises the area to it (see the POST block below).
 * Owner is shown read-only. No escalation: see access_escalation_problems().
 */
$pageTitle = 'Edit role';
require_once __DIR__ . '/../../../includes/header.php';

access_require_roles_editor();

$pdo = (new Database())->connect();
access_bootstrap($pdo);

$id = (int)($_GET['id'] ?? 0);
$role = $id ? access_load_role($pdo, $id) : null;
if (($id && !$role) || ($role && $role['portal'] === 'none')) {
    // Roles with no portal (Parent) have nothing to set.
    redirect('modules/admin/roles/index.php');
}
$isNew = !$role;
$locked = $role && (int)$role['is_owner'] === 1;
$builtin = $role && (int)$role['is_builtin'] === 1;
$rank = ['none' => 0, 'view' => 1, 'edit' => 2, 'full' => 3];

$errors = [];
$form = [
    'name'        => $role['name'] ?? '',
    'description' => $role['description'] ?? '',
    'portal'      => $role['portal'] ?? 'office',
    'branch_rule' => $role['branch_rule'] ?? 'all',
    'levels'      => $role['areas'] ?? [],
    'ticks'       => $role['actions'] ?? [],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$locked) {
    enforce_csrf_protection();
    // Turn the ticked tasks back into a level per area plus ticks.
    $levels = [];
    $ticks = [];
    $acts = access_actions();
    $raise = function (string $area, string $lv) use (&$levels, $rank) {
        if ($rank[$lv] > $rank[$levels[$area] ?? 'none']) {
            $levels[$area] = $lv;
        }
    };
    foreach ((array)($_POST['can'] ?? []) as $c) {
        $c = (string)$c;
        if (isset($acts[$c])) {
            $ticks[] = $c;
            if ($acts[$c]['min']) {
                $raise($acts[$c]['area'], $acts[$c]['min']);
            }
        } elseif (preg_match('/^([a-z_]+):(view|edit|full)$/', $c, $m) && isset(access_areas()[$m[1]])) {
            $raise($m[1], $m[2]);
        }
    }
    // Bills "Full" has no task of its own (it only allows the delete tick):
    // keep it when the role had it and still has "Make bills and take payments".
    if (($form['levels']['billing'] ?? '') === 'full' && ($levels['billing'] ?? '') === 'edit') {
        $levels['billing'] = 'full';
    }
    $in = [
        'name'        => $_POST['name'] ?? '',
        'description' => $_POST['description'] ?? '',
        'portal'      => $_POST['portal'] ?? 'office',
        'branch_rule' => $_POST['branch_rule'] ?? 'all',
        'levels'      => $levels,
        'ticks'       => $ticks,
    ];
    [$savedId, $errors] = access_save_role($pdo, $isNew ? null : $id, $in);
    if ($savedId) {
        flash_set('success', $isNew ? 'Role created.' : 'Role saved.');
        redirect('modules/admin/roles/edit.php?id=' . $savedId);
    }
    $form = array_merge($form, $in);
    if ($builtin) {
        $form['portal'] = $role['portal'];
    }
}

// Plain words for each level of each area. null = not shown as its own task
// (Bills: "Full" only exists to allow the delete tick below it).
$taskWords = [
    'students'      => ['view' => 'See students', 'edit' => 'Add and change students', 'full' => 'Delete students'],
    'registrations' => ['view' => 'See registrations', 'edit' => 'Work on registrations'],
    'teachers'      => ['view' => 'See teachers', 'edit' => 'Add and change teachers', 'full' => 'Delete teachers'],
    'hiring'        => ['view' => 'See job applications'],
    'users'         => ['view' => 'See user accounts', 'edit' => 'Add and change user accounts', 'full' => 'Delete user accounts'],
    'classes'       => ['view' => 'See classes', 'edit' => 'Set up and change classes', 'full' => 'Delete classes'],
    'attendance'    => ['view' => 'See class dates and attendance', 'edit' => 'Mark attendance, add students and teachers to a class date', 'full' => 'Clear attendance'],
    'billing'       => ['view' => 'See bills and payments', 'edit' => 'Make bills and take payments', 'full' => null],
    'prices'        => ['view' => 'See packages and prices', 'edit' => 'Change packages and prices', 'full' => 'Delete packages'],
    'reports'       => ['view' => 'Open attendance and student reports'],
    'setup'         => ['view' => 'See branches', 'edit' => 'Change branches and teaching rules', 'full' => 'Delete branches'],
    'audit'         => ['view' => 'See the activity log'],
    'my_teaching'   => ['view' => 'See their classes and hours', 'edit' => 'Take attendance, check in, run online classes', 'full' => 'Delete their online classes'],
    'my_learning'   => ['view' => 'See their classes and bills', 'edit' => 'Book classes and upload payment proofs'],
];
// Tick names read as tasks in the list.
$tickWords = [
    'users.manage_roles'   => 'Change roles and give roles to people',
    'reports.money'        => 'Open money reports',
    'reports.pay'          => 'Open teacher pay reports',
    'system.switches'      => 'Turn features on and off',
    'system.backup'        => 'Make and download backups',
    'system.email'         => 'Set up and test email',
    'system.security'      => 'See website security',
    'my_teaching.students' => 'See students at their branches',
];
$areaTitle = ['billing' => 'Bills & payments', 'system' => 'Owner tools', 'my_teaching' => 'Teaching', 'my_learning' => 'Learning'];
$taskGroups = [
    'office' => [
        'People'             => ['students', 'registrations', 'teachers', 'hiring', 'users'],
        'Classes'            => ['classes', 'attendance'],
        'Money'              => ['billing', 'prices', 'reports'],
        'Running the centre' => ['setup', 'audit', 'system'],
    ],
    'teacher' => ['Teacher portal' => ['my_teaching']],
    'student' => ['Student portal' => ['my_learning']],
];
$whoFor = [
    'office'  => ['Office staff', 'They use the office screens (students, classes, payments…).'],
    'teacher' => ['Teachers', 'They use the teacher portal, at the branches on their teacher profile.'],
    'student' => ['Students', 'They use the student portal and only see their own classes and bills.'],
];

/**
 * The tasks of one area, in order: each level, each tick placed after the
 * level it needs. 'needs' = the task that must be ticked first.
 */
function role_tasks(string $ak, array $ad, array $taskWords, array $tickWords): array
{
    $tasks = [];
    $shown = []; // level => key of the shown level task
    $lastShown = null;
    foreach ([null, 'view', 'edit', 'full'] as $lv) {
        if ($lv !== null && in_array($lv, $ad['levels'], true) && ($taskWords[$ak][$lv] ?? null) !== null) {
            $key = $ak . ':' . $lv;
            $tasks[] = ['key' => $key, 'label' => $taskWords[$ak][$lv], 'needs' => $lastShown, 'level' => $lv];
            $lastShown = $key;
        }
        if ($lv !== null) {
            $shown[$lv] = $lastShown;
        }
        foreach ($ad['actions'] as $tk => [$tl, $tmin]) {
            if ($tmin === $lv) {
                $tasks[] = ['key' => $tk, 'label' => $tickWords[$tk] ?? $tl, 'needs' => $lv === null ? null : $shown[$lv], 'level' => null];
            }
        }
    }
    return $tasks;
}

$roleAreas = access_areas();
$userCount = 0;
if ($role) {
    foreach (access_list_roles($pdo) as $r) {
        if ((int)$r['id'] === $id) {
            $userCount = (int)$r['user_count'];
        }
    }
}
$rollout = access_rollout_state();
$dis = $locked ? 'disabled' : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<style>
.rt-wrap { max-width:1100px; }
.rt-h { font:700 18px 'Inter',Arial,sans-serif; margin:0; }
.rt-sub { color:var(--text-muted); font-size:14px; margin:2px 0 0; }
.rt-choice { display:flex; flex-direction:column; gap:8px; }
.rt-choice label { display:flex; gap:10px; align-items:flex-start; padding:10px 12px; border:1px solid var(--border-light);
                   border-radius:10px; cursor:pointer; background:#fff; }
.rt-choice input { margin-top:3px; accent-color:var(--primary); width:17px; height:17px; flex:none; }
.rt-choice label:has(input:checked) { border-color:var(--primary); background:rgba(140,60,20,.05); }
.rt-choice small { display:block; color:var(--text-muted); font-size:13px; font-weight:400; }
.rt-fixed { padding:10px 12px; border-radius:10px; background:rgba(140,60,20,.05); }
.rt-group-title { font:700 13px 'Inter',Arial,sans-serif; text-transform:uppercase; letter-spacing:.06em; color:var(--primary); margin:4px 0 0; }
.rt-areas { display:grid; grid-template-columns:repeat(auto-fill, minmax(280px, 1fr)); gap:12px; }
.rt-area { border:1px solid var(--border-light); border-radius:12px; padding:12px 14px 8px; background:#fff; }
.rt-area h3 { margin:0 0 4px; font:700 15px 'Inter',Arial,sans-serif; }
.rt-toggle { all:unset; box-sizing:border-box; width:100%; display:flex; gap:8px; align-items:baseline; cursor:default; }
.rt-toggle .rt-name { flex:1; }
.rt-toggle [data-area-count] { font:400 12px 'Inter',Arial,sans-serif; color:var(--text-muted); }
.rt-chev { display:none; }
.rt-task { display:flex; gap:10px; align-items:flex-start; padding:7px 0; cursor:pointer; font-size:14px; line-height:1.35;
 }
.rt-task:first-of-type { border-top:none; }
.rt-task input { width:18px; height:18px; margin:0; flex:none; accent-color:var(--primary); cursor:pointer; }
.rt-task.is-sub { padding-left:22px; }
.rt-task.is-off { color:var(--text-muted); }
.rt-savebar { position:sticky; bottom:0; z-index:5; display:flex; flex-wrap:wrap; gap:10px; align-items:center;
              padding:12px 16px; background:var(--card-bg,#fffaf3); border:1px solid var(--border-light); border-radius:12px;
              box-shadow:0 -4px 14px rgba(44,22,13,.08); }
.rt-savebar .rt-count { color:var(--text-muted); font-size:14px; margin-right:auto; }
.rt-pages summary { cursor:pointer; font-weight:600; }
.rt-pages h4 { margin:12px 0 4px; font-size:12px; text-transform:uppercase; letter-spacing:.05em; color:var(--text-muted); }
.rt-pages ul { margin:0; padding-left:18px; font-size:14px; line-height:1.55; columns:2 260px; }
@media (max-width: 768px) {
    .rt-areas { grid-template-columns:1fr; }
    /* Each area folds to one line (name + "2 of 5"); tap to open it. */
    .rt-area { padding:0; }
    .rt-area h3 { margin:0; }
    .rt-toggle { cursor:pointer; padding:14px; min-height:48px; align-items:center; }
    .rt-toggle:focus-visible { outline:2px solid var(--primary); border-radius:12px; }
    .rt-chev { display:inline-block; font-size:20px; line-height:1; color:var(--text-muted); transition:transform .15s; }
    .rt-area.is-open .rt-chev { transform:rotate(90deg); }
    .rt-area:not(.is-open) .rt-task { display:none; }
    .rt-area.is-open { padding-bottom:6px; }
    .rt-area .rt-task { margin:0 14px; }
    .rt-areas { gap:8px; }
    .rt-choice label { padding:9px 10px; }
    .rt-savebar { flex-wrap:nowrap; gap:8px; padding:8px 10px; border-radius:12px 12px 0 0; margin:0 -4px; }
    .rt-savebar .rt-count { font-size:13px; line-height:1.25; }
    .rt-savebar .rd-btn { padding-left:14px; padding-right:14px; }
}
</style>
<main class="main-content">
    <div class="topbar">
        <h1><?php echo $isNew ? 'New role' : e($role['name']); ?></h1>
        <div class="user-info"><a href="<?php echo BASE_URL; ?>/modules/admin/roles/index.php">← All roles</a></div>
    </div>
    <div class="page-content rd-stack rt-wrap">
        <?php flash_render(); ?>
        <?php foreach ($errors as $err): ?><div class="alert-error"><?php echo e($err); ?></div><?php endforeach; ?>
        <?php if ($locked): ?>
            <div class="rd-card">The <strong>Owner</strong> can do everything at every branch. This role can't be changed.</div>
        <?php elseif ($rollout !== 'on'): ?>
            <div class="rd-card" style="border-left:4px solid var(--rd-warn-fg);">
                <strong>Not fully switched on yet.</strong>
                <span class="rd-muted">Some areas still use the old permission table, so a change here may not take effect yet.
                See <a href="<?php echo BASE_URL; ?>/modules/admin/roles/index.php#switch-over">Switch-over</a>.</span>
            </div>
        <?php endif; ?>

        <form method="post" id="roleForm" class="rd-stack">
            <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">

            <div class="rd-card rd-stack">
                <div>
                    <h2 class="rt-h">About this role</h2>
                    <?php if (!$isNew): ?><p class="rt-sub"><?php echo $userCount; ?> <?php echo $userCount === 1 ? 'person has' : 'people have'; ?> this role.</p><?php endif; ?>
                </div>
                <div class="rd-grid">
                    <div class="rd-field">
                        <label for="rName">Name</label>
                        <input id="rName" class="rd-input" name="name" maxlength="80" required placeholder="e.g. Front desk"
                               value="<?php echo e($form['name']); ?>" <?php echo $dis; ?>>
                    </div>
                    <div class="rd-field">
                        <label for="rDesc">Short description <span class="rd-muted rd-small">(optional)</span></label>
                        <input id="rDesc" class="rd-input" name="description" maxlength="255" placeholder="e.g. Signs up students and takes payments"
                               value="<?php echo e($form['description']); ?>" <?php echo $dis; ?>>
                    </div>
                </div>

                <div class="rd-grid">
                    <div class="rd-field">
                        <span class="rd-label">Who is it for?</span>
                        <?php if ($isNew): ?>
                            <div class="rt-choice">
                                <?php foreach ($whoFor as $pk => [$pl, $ph]): ?>
                                    <label><input type="radio" name="portal" value="<?php echo $pk; ?>" <?php echo $form['portal'] === $pk ? 'checked' : ''; ?>>
                                        <span><?php echo e($pl); ?><small><?php echo e($ph); ?></small></span></label>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <input type="hidden" name="portal" value="<?php echo e($form['portal']); ?>">
                            <div class="rt-fixed"><?php echo e($whoFor[$form['portal']][0]); ?>
                                <small class="rd-muted" style="display:block;"><?php echo e($whoFor[$form['portal']][1]); ?></small></div>
                        <?php endif; ?>
                    </div>

                    <div class="rd-field" id="branchRuleField" <?php echo $form['portal'] !== 'office' ? 'hidden' : ''; ?>>
                        <span class="rd-label">Which branches?</span>
                        <?php if ($builtin || $locked): ?>
                            <div class="rt-fixed"><?php echo $form['branch_rule'] === 'all' ? 'Every branch' : 'Only one branch'; ?>
                                <small class="rd-muted" style="display:block;"><?php echo $form['branch_rule'] === 'all'
                                    ? 'They see and work on every branch.'
                                    : 'You pick the branch when you give someone this role.'; ?></small></div>
                        <?php else: ?>
                            <div class="rt-choice">
                                <label><input type="radio" name="branch_rule" value="all" <?php echo $form['branch_rule'] !== 'chosen' ? 'checked' : ''; ?>>
                                    <span>Every branch<small>They see and work on every branch.</small></span></label>
                                <label><input type="radio" name="branch_rule" value="chosen" <?php echo $form['branch_rule'] === 'chosen' ? 'checked' : ''; ?>>
                                    <span>Only one branch<small>You pick the branch when you give someone this role.</small></span></label>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php foreach ($taskGroups as $portal => $pGroups): ?>
            <div class="rd-card rd-stack" data-portal-areas="<?php echo e($portal); ?>" <?php echo $form['portal'] !== $portal ? 'hidden' : ''; ?>>
                <div>
                    <h2 class="rt-h">What can they do?</h2>
                    <p class="rt-sub">Tick everything this role may do. Ticking something also ticks what it needs (you can't delete what you can't see).</p>
                </div>
                <?php foreach ($pGroups as $gName => $keys): ?>
                    <?php if (count($pGroups) > 1): ?><div class="rt-group-title"><?php echo e($gName); ?></div><?php endif; ?>
                    <div class="rt-areas">
                    <?php foreach ($keys as $ak):
                        if (!isset($roleAreas[$ak])) continue;
                        $ad = $roleAreas[$ak];
                        $cur = $locked ? 'full' : ($form['levels'][$ak] ?? 'none'); ?>
                        <fieldset class="rt-area" data-area="<?php echo e($ak); ?>" style="margin:0;">
                            <h3><button type="button" class="rt-toggle" aria-expanded="false">
                                <span class="rt-name"><?php echo e($areaTitle[$ak] ?? $ad['label']); ?></span>
                                <span data-area-count></span><span class="rt-chev" aria-hidden="true">›</span>
                            </button></h3>
                            <?php foreach (role_tasks($ak, $ad, $taskWords, $tickWords) as $t):
                                $on = $locked
                                    || ($t['level'] !== null ? $rank[$cur] >= $rank[$t['level']] : in_array($t['key'], $form['ticks'], true));
                                $ownerOnly = $t['key'] === 'system.time_travel'; ?>
                                <label class="rt-task <?php echo $t['level'] === null && $t['needs'] ? 'is-sub' : ''; ?>">
                                    <input type="checkbox" name="can[]" value="<?php echo e($t['key']); ?>"
                                           data-needs="<?php echo e((string)$t['needs']); ?>"
                                           <?php echo $on ? 'checked' : ''; ?> <?php echo ($locked || $ownerOnly) ? 'disabled' : ''; ?>>
                                    <span><?php echo e($t['label']); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>

            <details class="rd-card rt-pages">
                <summary id="pvCount">Check: every page this role can open</summary>
                <div class="rd-muted rd-small" style="margin-top:4px;">Sign-in, My account and the public website are open to everyone and not listed.</div>
                <div id="pvList"></div>
            </details>

            <?php if (!$locked): ?>
            <div class="rt-savebar">
                <span class="rt-count" id="tickCount"></span>
                <a class="rd-btn rd-btn-ghost" href="<?php echo BASE_URL; ?>/modules/admin/roles/index.php">Cancel</a>
                <button type="submit" class="rd-btn rd-btn-primary"><?php echo $isNew ? 'Create role' : 'Save'; ?></button>
            </div>
            <?php endif; ?>
        </form>
    </div>
<script>
(function () {
    var data = <?php echo json_encode(access_preview_payload(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var rank = { none: 0, view: 1, edit: 2, full: 3 };
    var form = document.getElementById('roleForm');

    function portal() {
        var p = form.querySelector('[name="portal"]:checked') || form.querySelector('[name="portal"]');
        return p ? p.value : 'office';
    }
    function boxes() {
        return form.querySelectorAll('[data-portal-areas="' + portal() + '"] input[name="can[]"]');
    }
    function byKey(k) {
        return form.querySelector('[data-portal-areas="' + portal() + '"] input[name="can[]"][value="' + k + '"]');
    }

    // Same rule as the server: a ticked level task or a tick raises its area.
    function state() {
        var levels = {}, ticks = {};
        function raise(a, lv) { if (rank[lv] > rank[levels[a] || 'none']) levels[a] = lv; }
        boxes().forEach(function (c) {
            if (!c.checked) return;
            var k = c.value;
            if (data.actions[k]) { ticks[k] = true; if (data.actions[k].min) raise(data.actions[k].area, data.actions[k].min); }
            else { var p = k.split(':'); raise(p[0], p[1]); }
        });
        return { portal: portal(), levels: levels, ticks: ticks };
    }

    function met(tok, s) {
        if (tok === 'open') return true;
        if (tok.charAt(0) === '@') {
            var key = tok.slice(1), a = data.actions[key];
            if (!a || !s.ticks[key]) return false;
            return a.min === null || (rank[s.levels[a.area] || 'none'] >= rank[a.min]);
        }
        var parts = tok.split(':');
        if (parts[0] === 'portal') return s.portal === parts[1];
        return (rank[s.levels[parts[0]] || 'none'] >= rank[parts[1]]);
    }

    function render() {
        var s = state(), on = 0, all = 0;
        form.querySelectorAll('[data-portal-areas="' + s.portal + '"] .rt-area').forEach(function (f) {
            var c = f.querySelectorAll('input[name="can[]"]'), n = 0;
            c.forEach(function (i) { if (i.checked) n++; i.closest('.rt-task').classList.toggle('is-off', !i.checked); });
            on += n; all += c.length;
            f.querySelector('[data-area-count]').textContent = n + ' of ' + c.length;
        });
        var tc = document.getElementById('tickCount');
        if (tc) tc.textContent = on + ' of ' + all + ' things ticked';

        var groups = {}, order = [], total = 0;
        data.pages.forEach(function (p) {
            for (var i = 0; i < p.any.length; i++) {
                var tok = p.any[i];
                if (!met(tok, s)) continue;
                if (tok === 'open') return;
                var g = tok.indexOf('portal:') === 0 ? 'Dashboard & menus'
                    : (tok.charAt(0) === '@' ? data.areas[data.actions[tok.slice(1)].area].label : data.areas[tok.split(':')[0]].label);
                if (!groups[g]) { groups[g] = []; order.push(g); }
                groups[g].push(p.label);
                total++;
                return;
            }
        });
        document.getElementById('pvCount').textContent = 'Check: every page this role can open (' + total + ')';
        var box = document.getElementById('pvList');
        box.innerHTML = '';
        order.forEach(function (g) {
            var h = document.createElement('h4'); h.textContent = g; box.appendChild(h);
            var ul = document.createElement('ul');
            groups[g].forEach(function (label) { var li = document.createElement('li'); li.textContent = label; ul.appendChild(li); });
            box.appendChild(ul);
        });
    }

    form.addEventListener('change', function (ev) {
        var t = ev.target;
        if (t.name === 'can[]') {
            if (t.checked) {
                // Tick what it needs, all the way down.
                var need = t.getAttribute('data-needs');
                while (need) { var b = byKey(need); if (!b) break; b.checked = true; need = b.getAttribute('data-needs'); }
            } else {
                // Untick everything that needs it, all the way up.
                var gone = [t.value], changed = true;
                while (changed) {
                    changed = false;
                    boxes().forEach(function (c) {
                        if (c.checked && !c.disabled && gone.indexOf(c.getAttribute('data-needs')) !== -1) {
                            c.checked = false; gone.push(c.value); changed = true;
                        }
                    });
                }
            }
        }
        if (t.name === 'portal') {
            form.querySelectorAll('[data-portal-areas]').forEach(function (c) { c.hidden = c.getAttribute('data-portal-areas') !== t.value; });
            document.getElementById('branchRuleField').hidden = t.value !== 'office';
        }
        render();
    });
    // Only the chosen portal's tasks are sent.
    form.addEventListener('submit', function () {
        var p = portal();
        form.querySelectorAll('[data-portal-areas]').forEach(function (c) {
            if (c.getAttribute('data-portal-areas') !== p) {
                c.querySelectorAll('input').forEach(function (i) { i.disabled = true; });
            }
        });
    });
    // Phones: open / close an area box.
    form.addEventListener('click', function (ev) {
        var b = ev.target.closest('.rt-toggle');
        if (!b) return;
        var open = b.closest('.rt-area').classList.toggle('is-open');
        b.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    render();
})();
</script>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
