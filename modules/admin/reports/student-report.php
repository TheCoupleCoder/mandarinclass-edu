<?php
$pageTitle = 'Student Report';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$status = $_GET['status'] ?? '';
$branchId = $_GET['branch_id'] ?? '';
$classId = $_GET['class_id'] ?? '';

$branches = $pdo->query("
    SELECT id, branch_name, branch_code
    FROM branches
    ORDER BY branch_name
")->fetchAll();

$classes = $pdo->query("
    SELECT id, class_name, class_code
    FROM classes
    ORDER BY class_name
")->fetchAll();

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
    WHERE 1 = 1
";

$params = [];

if ($status !== '') {
    $sql .= " AND s.status = :status ";
    $params['status'] = $status;
}

if ($branchId !== '') {
    $sql .= " AND sb.branch_id = :branch_id ";
    $params['branch_id'] = $branchId;
}

if ($classId !== '') {
    $sql .= " AND sc.class_id = :class_id ";
    $params['class_id'] = $classId;
}

$sql .= "
    GROUP BY s.id, u.full_name, u.email, u.mobile_number
    ORDER BY u.full_name
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Report</h1>
        <div class="user-info">
            <a href="index.php">Back to Reports</a>
        </div>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2>Students</h2>

            <form method="get" class="filter-form">
                <div>
                    <label>Status</label>
                    <select name="status" class="filter-input" onchange="this.form.submit()">
                        <option value="">All</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>INACTIVE</option>
                    </select>
                </div>

                <div>
                    <label>Branch</label>
                    <select name="branch_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Branches</option>
                        <?php foreach ($branches as $branch): ?>
                            <option value="<?php echo e($branch['id']); ?>" <?php echo (string)$branchId === (string)$branch['id'] ? 'selected' : ''; ?>>
                                <?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label>Class</label>
                    <select name="class_id" class="filter-input" onchange="this.form.submit()">
                        <option value="">All Classes</option>
                        <?php foreach ($classes as $class): ?>
                            <option value="<?php echo e($class['id']); ?>" <?php echo (string)$classId === (string)$class['id'] ? 'selected' : ''; ?>>
                                <?php echo e($class['class_name']); ?> (<?php echo e($class['class_code']); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="self-end">
                    <button type="submit" class="primary-btn">Filter</button>
                </div>
            </form>

            <p class="muted-text">
                Total students found: <strong><?php echo count($students); ?></strong>
            </p>

            <div class="table-scroll">
                <table>
                    <thead>
                    <tr>
                        <th>Student Code</th>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Mobile</th>
                        <th>Branches</th>
                        <th>Classes</th>
                        <th>Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($students)): ?>
                        <tr>
                            <td data-label="" colspan="7">No students found.</td>
                        </tr>
                    <?php endif; ?>

                    <?php foreach ($students as $student): ?>
                        <tr>
                            <td data-label="Student Code"><?php echo e($student['student_code']); ?></td>
                            <td data-label="Name"><?php echo e($student['full_name']); ?></td>
                            <td data-label="Email"><?php echo e($student['email']); ?></td>
                            <td data-label="Mobile"><?php echo e($student['mobile_number']); ?></td>
                            <td data-label="Branches"><?php echo e($student['branches']); ?></td>
                            <td data-label="Classes"><?php echo e($student['classes']); ?></td>
                            <td data-label="Status"><?php echo e($student['status']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>