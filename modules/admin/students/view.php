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
        c.id,
        c.class_code,
        c.class_name,
        b.branch_name,
        u.full_name AS teacher_name,
        GROUP_CONCAT(
            CONCAT(cs.day_of_week, ' ', TIME_FORMAT(cs.start_time, '%H:%i'), '-', TIME_FORMAT(cs.end_time, '%H:%i'))
            ORDER BY FIELD(cs.day_of_week, 'MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'), cs.start_time
            SEPARATOR '\n'
        ) AS session_summary
    FROM student_classes sc
    INNER JOIN classes c ON sc.class_id = c.id
    INNER JOIN branches b ON c.branch_id = b.id
    LEFT JOIN teachers t ON c.teacher_id = t.id
    LEFT JOIN users u ON t.user_id = u.id
    LEFT JOIN class_sessions cs ON c.id = cs.class_id AND cs.status = 'ACTIVE'
    WHERE sc.student_id = :student_id
    GROUP BY c.id, c.class_code, c.class_name, b.branch_name, u.full_name
    ORDER BY b.branch_name, c.class_name
");
$classStmt->execute(['student_id' => $id]);
$classes = $classStmt->fetchAll();

$avatarFile = get_user_avatar($pdo, (int)$student['user_id']);

ensure_enrollment_history_table($pdo);
$enrollmentHistory = get_enrollment_history($pdo, $id);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>View Student</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="profile-identity" style="margin-bottom:18px;">
                <?php echo render_avatar($avatarFile, $student['full_name'], 'avatar-lg'); ?>
                <div>
                    <h2 style="margin:0 0 4px;"><?php echo e($student['full_name']); ?></h2>
                    <p class="muted-text" style="margin:0;">Student Code: <strong><?php echo e($student['student_code']); ?></strong></p>
                </div>
            </div>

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
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Class</th>
                            <th>Branch</th>
                            <th>Teacher</th>
                            <th>Sessions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($classes as $class): ?>
                            <tr>
                                <td data-label="Class">
                                    <?php echo e($class['class_name']); ?>
                                    <br>
                                    <small><?php echo e($class['class_code']); ?></small>
                                </td>
                                <td data-label="Branch"><?php echo e($class['branch_name']); ?></td>
                                <td data-label="Teacher"><?php echo e($class['teacher_name'] ?? '-'); ?></td>
                                <td data-label="Sessions">
                                    <?php echo $class['session_summary'] ? nl2br(e($class['session_summary'])) : '<span class="muted-text">No active sessions</span>'; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <h3>Remarks</h3>
            <p><?php echo nl2br(e($student['remarks'])); ?></p>

            <a href="edit.php?id=<?php echo e($student['id']); ?>" class="primary-btn">
                Edit Student
            </a>

            <a href="index.php" style="margin-left:10px;">Back</a>
        </div>

        <div class="content-card">
            <h2>Enrollment History</h2>
            <p class="muted-text" style="margin-bottom:18px;">
                Every period this student was enrolled in a class. An open period (no end date) means they are currently enrolled.
            </p>

            <?php if (empty($enrollmentHistory)): ?>
                <p class="muted-text">No enrollment history recorded.</p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Class</th>
                            <th>Branch</th>
                            <th>Joined</th>
                            <th>Left</th>
                            <th>Status</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($enrollmentHistory as $period): ?>
                            <tr>
                                <td data-label="Class">
                                    <?php echo e($period['class_name']); ?>
                                    <br><small><?php echo e($period['class_code']); ?></small>
                                </td>
                                <td data-label="Branch"><?php echo e($period['branch_name']); ?></td>
                                <td data-label="Joined"><?php echo e($period['start_date']); ?></td>
                                <td data-label="Left"><?php echo e($period['end_date'] ?: '—'); ?></td>
                                <td data-label="Status">
                                    <?php if ($period['end_date'] === null): ?>
                                        <span class="pill pill-success">Active</span>
                                    <?php else: ?>
                                        <span class="pill pill-neutral">Ended</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>