<?php
$pageTitle = 'View Student';

require_once __DIR__ . '/../../../includes/header.php';

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}

require_once __DIR__ . '/../../../config/database.php';

$db = new Database();
$pdo = $db->connect();

$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("
    SELECT 
        s.*,
        u.full_name,
        u.email,
        u.mobile_number,
        u.gender,
        u.date_of_birth,
        u.id_number,
        u.address1,
        u.address2,
        u.address3,
        u.address4,
        u.postcode,
        u.country
    FROM students s
    INNER JOIN users u ON s.user_id = u.id
    WHERE s.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$student = $stmt->fetch();

if (!$student) {
    redirect('modules/admin/students/index.php');
}

$branchStmt = $pdo->prepare("
    SELECT b.branch_code, b.branch_name
    FROM student_branches sb
    INNER JOIN branches b ON sb.branch_id = b.id
    WHERE sb.student_id = :student_id
    ORDER BY b.branch_name ASC
");
$branchStmt->execute(['student_id' => $id]);
$branches = $branchStmt->fetchAll();

$classStmt = $pdo->prepare("
    SELECT 
        c.class_code,
        c.class_name,
        c.day_of_week,
        c.start_time,
        c.end_time,
        b.branch_name,
        u.full_name AS teacher_name
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE sc.student_id = :student_id
    ORDER BY c.day_of_week, c.start_time
");
$classStmt->execute(['student_id' => $id]);
$classes = $classStmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>View Student</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <h2><?php echo e($student['full_name']); ?></h2>

            <p><strong>Student Code:</strong> <?php echo e($student['student_code']); ?></p>
            <p><strong>Email:</strong> <?php echo e($student['email']); ?></p>
            <p><strong>Mobile:</strong> <?php echo e($student['mobile_number']); ?></p>
            <p><strong>Gender:</strong> <?php echo e($student['gender']); ?></p>
            <p><strong>Date of Birth:</strong> <?php echo e($student['date_of_birth']); ?></p>
            <p><strong>ID Number:</strong> <?php echo e($student['id_number']); ?></p>
            <p><strong>Enrollment Date:</strong> <?php echo e($student['enrollment_date']); ?></p>
            <p><strong>Status:</strong> <?php echo e($student['status']); ?></p>

            <h3>Address</h3>
            <p>
                <?php echo e($student['address1']); ?><br>
                <?php echo e($student['address2']); ?><br>
                <?php echo e($student['address3']); ?><br>
                <?php echo e($student['address4']); ?><br>
                <?php echo e($student['postcode']); ?><br>
                <?php echo e($student['country']); ?>
            </p>

            <h3>Branches</h3>
            <?php if (empty($branches)): ?>
                <p>No branch assigned.</p>
            <?php else: ?>
                <ul>
                    <?php foreach ($branches as $branch): ?>
                        <li><?php echo e($branch['branch_name']); ?> (<?php echo e($branch['branch_code']); ?>)</li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <h3>Classes</h3>
            <?php if (empty($classes)): ?>
                <p>No class assigned.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table style="width:100%;border-collapse:collapse;">
                        <thead>
                        <tr style="background:#f4f7fb;">
                            <th style="padding:12px;text-align:left;">Class</th>
                            <th style="padding:12px;text-align:left;">Branch</th>
                            <th style="padding:12px;text-align:left;">Teacher</th>
                            <th style="padding:12px;text-align:left;">Schedule</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($classes as $class): ?>
                            <tr style="border-bottom:1px solid #eee;">
                                <td style="padding:12px;">
                                    <?php echo e($class['class_name']); ?>
                                    <br>
                                    <small><?php echo e($class['class_code']); ?></small>
                                </td>
                                <td style="padding:12px;"><?php echo e($class['branch_name']); ?></td>
                                <td style="padding:12px;"><?php echo e($class['teacher_name'] ?? '-'); ?></td>
                                <td style="padding:12px;">
                                    <?php echo e($class['day_of_week']); ?>
                                    <?php echo e(substr($class['start_time'], 0, 5)); ?>
                                    -
                                    <?php echo e(substr($class['end_time'], 0, 5)); ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3>Remarks</h3>
            <p><?php echo nl2br(e($student['remarks'])); ?></p>

            <a href="edit.php?id=<?php echo e($student['id']); ?>" style="background:#25CBD6;color:white;padding:10px 16px;border-radius:8px;text-decoration:none;font-weight:bold;">
                Edit Student
            </a>

            <a href="index.php" style="margin-left:10px;">Back</a>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>