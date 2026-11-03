<?php
/**
 * Admin — every check-in / check-out change for one teacher in a month, from
 * teacher_session_clock_history (append-only). Shows who changed what, the
 * old and new times, how it was recorded (location-checked, typed in, by the
 * office…), and where the teacher was — including refused attempts made from
 * too far away.
 *
 * Branch admins see only changes on their own branch's classes.
 */
$pageTitle = 'Check-in history';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo); // + location / history schema

$teacherId = (int)($_GET['teacher_id'] ?? 0);
$t = $pdo->prepare("SELECT t.id, u.full_name, t.employee_code FROM teachers t JOIN users u ON u.id = t.user_id WHERE t.id = :t");
$t->execute(['t' => $teacherId]);
$teacher = $t->fetch();
if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

$current = date('Y-m', app_now());
$month = $_GET['month'] ?? $current;
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = $current;
}
$start = $month . '-01';
$end   = date('Y-m-t', strtotime($start));
$onlyFlags = !empty($_GET['flags']);

$p = ['t' => $teacherId, 's' => $start, 'e' => $end];
$sql = "
    SELECT h.*, c.class_name, c.is_online, b.branch_name, b.latitude AS branch_lat, b.longitude AS branch_lng,
           cu.full_name AS changed_by_name, cov.full_name AS covered_name
    FROM teacher_session_clock_history h
    LEFT JOIN class_sessions cs ON cs.id = h.class_session_id
    LEFT JOIN classes c         ON c.id = cs.class_id
    LEFT JOIN branches b        ON b.id = COALESCE(h.branch_id, c.branch_id)
    LEFT JOIN users cu          ON cu.id = h.changed_by
    LEFT JOIN teachers ct       ON ct.id = h.new_covered_by
    LEFT JOIN users cov         ON cov.id = ct.user_id
    WHERE h.teacher_id = :t AND h.session_date BETWEEN :s AND :e"
    . branch_scope_sql('c.branch_id', $p);
if ($onlyFlags) {
    $sql .= " AND (h.action LIKE '%\\_DENIED' OR h.source IN ('MANUAL','UNVERIFIED'))";
}
$sql .= " ORDER BY h.session_date DESC, h.created_at DESC, h.id DESC";
$q = $pdo->prepare($sql);
$q->execute($p);
$rows = $q->fetchAll();

$prevM = date('Y-m', strtotime($start . ' -1 month'));
$nextM = date('Y-m', strtotime($start . ' +1 month'));
$qs = static fn(array $over) => '?' . http_build_query(array_merge(['teacher_id' => $teacherId, 'month' => $month, 'flags' => $onlyFlags ? 1 : null], $over));

$actionLabel = static function (string $a): array {
    return [
        'IN'         => ['Checked in', 'rd-tag-ok'],
        'OUT'        => ['Checked out', 'rd-tag-ok'],
        'IN_DENIED'  => ['Check-in refused', 'rd-tag-bad'],
        'OUT_DENIED' => ['Check-out refused', 'rd-tag-bad'],
        'SET'        => ['Times edited', 'rd-tag-warn'],
        'COVERED'    => ['Marked covered', 'rd-tag-info'],
        'TAUGHT'     => ['Back to taught', 'rd-tag-info'],
    ][$a] ?? [ucfirst(strtolower($a)), 'rd-tag-neutral'];
};
$hm = static fn(?string $dt) => $dt ? fmt_time12($dt) : '—';
$change = static function (?string $old, ?string $new) use ($hm): string {
    if ($old === $new) {
        return e($hm($new));
    }
    return '<span class="rd-muted" style="text-decoration:line-through;">' . e($hm($old)) . '</span> → <strong>' . e($hm($new)) . '</strong>';
};

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Teachers', 'href' => BASE_URL . '/modules/admin/teachers/index.php?month=' . urlencode($month)],
                ['label' => 'Check-in history'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1><?php echo e($teacher['full_name']); ?> — check-in history</h1>
        </div>
    </div>
    <div class="page-content rd-stack">
        <div class="rd-row rd-between">
            <div class="rd-stepper">
                <a class="rd-step" href="<?php echo e($qs(['month' => $prevM])); ?>" aria-label="Previous month">‹</a>
                <div class="rd-step-label" style="min-width:170px;font-size:19px;"><?php echo e(date('F Y', strtotime($start))); ?></div>
                <a class="rd-step" href="<?php echo e($qs(['month' => $nextM])); ?>" aria-label="Next month">›</a>
            </div>
            <div class="rd-pills" role="group" aria-label="Filter">
                <a class="rd-pill" aria-pressed="<?php echo $onlyFlags ? 'false' : 'true'; ?>" href="<?php echo e($qs(['flags' => null])); ?>">All changes</a>
                <a class="rd-pill" aria-pressed="<?php echo $onlyFlags ? 'true' : 'false'; ?>" href="<?php echo e($qs(['flags' => 1])); ?>">Needs a look</a>
            </div>
        </div>

        <section class="rd-card">
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:900px;">
                <thead><tr>
                    <th>Class day</th><th>Class</th><th>What happened</th><th>Check in</th><th>Check out</th>
                    <th>How</th><th>Where</th><th>By</th><th>When</th>
                </tr></thead>
                <tbody>
                <?php if (!$rows): ?>
                    <tr><td colspan="9" class="rd-muted"><?php echo $onlyFlags ? 'Nothing that needs a look this month.' : 'No check-in changes recorded this month.'; ?></td></tr>
                <?php endif; ?>
                <?php foreach ($rows as $r): [$lab, $cls] = $actionLabel((string)$r['action']); ?>
                    <tr>
                        <td style="white-space:nowrap;"><?php echo e(date('D j M', strtotime($r['session_date']))); ?></td>
                        <td><?php echo e((string)$r['class_name']); ?> <span class="rd-muted rd-small"><?php echo e($r['is_online'] ? 'Online' : (string)$r['branch_name']); ?></span></td>
                        <td>
                            <span class="rd-tag <?php echo e($cls); ?>"><?php echo e($lab); ?></span>
                            <?php if ($r['action'] === 'COVERED' && $r['covered_name']): ?><div class="rd-muted rd-small">by <?php echo e($r['covered_name']); ?></div><?php endif; ?>
                            <?php if ($r['note'] !== ''): ?><div class="rd-muted rd-small"><?php echo e($r['note']); ?></div><?php endif; ?>
                        </td>
                        <td style="white-space:nowrap;"><?php echo $change($r['old_check_in'], $r['new_check_in']); ?></td>
                        <td style="white-space:nowrap;"><?php echo $change($r['old_check_out'], $r['new_check_out']); ?></td>
                        <td><?php echo e(teacher_clock_source_label($r['source']) ?: '—'); ?></td>
                        <td style="white-space:nowrap;">
                            <?php if ($r['latitude'] !== null): ?>
                                <?php echo $r['distance_m'] !== null ? e(fmt_distance_m((float)$r['distance_m'])) . ' away' : 'Location saved'; ?>
                                <?php if ($r['accuracy_m'] !== null): ?><span class="rd-muted rd-small">±<?php echo (int)$r['accuracy_m']; ?> m</span><?php endif; ?>
                                <br><a class="rd-link rd-small" target="_blank" rel="noopener noreferrer"
                                       href="https://www.google.com/maps?q=<?php echo e(rawurlencode($r['latitude'] . ',' . $r['longitude'])); ?>">Open map ↗</a>
                            <?php else: ?>
                                <span class="rd-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo e((string)($r['changed_by_name'] ?? '—')); ?><?php if ($r['changed_role'] && $r['changed_role'] !== 'TEACHER'): ?> <span class="rd-muted rd-small">(office)</span><?php endif; ?></td>
                        <td style="white-space:nowrap;" class="rd-muted rd-small"><?php echo e(date('j M, g:i a', strtotime((string)$r['created_at']))); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <div class="rd-muted rd-small" style="margin-top:10px;">
                “Needs a look” shows refused check-ins (too far from the branch), times the teacher typed in by hand,
                and check-ins at branches with no location set. History starts from when this feature went live;
                earlier changes were not recorded.
            </div>
        </section>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
