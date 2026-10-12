<?php
/**
 * Classes (admin, portal redesign) — in-person and online classes in one list,
 * with type / status filters, students or seats booked, the weekly times and the
 * usual teacher. Row actions are the existing ones: Students (enrol / remove,
 * now one click), Edit, Bookings (online), Deactivate / Activate, Delete.
 */
$pageTitle = 'Classes';
require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_classes');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_online_class_columns($pdo);

$search = trim($_GET['search'] ?? '');
$type = $_GET['type'] ?? '';
if (!in_array($type, ['', 'inperson', 'online'], true)) {
    $type = '';
}
$status = $_GET['status'] ?? 'ACTIVE';
if (!in_array($status, ['ACTIVE', 'INACTIVE', 'ALL'], true)) {
    $status = 'ACTIVE';
}

$params = [];
$sql = "
    SELECT c.id, c.class_code, c.class_name, c.status, c.start_date, c.end_date, COALESCE(c.is_online, 0) AS is_online,
           c.capacity, b.branch_name, u.full_name AS teacher_name,
           (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS student_count,
           (SELECT GROUP_CONCAT(CONCAT(LEFT(cs.day_of_week, 3), ' ', TIME_FORMAT(cs.start_time, '%l:%i %p'), '–', TIME_FORMAT(cs.end_time, '%l:%i %p'))
                   ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time SEPARATOR ', ')
              FROM class_sessions cs WHERE cs.class_id = c.id AND cs.status = 'ACTIVE') AS sessions
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE 1 = 1" . branch_scope_sql('c.branch_id', $params);
if ($search !== '') {
    $sql .= " AND (c.class_code LIKE :s1 OR c.class_name LIKE :s2 OR b.branch_name LIKE :s3 OR u.full_name LIKE :s4) ";
    foreach (range(1, 4) as $i) {
        $params['s' . $i] = '%' . $search . '%';
    }
}
if ($type === 'online') {
    $sql .= " AND COALESCE(c.is_online, 0) = 1 ";
} elseif ($type === 'inperson') {
    $sql .= " AND COALESCE(c.is_online, 0) = 0 ";
}
if ($status !== 'ALL') {
    $sql .= " AND c.status = :st ";
    $params['st'] = $status;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY b.branch_name, c.class_name');
$classes = $pag['rows'];
$page = $pag['page'];
$total = $pag['total'];
$totalPages = $pag['totalPages'];

$onlineEnabled = is_feature_enabled('module_online_classes');
$qs = static function (array $over): string {
    $q = array_merge($_GET, $over);
    unset($q['page']);
    return '?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null));
};

require_once __DIR__ . '/../../../includes/sidebar.php';
?>
<main class="main-content">
    <div class="topbar">
        <h1>Classes</h1>
        <div class="user-info"><?php echo e($_SESSION['full_name'] ?? ''); ?></div>
    </div>
    <div class="page-content rd-stack">
        <?php flash_render(); ?>
        <div class="rd-row rd-between">
            <div class="rd-muted">In-person and online classes · <?php echo e(is_branch_scoped() ? (current_branch_name() ?? 'Your branch') : 'All branches'); ?></div>
            <?php if (can('create', 'module_classes')): ?><a href="create.php" class="rd-btn rd-btn-primary">+ New class</a><?php endif; ?>
        </div>

        <form method="get" class="rd-card rd-stack" style="padding:16px 18px;gap:12px;">
            <div class="rd-row">
                <label class="rd-sr" for="q">Search classes</label>
                <input id="q" type="search" name="search" class="rd-input" placeholder="Class, code, branch or teacher" value="<?php echo e($search); ?>" style="flex:1 1 260px;max-width:380px;">
                <label class="rd-sr" for="st">Status</label>
                <select id="st" name="status" class="rd-input" style="width:auto;" onchange="this.form.submit()">
                    <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>Active</option>
                    <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>Inactive / closed</option>
                    <option value="ALL" <?php echo $status === 'ALL' ? 'selected' : ''; ?>>All</option>
                </select>
                <input type="hidden" name="type" value="<?php echo e($type); ?>">
                <button type="submit" class="rd-btn rd-btn-dark">Search</button>
                <?php if ($search !== '' || $type !== '' || $status !== 'ACTIVE'): ?><a class="rd-link" href="index.php">Clear</a><?php endif; ?>
            </div>
            <div class="rd-pills" role="group" aria-label="Type">
                <a class="rd-pill <?php echo $type === '' ? 'is-on' : ''; ?>" href="<?php echo e($qs(['type' => ''])); ?>">All</a>
                <a class="rd-pill <?php echo $type === 'inperson' ? 'is-on' : ''; ?>" href="<?php echo e($qs(['type' => 'inperson'])); ?>">In-person</a>
                <?php if ($onlineEnabled): ?><a class="rd-pill <?php echo $type === 'online' ? 'is-on' : ''; ?>" href="<?php echo e($qs(['type' => 'online'])); ?>">Online</a><?php endif; ?>
            </div>
        </form>

        <section class="rd-card" style="padding:8px 18px 14px;">
            <div class="rd-table-wrap"><table class="rd-table" style="min-width:980px;">
                <thead><tr><th>Class</th><th>Where</th><th>Every week</th><th>Usual teacher</th><th class="rd-r">Students</th><th>Period</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php if (!$classes): ?><tr><td colspan="8" class="rd-muted" style="text-align:center;padding:24px;">No classes match.</td></tr><?php endif; ?>
                <?php foreach ($classes as $c): $online = (int)$c['is_online'] === 1; ?>
                    <tr>
                        <td><a href="students.php?id=<?php echo (int)$c['id']; ?>" style="font-weight:600;"><?php echo e($c['class_name']); ?></a>
                            <?php echo $online ? '<span class="rd-tag rd-tag-online">Online</span>' : ''; ?>
                            <div class="rd-muted rd-small"><?php echo e($c['class_code']); ?></div></td>
                        <td><?php echo e($online ? 'Online · ' . $c['branch_name'] : $c['branch_name']); ?></td>
                        <td class="rd-small"><?php echo e($c['sessions'] ?: '—'); ?></td>
                        <td><?php echo $c['teacher_name'] ? e($c['teacher_name']) : '<span class="rd-muted">—</span>'; ?></td>
                        <td class="rd-r"><?php echo $online ? (int)$c['student_count'] . ' / ' . (int)$c['capacity'] . ' <span class="rd-muted rd-small">seats</span>' : (int)$c['student_count']; ?></td>
                        <td class="rd-small" style="white-space:nowrap;"><?php echo e(class_period_label($c['start_date'], $c['end_date'])); ?></td>
                        <td><?php echo status_pill($c['status']); ?></td>
                        <td class="rd-r" style="white-space:nowrap;">
                            <a class="rd-link" href="students.php?id=<?php echo (int)$c['id']; ?>">Students</a>
                            <?php if ($online && $onlineEnabled): ?><a class="rd-link" href="<?php echo BASE_URL; ?>/modules/admin/online-classes/view.php?id=<?php echo (int)$c['id']; ?>">Bookings</a><?php endif; ?>
                            <?php if (can('edit', 'module_classes')): ?>
                                <a class="rd-link" href="edit.php?id=<?php echo (int)$c['id']; ?>">Edit</a>
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('<?php echo $c['status'] === 'ACTIVE' ? 'Deactivate this class? It stops running; history is kept.' : 'Activate this class again?'; ?>');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
                                    <button type="submit" class="rd-link <?php echo $c['status'] === 'ACTIVE' ? 'rd-link-red' : ''; ?>"><?php echo $c['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?></button>
                                </form>
                            <?php endif; ?>
                            <?php if (can('delete', 'module_classes')): ?>
                                <form method="post" action="delete.php" style="display:inline;" onsubmit="return confirm('Permanently delete this class? Only classes with no students, billing or attendance can be deleted.');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>"><input type="hidden" name="id" value="<?php echo (int)$c['id']; ?>">
                                    <button type="submit" class="rd-link rd-link-red">Delete</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </section>
    </div>
<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
