<?php
$pageTitle = 'Student Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('view', 'module_students');

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$search = trim($_GET['search'] ?? '');

$sql = "
    SELECT 
        s.*,
        u.full_name,
        u.email,
        u.mobile_number,
        GROUP_CONCAT(DISTINCT b.branch_name SEPARATOR ', ') AS branches,
        GROUP_CONCAT(DISTINCT c.class_name SEPARATOR ', ') AS classes
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN student_branches sb ON s.id = sb.student_id
    LEFT JOIN branches b ON sb.branch_id = b.id
    LEFT JOIN student_classes sc ON s.id = sc.student_id
    LEFT JOIN classes c ON sc.class_id = c.id
";

$params = [];

if ($search !== '') {
    // Distinct placeholders: with PDO::ATTR_EMULATE_PREPARES=false, a named
    // placeholder cannot be reused across multiple tokens (throws HY093).
    $sql .= "
        WHERE u.full_name LIKE :s1
           OR u.email LIKE :s2
           OR s.student_code LIKE :s3
           OR u.mobile_number LIKE :s4
    ";
    $like = '%' . $search . '%';
    $params['s1'] = $like;
    $params['s2'] = $like;
    $params['s3'] = $like;
    $params['s4'] = $like;
}

$sql .= " GROUP BY s.id ORDER BY s.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

$flashSuccess = isset($_GET['deleted']) ? 'Student deleted successfully.' : '';
$flashError   = isset($_GET['error'])   ? urldecode($_GET['error'])       : '';
$flashNotice  = isset($_GET['notice'])  ? urldecode($_GET['notice'])      : '';

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Management</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <?php if ($flashSuccess): ?>
            <div class="alert-success"><?php echo e($flashSuccess); ?></div>
        <?php endif; ?>
        <?php if ($flashError): ?>
            <div class="alert-error"><?php echo e($flashError); ?></div>
        <?php endif; ?>
        <?php if ($flashNotice): ?>
            <div class="alert-warning"><?php echo e($flashNotice); ?></div>
        <?php endif; ?>
        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Students</h2>
                </div>
                <?php if (can('create', 'module_students')): ?>
                <a href="<?php echo BASE_URL; ?>/modules/admin/users/create.php?role=STUDENT" class="primary-btn">
                    + Add Student
                </a>
                <?php endif; ?>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search student..." value="<?php echo e($search); ?>">
                    <button type="submit">Search</button>
                </div>
            </form>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Code</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Branches</th>
                        <th>Classes</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $student): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($student['student_code']); ?></td>
                            <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                            <td data-label="Email"><?php echo e($student['email']); ?></td>
                            <td data-label="Branches"><?php echo e($student['branches']); ?></td>
                            <td data-label="Classes"><?php echo e($student['classes']); ?></td>
                            <td data-label="Status"><?php echo e($student['status']); ?></td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="<?php echo BASE_URL; ?>/modules/account/profile.php?student_id=<?php echo e($student['id']); ?>">View</a>
                                    <?php if (can('edit', 'module_students')): ?>
                                    <a href="edit.php?id=<?php echo e($student['id']); ?>">Edit</a>
                                    <form method="post" action="toggle-status.php" style="display:contents;" onsubmit="return confirm('Change this student status?');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($student['id']); ?>">
                                        <button type="submit" class="btn-link <?php echo $student['status'] === 'ACTIVE' ? 'action-danger' : ''; ?>">
                                            <?php echo $student['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (can('delete', 'module_students')): ?>
                                    <form method="post" action="delete.php" style="display:contents;" onsubmit="return confirm('Permanently delete this student? Attendance records will also be removed. This cannot be undone.');">
                                        <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                        <input type="hidden" name="id" value="<?php echo e($student['id']); ?>">
                                        <button type="submit" class="btn-link action-danger">Delete</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($students)): ?>
                        <tr>
                            <td data-label="" colspan="7">No students found.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>