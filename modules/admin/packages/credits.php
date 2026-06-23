<?php
$pageTitle = 'Student Credits';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_packages');
require_permission('view', 'module_packages');

require_once __DIR__ . '/../../../config/database.php';

$db  = new Database();
$pdo = $db->connect();

ensure_packages_schema($pdo); // DDL — outside any transaction
ensure_credits_schema($pdo);  // DDL — outside any transaction

$search = trim($_GET['search'] ?? '');

// Students with their net credit total across all branches/levels.
$sql = "
    SELECT
        s.id,
        s.student_code,
        s.status,
        u.full_name,
        u.email,
        COALESCE(SUM(cl.delta), 0) AS net_credits,
        COUNT(DISTINCT CONCAT(cl.branch_id, '-', cl.level_id)) AS bucket_count
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    LEFT JOIN credit_ledger cl ON cl.student_id = s.id
";
$params = [];
if ($search !== '') {
    $sql .= "
        WHERE u.full_name LIKE :s1
           OR u.email LIKE :s2
           OR s.student_code LIKE :s3
    ";
    $params['s1'] = '%' . $search . '%';
    $params['s2'] = '%' . $search . '%';
    $params['s3'] = '%' . $search . '%';
}
$sql .= " GROUP BY s.id, s.student_code, s.status, u.full_name, u.email ORDER BY u.full_name";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>Student Credits</h1>
        <div class="user-info">
            Welcome, <?php echo e($_SESSION['full_name'] ?? 'Admin'); ?>
            <a href="<?php echo BASE_URL; ?>/logout.php">Logout</a>
        </div>
    </div>

    <div class="page-content">
        <p><a href="index.php">&larr; Back to Packages</a></p>

        <div class="content-card">
            <div class="page-title-row">
                <div>
                    <h2>Credits by Student</h2>
                    <p class="muted-text">
                        Net credits = total purchased minus attended. Negative means the student
                        attended more classes than they paid credits for.
                    </p>
                </div>
            </div>

            <form method="get">
                <div class="search-bar" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search student by name, code, email..." value="<?php echo e($search); ?>">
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
                        <th>Credit Buckets</th>
                        <th>Net Credits</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($students)): ?>
                        <tr><td data-label="" colspan="6">No students found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($students as $st): ?>
                        <tr>
                            <td data-label="Code"><?php echo e($st['student_code']); ?></td>
                            <td data-label="Name"><?php echo e($st['full_name']); ?></td>
                            <td data-label="Email"><?php echo e($st['email']); ?></td>
                            <td data-label="Credit Buckets"><?php echo (int)$st['bucket_count']; ?></td>
                            <td data-label="Net Credits">
                                <strong style="color:<?php echo (int)$st['net_credits'] < 0 ? '#b00020' : 'inherit'; ?>">
                                    <?php echo (int)$st['net_credits']; ?>
                                </strong>
                            </td>
                            <td data-label="">
                                <div class="table-actions">
                                    <a href="credit-student.php?student_id=<?php echo e($st['id']); ?>">Manage Credits</a>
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
