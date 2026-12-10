<?php
/**
 * Settings → Roles & permissions.
 * Lists every role with how many people hold it; copy or delete a role, and
 * the Switch-over panel (areas move from the old matrix one at a time).
 * Behind feature_roles_editor + the "Manage roles" tick (Owner only at launch).
 */
$pageTitle = 'Roles & permissions';
require_once __DIR__ . '/../../../includes/header.php';

access_require_roles_editor();

$pdo = (new Database())->connect();
access_bootstrap($pdo);

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_csrf_protection();
    $roleId = (int)($_POST['role_id'] ?? 0);
    $act = $_POST['action'] ?? '';
    if ($act === 'duplicate') {
        [$newId, $errors] = access_duplicate_role($pdo, $roleId);
        if ($newId) {
            flash_set('success', 'Role copied. Rename it and change what it can do.');
            redirect('modules/admin/roles/edit.php?id=' . $newId);
        }
    } elseif ($act === 'area_live' || $act === 'area_old') {
        $area = (string)($_POST['area'] ?? '');
        if (isset(access_areas()[$area])) {
            access_set_area_live($pdo, $area, $act === 'area_live');
            flash_set('success', access_areas()[$area]['label'] . ($act === 'area_live'
                ? ' now uses these roles.'
                : ' is back on the old permission table.'));
        }
        redirect('modules/admin/roles/index.php#switch-over');
    } elseif ($act === 'delete') {
        $errors = access_delete_role($pdo, $roleId);
        if (!$errors) {
            flash_set('success', 'Role deleted.');
            redirect('modules/admin/roles/index.php');
        }
    }
}

$roles = access_list_roles($pdo);
// Parent (no portal yet) last: there is nothing to set for it.
usort($roles, fn($a, $b) => ($a['portal'] === 'none') <=> ($b['portal'] === 'none'));

// Switch-over, in the suggested order: low-risk read-only areas first, money last.
$switchOrder = ['reports', 'audit', 'setup', 'hiring', 'registrations', 'teachers', 'users', 'classes',
                'prices', 'students', 'my_learning', 'my_teaching', 'attendance', 'system', 'billing'];
$liveAreas = access_live_areas();
$rollout   = access_rollout_state();
$liveCount = count($liveAreas);
$areaCount = count(access_areas());
$recent    = access_recent_mismatches_by_area($pdo, 7);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<style>
.ro-actions { white-space:nowrap; text-align:right; }
.ro-actions form { display:inline; margin:0; }
.ro-muted-row td { color:var(--text-muted); }
.ro-steps { margin:0; padding-left:20px; line-height:1.7; }
.ro-switch summary { cursor:pointer; list-style:none; display:flex; justify-content:space-between; align-items:center; gap:12px; }
.ro-switch summary::-webkit-details-marker { display:none; }
.ro-switch .ro-chev { font-size:22px; color:var(--text-muted); transition:transform .15s; }
.ro-switch[open] .ro-chev { transform:rotate(90deg); }
.ro-bar { height:8px; border-radius:99px; background:var(--border-light); overflow:hidden; margin-top:8px; max-width:320px; }
.ro-bar span { display:block; height:100%; background:var(--rd-ok-fg); }
.ro-m { display:none; }
/* Phones: one compact card per row (name, where they work, people, buttons). */
@media (max-width: 768px) {
    .ro-table td::before { display:none !important; content:none !important; }
    .ro-table tbody tr { padding:12px 14px; }
    .ro-table td { display:block !important; padding:0 !important; border:none !important; background:none !important; }
    .ro-table td + td { margin-top:4px; }
    .ro-table .ro-desk { display:none !important; }
    .ro-m { display:inline; }
    .ro-table td.ro-actions { margin-top:10px; text-align:left !important; white-space:normal; }
    .ro-table td.ro-actions .rd-btn { margin:0 6px 0 0; }
}
</style>
<main class="main-content">
    <div class="topbar">
        <h1>Roles &amp; permissions</h1>
        <div class="user-info"><a href="<?php echo BASE_URL; ?>/modules/admin/settings/index.php">← Settings</a></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <?php foreach ($errors as $err): ?><div class="alert-error"><?php echo e($err); ?></div><?php endforeach; ?>

        <?php if ($rollout === 'off'): ?>
            <div class="rd-card" style="border-left:4px solid var(--rd-warn-fg);">
                <strong>Not switched on yet.</strong>
                <span class="rd-muted">You can set roles up now, but the old permission table still decides what people can open.
                Switch areas over at the <a href="#switch-over">bottom of this page</a> when you're ready.</span>
            </div>
        <?php elseif ($rollout === 'partly'): ?>
            <div class="rd-card" style="border-left:4px solid var(--rd-warn-fg);">
                <strong><?php echo $liveCount; ?> of <?php echo $areaCount; ?> areas use these roles.</strong>
                <span class="rd-muted">The rest still follow the old permission table. See <a href="#switch-over">Switch-over</a>.</span>
            </div>
        <?php endif; ?>

        <div class="rd-row rd-between">
            <div>
                <h2 class="rd-h2" style="margin:0;">Roles</h2>
                <div class="rd-muted">A role is a list of what someone may do. To give someone a role, open them in
                    <a href="<?php echo BASE_URL; ?>/modules/admin/users/index.php">Users</a>.</div>
            </div>
            <a class="rd-btn rd-btn-primary" href="<?php echo BASE_URL; ?>/modules/admin/roles/edit.php">+ New role</a>
        </div>

        <div class="rd-card" style="padding:0;overflow-x:auto;">
            <table class="rd-table ro-table" style="width:100%;">
                <thead>
                    <tr><th>Role</th><th>Who it's for</th><th style="text-align:right;">People</th><th></th></tr>
                </thead>
                <tbody>
                <?php foreach ($roles as $r):
                    $locked = (int)$r['is_owner'] === 1;
                    $noPortal = $r['portal'] === 'none';
                    $editUrl = BASE_URL . '/modules/admin/roles/edit.php?id=' . (int)$r['id']; ?>
                    <tr class="<?php echo $noPortal ? 'ro-muted-row' : ''; ?>">
                        <td>
                            <?php if ($noPortal): ?><strong><?php echo e($r['name']); ?></strong>
                            <?php else: ?><a href="<?php echo e($editUrl); ?>"><strong><?php echo e($r['name']); ?></strong></a><?php endif; ?>
                            <?php if ($locked): ?><span class="rd-tag rd-tag-warn">Can't be changed</span><?php endif; ?>
                            <?php if ($r['description'] !== '' && !$noPortal): ?><div class="rd-muted rd-small"><?php echo e($r['description']); ?></div><?php endif; ?>
                        </td>
                        <td class="rd-small"><?php echo e(access_role_scope_text($r)); ?><span class="ro-m rd-muted"> · <?php echo (int)$r['user_count']; ?> <?php echo (int)$r['user_count'] === 1 ? 'person' : 'people'; ?></span></td>
                        <td class="ro-desk" style="text-align:right;"><?php echo (int)$r['user_count']; ?></td>
                        <td class="ro-actions">
                            <?php if (!$noPortal): ?>
                                <a class="rd-btn rd-btn-ghost rd-btn-sm" href="<?php echo e($editUrl); ?>"><?php echo $locked ? 'View' : 'Edit'; ?></a>
                            <?php endif; ?>
                            <?php if (!$locked && !$noPortal): ?>
                                <form method="post" title="Make a new role starting from this one">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="role_id" value="<?php echo (int)$r['id']; ?>">
                                    <button class="rd-btn rd-btn-ghost rd-btn-sm" name="action" value="duplicate">Copy</button>
                                </form>
                            <?php endif; ?>
                            <?php if ((int)$r['is_builtin'] !== 1): ?>
                                <form method="post" onsubmit="return confirm('Delete the role “<?php echo e(addslashes($r['name'])); ?>”?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                    <input type="hidden" name="role_id" value="<?php echo (int)$r['id']; ?>">
                                    <button class="rd-btn rd-btn-danger rd-btn-sm" name="action" value="delete"
                                        <?php echo (int)$r['user_count'] > 0 ? 'disabled title="Take this role away from everyone first"' : ''; ?>>Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="rd-muted rd-small">
            Standard roles can be changed but not deleted. For a variation, <strong>Copy</strong> one and change the copy.
        </div>

        <details class="rd-card ro-switch" id="switch-over" <?php echo $rollout !== 'on' ? 'open' : ''; ?>>
            <summary>
                <div>
                    <h2 class="rd-h2" style="margin:0;<?php echo $rollout === 'on' ? 'font-size:15px;' : ''; ?>">Switch-over from the old permission table<?php echo $rollout === 'on' ? ': done' : ''; ?></h2>
                    <div class="rd-muted rd-small">
                        <?php echo $rollout === 'on'
                            ? 'Every area uses these roles. Nothing to do here.'
                            : $liveCount . ' of ' . $areaCount . ' areas switched to these roles.'; ?>
                    </div>
                    <?php if ($rollout !== 'on'): ?>
                    <div class="ro-bar" aria-hidden="true"><span style="width:<?php echo (int)round($liveCount / max(1, $areaCount) * 100); ?>%;"></span></div>
                    <?php endif; ?>
                </div>
                <span class="ro-chev" aria-hidden="true">›</span>
            </summary>
            <div class="rd-stack" style="gap:10px;margin-top:14px;">
                <div class="rd-muted">
                    Each area moves from the old permission table to these roles on its own.
                    "Differences" counts pages where the two would have answered differently in the last 7 days:
                    switch an area when it shows <strong>None</strong>. You can switch back at any time.
                </div>
                <div style="overflow-x:auto;">
                    <table class="rd-table ro-table ro-switch-table" style="width:100%;">
                        <thead><tr><th>Area</th><th>Uses</th><th style="text-align:right;">Differences</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($switchOrder as $ak):
                            $ad = access_areas()[$ak];
                            $isLive = in_array($ak, $liveAreas, true);
                            $diff = (int)($recent[$ak] ?? 0); ?>
                            <tr>
                                <td><strong><?php echo e($ad['label']); ?></strong></td>
                                <td><?php echo $isLive ? '<span class="rd-tag rd-tag-ok">These roles</span>' : '<span class="rd-tag rd-tag-neutral">Old table</span>'; ?>
                                    <span class="ro-m rd-small rd-muted"> · differences: <?php echo $diff === 0 ? 'none' : $diff; ?></span></td>
                                <td class="ro-desk" style="text-align:right;"><?php echo $diff === 0 ? '<span class="rd-tag rd-tag-ok">None</span>' : '<span class="rd-tag rd-tag-warn">' . $diff . '</span>'; ?></td>
                                <td class="ro-actions">
                                    <form method="post" onsubmit="return confirm(<?php echo e(json_encode($isLive
                                        ? 'Switch ' . $ad['label'] . ' back to the old permission table?'
                                        : 'Switch ' . $ad['label'] . ' to these roles? From now on they decide who can open and do things in this area.' . ($diff ? ' There were ' . $diff . ' differences in the last 7 days.' : ''))); ?>);">
                                        <input type="hidden" name="csrf_token" value="<?php echo e(csrf_token()); ?>">
                                        <input type="hidden" name="area" value="<?php echo e($ak); ?>">
                                        <?php if ($isLive): ?>
                                            <button class="rd-btn rd-btn-ghost rd-btn-sm" name="action" value="area_old">Switch back</button>
                                        <?php else: ?>
                                            <button class="rd-btn rd-btn-primary rd-btn-sm" name="action" value="area_live">Switch</button>
                                        <?php endif; ?>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="rd-muted rd-small">
                    <?php if ($rollout === 'on'): ?>
                        Owner-only tools (delete payments, backup, feature switches…) now follow the ticks in each role as well.
                    <?php else: ?>
                        Some pages belong to two areas (for example Classes and My teaching); they switch when both are switched.
                        Owner-only tools stay owner-only until every area is switched. Feature switches always apply first.
                    <?php endif; ?>
                </div>
            </div>
        </details>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
