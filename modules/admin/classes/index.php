<?php
$pageTitle = 'Class Management';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_classes');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

ensure_online_class_columns($pdo); // DDL — outside any transaction

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        c.status,
        c.start_date,
        c.end_date,
        b.branch_name,
        u.full_name AS teacher_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM classes c
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT  JOIN teachers t ON c.teacher_id = t.id
    LEFT  JOIN users    u ON t.user_id    = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE 1 = 1
";

$params = [];

// Branch admin: only classes at their own branch.
$sql .= branch_scope_sql('c.branch_id', $params);

if ($search !== '') {
    $searchParam = '%' . $search . '%';
    $sql .= "
        AND (
            c.class_code LIKE :s1
            OR c.class_name LIKE :s2
            OR b.branch_name LIKE :s3
            OR u.full_name LIKE :s4
        )
    ";
    $params['s1'] = $searchParam;
    $params['s2'] = $searchParam;
    $params['s3'] = $searchParam;
    $params['s4'] = $searchParam;
}

$sql .= "
    GROUP BY
        c.id,
        c.class_code,
        c.class_name,
        c.fee_type,
        c.fee_amount,
        c.status,
        b.branch_name,
        u.full_name
    ORDER BY c.id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$classes = $stmt->fetchAll();


require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Class Management</h1>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Classes</h2>
                    <p class="muted-text">Manage class details, fees, and weekly sessions.</p>
                </div>

                <a href="create.php" class="primary-btn">
                    + Add Class
                </a>
            </div>

            <form method="get" style="margin-bottom:16px;">
                <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                    <div class="search-bar" style="flex:1;min-width:240px;">
                        <input type="text" name="search" placeholder="Search class, branch, teacher..." value="<?php echo e($search); ?>">
                        <button type="submit">Search</button>
                    </div>

                    <?php if ($search !== ''): ?>
                        <a href="index.php" class="filter-input" style="display:flex;align-items:center;text-decoration:none;color:var(--text-muted);font-weight:500;">Clear ✕</a>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Class Name</th>
                        <th>Branch</th>
                        <th>Default Teacher</th>
                        <th>Sessions</th>
                        <th>Period</th>
                        <th>Fee</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>

                    <tbody>
                    <?php if (empty($classes)): ?>
                        <tr>
                            <td data-label="" colspan="9">No classes found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($classes as $class): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($class['class_code']); ?></td>
                            <td data-label="Class Name"><?php echo e($class['class_name']); ?></td>
                            <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                            <td data-label="Default Teacher">
                                <?php echo $class['teacher_name']
                                    ? e($class['teacher_name'])
                                    : '<span class="muted-text">No default teacher</span>'; ?>
                            </td>
                            <td data-label="Sessions">
                                <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">No sessions</span>'; ?>
                            </td>
                            <td data-label="Period" style="font-size:13px;">
                                <?php echo e(class_period_label($class['start_date'] ?? null, $class['end_date'] ?? null)); ?>
                            </td>
                            <td data-label="Fee">
                                RM<?php echo number_format((float)$class['fee_amount'], 2); ?>
                                <br>
                                <small><?php echo e(fee_type_label($class['fee_type'])); ?></small>
                            </td>
                            <td data-label="Status"><?php echo e($class['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <?php if (current_user_role() === ROLE_SUPER_ADMIN || is_feature_enabled('module_students')): ?>
                                    <a href="students.php?id=<?php echo e($class['id']); ?>">Students</a>
                                    <?php endif; ?>
                                    <a href="edit.php?id=<?php echo e($class['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this class status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($class['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $class['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $class['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php if (can('delete', 'module_classes')): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this class? This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($class['id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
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