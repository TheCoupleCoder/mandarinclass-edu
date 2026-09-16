<?php
$pageTitle = 'Online Classes';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_online_classes');
require_permission('view', 'module_online_classes');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$search     = trim($_GET['search'] ?? '');
$statusFilt = strtoupper(trim($_GET['status'] ?? ''));
$statuses   = ['ACTIVE','INACTIVE'];

$sql = "
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.subject,
        c.capacity,
        c.status,
        c.start_date,
        c.end_date,
        b.branch_name,
        u.full_name AS teacher_name,
        (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS booked_count,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week,'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t  ON c.teacher_id = t.id
    LEFT JOIN users u     ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE c.is_online = 1
";
$params = [];

// Branch admin: only online classes run by their own branch.
$sql .= branch_scope_sql('c.branch_id', $params);

if ($search !== '') {
    $searchParam = '%' . $search . '%';
    $sql .= " AND (c.class_code LIKE :s1 OR c.class_name LIKE :s2 OR c.subject LIKE :s3 OR u.full_name LIKE :s4) ";
    $params['s1'] = $searchParam;
    $params['s2'] = $searchParam;
    $params['s3'] = $searchParam;
    $params['s4'] = $searchParam;
}
if (in_array($statusFilt, $statuses, true)) {
    $sql .= " AND c.status = :status ";
    $params['status'] = $statusFilt;
}

$sql .= "
    GROUP BY c.id, c.class_code, c.class_name, c.subject, c.capacity, c.status, c.start_date, c.end_date, b.branch_name, u.full_name
    ORDER BY FIELD(c.status, 'ACTIVE', 'INACTIVE'), c.class_name
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$classes = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Online Classes</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Online Class Slots</h2>
                    <p class="muted-text">All online classes and their bookings across the school.</p>
                </div>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search class, subject, teacher..." value="<?php echo e($search); ?>">
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All statuses</option>
                        <?php foreach ($statuses as $st): ?>
                            <option value="<?php echo $st; ?>" <?php echo $statusFilt === $st ? 'selected' : ''; ?>>
                                <?php echo ucfirst(strtolower($st)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit">Filter</button>
                    <?php if ($search !== '' || $statusFilt !== ''): ?>
                        <a href="<?php echo BASE_URL; ?>/modules/admin/online-classes/index.php" class="btn-link">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <p class="muted-text" style="margin:0 0 10px;">
                <?php echo count($classes); ?> class<?php echo count($classes) === 1 ? '' : 'es'; ?>
                <?php echo ($search !== '' || $statusFilt !== '') ? 'matching your filters' : 'total'; ?>
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Class</th>
                        <th>Teacher</th>
                        <th>Branch</th>
                        <th>Weekly Sessions</th>
                        <th>Period</th>
                        <th style="text-align:center;">Booked</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="9">No online classes found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($class['class_code']); ?></td>
                            <td data-label="Class">
                                <?php echo e($class['class_name']); ?>
                                <?php if ($class['subject']): ?><br><small><?php echo e($class['subject']); ?></small><?php endif; ?>
                            </td>
                            <td data-label="Teacher"><?php echo e($class['teacher_name'] ?? '—'); ?></td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Weekly Sessions" style="font-size:13px;">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">—</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Booked" style="text-align:center;">
                                <?php echo (int)$class['booked_count']; ?> / <?php echo (int)$class['capacity']; ?>
                            </td>
                            <td data-label="Status">
                                <span class="<?php echo $class['status'] === 'ACTIVE' ? 'pill pill-success' : 'pill pill-danger'; ?>">
                                    <?php echo e($class['status']); ?>
                                </span>
                            </td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="view.php?id=<?php echo e($class['id']); ?>">View</a>
                                    <form method="post" action="cancel.php" style="display:contents;"
                                          onsubmit="return confirm('<?php echo $class['status'] === 'ACTIVE' ? 'Deactivate this class? Students will no longer be able to book it.' : 'Reactivate this class for bookings?'; ?>');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="action" value="<?php echo $class['status'] === 'ACTIVE' ? 'deactivate' : 'activate'; ?>">
                                        <input type="hidden" name="class_id" value="<?php echo e($class['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $class['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $class['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>
