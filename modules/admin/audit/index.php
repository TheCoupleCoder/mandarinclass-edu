<?php
/**
 * Activity log — Owner only (agreed 2026-12). Who did what to which record,
 * at which branch, with before → after values. Filters for person, area,
 * record, branch and dates; CSV export of the same selection. Entries are
 * kept one year (audit_purge). Nothing here can edit or delete an entry.
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

// Owner only, and only as themselves (not through "Log in as").
if (!audit_can_read()) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
audit_ensure_schema($pdo);
audit_purge($pdo);

$f = [
    'q'      => trim((string)($_GET['q'] ?? $_GET['search'] ?? '')),
    'module' => trim((string)($_GET['module'] ?? '')),
    'user'   => (int)($_GET['user'] ?? 0),
    'type'   => trim((string)($_GET['type'] ?? '')),
    'id'     => (int)($_GET['id'] ?? 0),
    'branch' => (int)($_GET['branch'] ?? 0),
    'from'   => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '',
    'to'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '',
];
if (!isset(audit_entity_types()[$f['type']])) {
    $f['type'] = '';
    $f['id'] = 0;
}

$sql = "
    SELECT al.*, u.full_name, u.username, ru.full_name AS real_name, b.branch_name
    FROM audit_logs al
    LEFT JOIN users u    ON u.id = al.user_id
    LEFT JOIN users ru   ON ru.id = al.real_user_id
    LEFT JOIN branches b ON b.id = al.branch_id
    WHERE 1 = 1
";
$params = [];
if ($f['q'] !== '') {
    $sql .= " AND (al.action LIKE :q1 OR al.description LIKE :q2 OR al.entity_label LIKE :q3 OR u.full_name LIKE :q4 OR u.username LIKE :q5 OR al.changes LIKE :q6)";
    foreach (range(1, 6) as $i) {
        $params['q' . $i] = '%' . $f['q'] . '%';
    }
}
if ($f['module'] !== '') {
    $sql .= " AND al.module = :module";
    $params['module'] = $f['module'];
}
if ($f['user'] > 0) {
    $sql .= " AND (al.user_id = :u1 OR al.real_user_id = :u2)";
    $params['u1'] = $params['u2'] = $f['user'];
}
if ($f['type'] !== '') {
    $sql .= " AND al.entity_type = :type";
    $params['type'] = $f['type'];
    if ($f['id'] > 0) {
        $sql .= " AND al.entity_id = :eid";
        $params['eid'] = $f['id'];
    }
}
if ($f['branch'] > 0) {
    $sql .= " AND al.branch_id = :branch";
    $params['branch'] = $f['branch'];
}
if ($f['from'] !== '') {
    $sql .= " AND al.created_at >= :from";
    $params['from'] = $f['from'] . ' 00:00:00';
}
if ($f['to'] !== '') {
    $sql .= " AND al.created_at <= :to";
    $params['to'] = $f['to'] . ' 23:59:59';
}

// CSV export of the current selection (up to 20,000 rows).
if (($_GET['export'] ?? '') === 'csv') {
    $q = $pdo->prepare($sql . " ORDER BY al.created_at DESC, al.id DESC LIMIT 20000");
    $q->execute($params);
    audit_log('AUDIT_EXPORT', 'AUDIT', 'Exported the activity log');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="activity-log-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['When', 'Who', 'Area', 'Action', 'What happened', 'Record', 'Branch', 'Changes', 'IP']);
    foreach ($q->fetchAll() as $r) {
        $changes = [];
        foreach ((array)json_decode((string)$r['changes'], true) as $c) {
            if (is_array($c) && count($c) >= 3) {
                $changes[] = $c[0] . ': ' . $c[1] . ' -> ' . $c[2];
            }
        }
        $type = audit_entity_types()[$r['entity_type'] ?? ''][0] ?? (string)$r['entity_type'];
        fputcsv($out, [
            $r['created_at'], audit_actor_text($r), $r['module'], $r['action'], $r['description'],
            $r['entity_type'] ? trim($type . ' ' . ($r['entity_label'] ?: '#' . $r['entity_id'])) : '',
            $r['branch_name'] ?? '', implode('; ', $changes), $r['ip_address'],
        ]);
    }
    exit;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$pag = paginate($pdo, $sql, $params, $page, $perPage, 'ORDER BY al.created_at DESC, al.id DESC');
$logs = $pag['rows'];
$page = $pag['page'];
$totalPages = $pag['totalPages'];
$total = $pag['total'];

$modules  = $pdo->query("SELECT DISTINCT module FROM audit_logs ORDER BY module")->fetchAll(PDO::FETCH_COLUMN);
$people   = $pdo->query("SELECT DISTINCT u.id, u.full_name FROM audit_logs al JOIN users u ON u.id = al.user_id ORDER BY u.full_name")->fetchAll();
$branches = $pdo->query("SELECT id, branch_name FROM branches ORDER BY branch_name")->fetchAll();
$filtered = array_filter($f, fn($v) => $v !== '' && $v !== 0);
$exportUrl = '?' . http_build_query(array_merge(array_filter($f, fn($v) => $v !== '' && $v !== 0), ['export' => 'csv']));

$pageTitle = 'Activity log';
require_once __DIR__ . '/../../../includes/header.php';
require_once __DIR__ . '/../../../includes/sidebar.php';
echo audit_css();
?>

<main class="main-content">
    <div class="topbar">
        <h1>Activity log</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <p class="muted-text">
                Who did what, to which record, and what changed. Only you (the owner) can see this.
                Entries are kept for one year and can't be changed or deleted.
            </p>

            <?php if ($f['type'] !== '' && $f['id'] > 0): ?>
                <p><strong>Showing everything about:</strong>
                    <?php echo e(audit_entity_types()[$f['type']][0]); ?>
                    <?php echo e(audit_entity_label($pdo, $f['type'], $f['id']) ?? ('#' . $f['id'])); ?></p>
            <?php endif; ?>

            <form method="get" class="filter-form">
                <input type="text" name="q" placeholder="Search words, names, values…" value="<?php echo e($f['q']); ?>" class="filter-input">
                <select name="user" class="filter-input">
                    <option value="">Anyone</option>
                    <?php foreach ($people as $p): ?>
                        <option value="<?php echo (int)$p['id']; ?>" <?php echo $f['user'] === (int)$p['id'] ? 'selected' : ''; ?>><?php echo e($p['full_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="module" class="filter-input">
                    <option value="">Every area</option>
                    <?php foreach ($modules as $m): ?>
                        <option value="<?php echo e($m); ?>" <?php echo $f['module'] === $m ? 'selected' : ''; ?>><?php echo e(audit_words($m)); ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="type" class="filter-input">
                    <option value="">Any record</option>
                    <?php foreach (audit_entity_types() as $k => $def): ?>
                        <option value="<?php echo e($k); ?>" <?php echo $f['type'] === $k ? 'selected' : ''; ?>><?php echo e($def[0]); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($f['id'] > 0): ?><input type="hidden" name="id" value="<?php echo (int)$f['id']; ?>"><?php endif; ?>
                <select name="branch" class="filter-input">
                    <option value="">Every branch</option>
                    <?php foreach ($branches as $b): ?>
                        <option value="<?php echo (int)$b['id']; ?>" <?php echo $f['branch'] === (int)$b['id'] ? 'selected' : ''; ?>><?php echo e($b['branch_name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="muted-text">From <input type="date" name="from" value="<?php echo e($f['from']); ?>" class="filter-input"></label>
                <label class="muted-text">To <input type="date" name="to" value="<?php echo e($f['to']); ?>" class="filter-input"></label>
                <button type="submit" class="primary-btn">Filter</button>
                <?php if ($filtered): ?>
                    <a href="<?php echo BASE_URL; ?>/modules/admin/audit/index.php" class="btn-link">Clear ✕</a>
                <?php endif; ?>
                <a href="<?php echo e($exportUrl); ?>" class="btn-link">Download CSV</a>
            </form>

            <p class="muted-text"><?php echo number_format($total); ?> <?php echo $total === 1 ? 'entry' : 'entries'; ?></p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>When</th>
                        <th>Who</th>
                        <th>What happened</th>
                        <th>Record</th>
                        <th>Branch</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($logs)): ?>
                        <tr><td data-label="" colspan="5">Nothing matches.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td data-label="When">
                                <?php echo e(date('j M Y', strtotime((string)$log['created_at']))); ?><br>
                                <small><?php echo e(date('g:i a', strtotime((string)$log['created_at']))); ?></small>
                            </td>
                            <td data-label="Who">
                                <?php echo e(audit_actor_text($log)); ?>
                                <?php if (!empty($log['ip_address'])): ?><br><small class="muted-text"><?php echo e($log['ip_address']); ?></small><?php endif; ?>
                            </td>
                            <td data-label="What happened">
                                <small class="muted-text"><?php echo e(audit_words($log['module'])); ?> · <?php echo e(audit_words($log['action'])); ?></small><br>
                                <?php echo e((string)$log['description']); ?>
                                <?php echo audit_changes_html($log['changes'] ?? null); ?>
                            </td>
                            <td data-label="Record">
                                <?php echo audit_entity_html($log); ?>
                                <?php if (!empty($log['entity_type']) && (int)$log['entity_id'] > 0 && !($f['type'] === $log['entity_type'] && $f['id'] === (int)$log['entity_id'])): ?>
                                    <br><a class="muted-text" href="?type=<?php echo e(urlencode((string)$log['entity_type'])); ?>&amp;id=<?php echo (int)$log['entity_id']; ?>"><small>All about this</small></a>
                                <?php endif; ?>
                            </td>
                            <td data-label="Branch"><?php echo e($log['branch_name'] ?? ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php require __DIR__ . '/../../../includes/partials/pagination.php'; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
