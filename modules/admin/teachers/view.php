<?php
$pageTitle = 'View Teacher';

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
        t.*,
        u.full_name,
        u.email,
        u.mobile_number,
        u.gender,
        u.date_of_birth
    FROM teachers t
    INNER JOIN users u ON t.user_id = u.id
    WHERE t.id = :id
    LIMIT 1
");
$stmt->execute(['id' => $id]);
$teacher = $stmt->fetch();

if (!$teacher) {
    redirect('modules/admin/teachers/index.php');
}

$branchStmt = $pdo->prepare("
    SELECT b.branch_code, b.branch_name
    FROM teacher_branches tb
    INNER JOIN branches b ON tb.branch_id = b.id
    WHERE tb.teacher_id = :teacher_id
    ORDER BY b.branch_name ASC
");
$branchStmt->execute(['teacher_id' => $id]);
$branches = $branchStmt->fetchAll();

$avatarFile = get_user_avatar($pdo, (int)$teacher['user_id']);

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <h1>View Teacher</h1>
    </div>

    <div class="page-content">
        <div class="content-card">
            <div class="profile-identity" style="margin-bottom:18px;">
                <?php echo render_avatar($avatarFile, $teacher['full_name'], 'avatar-lg'); ?>
                <div>
                    <h2 style="margin:0 0 4px;"><?php echo e($teacher['full_name']); ?></h2>
                    <p class="muted-text" style="margin:0;">Employee Code: <strong><?php echo e($teacher['employee_code']); ?></strong></p>
                </div>
            </div>

            <div class="detail-grid">
                <div class="detail-item">
                    <span class="detail-label">Employee Code</span>
                    <span class="detail-value"><?php echo e($teacher['employee_code']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Email</span>
                    <span class="detail-value"><?php echo e($teacher['email']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Mobile</span>
                    <span class="detail-value"><?php echo e($teacher['mobile_number'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Gender</span>
                    <span class="detail-value"><?php echo e($teacher['gender'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Specialization</span>
                    <span class="detail-value"><?php echo e($teacher['specialization'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Years of Experience</span>
                    <span class="detail-value"><?php echo e($teacher['years_of_experience']); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Hourly Rate</span>
                    <span class="detail-value"><?php echo e($teacher['hourly_rate'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Join Date</span>
                    <span class="detail-value"><?php echo e($teacher['join_date'] ?: '—'); ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Status</span>
                    <span class="detail-value"><?php echo e($teacher['status']); ?></span>
                </div>
            </div>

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

            <h3>Qualifications</h3>
            <p><?php echo nl2br(e($teacher['qualifications'])); ?></p>

            <h3>Biography</h3>
            <p><?php echo nl2br(e($teacher['biography'])); ?></p>

            <a href="edit.php?id=<?php echo e($teacher['id']); ?>" class="primary-btn">
                Edit Teacher
            </a>

            <a href="index.php" class="ml-10">Back</a>
        </div>
    </div>

<?php require_once __DIR__ . '/../../../includes/footer.php'; ?>