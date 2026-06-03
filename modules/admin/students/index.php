<?php
$pageTitle = 'Student Management';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_students');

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
    $sql .= "
        WHERE u.full_name LIKE :search
           OR u.email LIKE :search
           OR s.student_code LIKE :search
           OR u.mobile_number LIKE :search
    ";
    $params['search'] = '%' . $search . '%';
}

$sql .= " GROUP BY s.id ORDER BY s.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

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
        <div class="content-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <h2>Students</h2>
                <a href="create.php" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                    + Add Student
                </a>
            </div>

            <form method="get" style="margin-bottom:20px;">
                <input
                    type="text"
                    name="search"
                    placeholder="Search student..."
                    value="<?php echo e($search); ?>"
                    style="padding:10px;width:320px;border:1px solid #ddd;border-radius:8px;"
                >
                <button type="submit" style="padding:10px 16px;border:none;background:#102a43;color:white;border-radius:8px;">
                    Search
                </button>
            </form>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;">
                    <thead>
                    <tr style="background:#f4f7fb;">
                        <th style="padding:12px;text-align:left;">Code</th>
                        <th style="padding:12px;text-align:left;">Name</th>
                        <th style="padding:12px;text-align:left;">Email</th>
                        <th style="padding:12px;text-align:left;">Branches</th>
                        <th style="padding:12px;text-align:left;">Classes</th>
                        <th style="padding:12px;text-align:left;">Status</th>
                        <th style="padding:12px;text-align:left;">Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($students as $student): ?>
                        <tr style="border-bottom:1px solid #eee;">
                            <td style="padding:12px;"><?php echo e($student['student_code']); ?></td>
                            <td style="padding:12px;"><?php echo e($student['full_name']); ?></td>
                            <td style="padding:12px;"><?php echo e($student['email']); ?></td>
                            <td style="padding:12px;"><?php echo e($student['branches']); ?></td>
                            <td style="padding:12px;"><?php echo e($student['classes']); ?></td>
                            <td style="padding:12px;"><?php echo e($student['status']); ?></td>
                            <td style="padding:12px;">
                                <a href="view.php?id=<?php echo e($student['id']); ?>">View</a>
                                |
                                <a href="edit.php?id=<?php echo e($student['id']); ?>">Edit</a>
                                |
                                <form method="post" action="toggle-status.php" style="display:inline;" onsubmit="return confirm('Change this student status?');">
                                    <input type="hidden" name="csrf_token" value="<?php echo csrf_token(); ?>">
                                    <input type="hidden" name="id" value="<?php echo e($student['id']); ?>">
                                    <button type="submit" style="background:none;border:none;color:#102a43;cursor:pointer;padding:0;font-size:inherit;">
                                        <?php echo $student['status'] === 'ACTIVE' ? 'Deactivate' : 'Activate'; ?>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <?php if (empty($students)): ?>
                        <tr>
                            <td colspan="7" style="padding:14px;">No students found.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>