<?php
/**
 * Admin — teacher applications from the public "Teach with us" form.
 *
 * ADMIN and SUPER_ADMIN only (teacher_application_can_review()). BRANCH_ADMIN
 * is turned away even though they can see Teachers: approving sets pay and
 * creates a login, which is a head-office decision.
 *
 * Not gated on feature_teacher_applications: switching the public form off
 * must not strand applications already in the queue.
 */

$pageTitle = 'Teacher Applications';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/teacher-applications.php';

if (!teacher_application_can_review()) {
    redirect('modules/admin/teachers/index.php');
}

$db  = new Database();
$pdo = $db->connect();
ensure_teacher_applications_schema($pdo);

$tabs = [
    'NEW'      => 'Awaiting review',
    'APPROVED' => 'Approved',
    'REJECTED' => 'Not taken forward',
    'ALL'      => 'All',
];
$tab = strtoupper(trim($_GET['tab'] ?? 'NEW'));
if (!isset($tabs[$tab])) {
    $tab = 'NEW';
}

$counts = array_fill_keys(array_keys($tabs), 0);
foreach ($pdo->query("SELECT status, COUNT(*) AS cnt FROM teacher_applications GROUP BY status")->fetchAll() as $row) {
    $counts['ALL'] += (int)$row['cnt'];
    if (isset($counts[$row['status']])) {
        $counts[$row['status']] = (int)$row['cnt'];
    }
}

$params = [];
$where  = '';
if ($tab !== 'ALL') {
    $where = 'WHERE status = :status';
    $params['status'] = $tab;
}
$stmt = $pdo->prepare("
    SELECT id, reference_code, status, full_name, email, mobile_number, years_of_experience,
           specialization, teaching_format, preferred_branch_ids, created_at, created_teacher_id
    FROM teacher_applications
    $where
    ORDER BY FIELD(status, 'NEW', 'APPROVED', 'REJECTED'), created_at DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$formats = teacher_application_format_options();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <?php
            $breadcrumbs = [
                ['label' => 'Teachers', 'href' => BASE_URL . '/modules/admin/teachers/index.php'],
                ['label' => 'Applications'],
            ];
            require __DIR__ . '/../../../includes/partials/breadcrumb.php';
            ?>
            <h1>Teacher Applications</h1>
            <p class="muted-text" style="margin:4px 0 0;">
                Submitted from the public “Teach with us” page. Nothing becomes an account until you approve it.
            </p>
        </div>
    </div>

    <div class="page-content">
        <?php flash_render(); ?>

        <?php if (empty(get_feature_flags()['feature_teacher_applications'])): ?>
            <div class="alert-notice">
                The public form is <strong>switched off</strong> — visitors cannot apply yet.
                <?php if (current_user_role() === ROLE_SUPER_ADMIN): ?>
                    Turn on “Public Teacher Applications” in Release Control, or
                    <a href="<?php echo BASE_URL; ?>/modules/public/teach-with-us.php" target="_blank" rel="noopener">preview the form</a>.
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div style="display:flex;gap:4px;margin-bottom:20px;border-bottom:2px solid var(--border);flex-wrap:wrap;">
            <?php foreach ($tabs as $val => $label): ?>
                <?php $isActive = $tab === $val; ?>
                <a href="?tab=<?php echo $val; ?>"
                   style="padding:10px 20px;font-weight:600;font-size:14px;border-bottom:2px solid <?php echo $isActive ? 'var(--primary)' : 'transparent'; ?>;margin-bottom:-2px;color:<?php echo $isActive ? 'var(--primary)' : 'var(--text-muted)'; ?>;text-decoration:none;display:flex;align-items:center;gap:8px;">
                    <?php echo e($label); ?>
                    <?php if ($counts[$val] > 0): ?>
                        <span style="background:<?php echo $val === 'NEW' ? 'var(--danger)' : 'var(--border)'; ?>;color:<?php echo $val === 'NEW' ? '#fff' : 'var(--text-muted)'; ?>;border-radius:10px;padding:1px 8px;font-size:11px;font-weight:700;">
                            <?php echo (int)$counts[$val]; ?>
                        </span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="content-card">
            <div class="page-title-row" style="margin-bottom:20px;">
                <div>
                    <h2 style="margin:0 0 2px;"><?php echo e($tabs[$tab]); ?></h2>
                    <p class="muted-text" style="margin:0;">
                        <?php echo count($rows); ?> application<?php echo count($rows) === 1 ? '' : 's'; ?>
                    </p>
                </div>
            </div>

            <?php if (!$rows): ?>
                <p style="text-align:center;color:var(--text-muted);padding:40px 0;">
                    <?php echo $tab === 'NEW' ? 'Nothing waiting for a decision — the queue is clear.' : 'No applications in this tab yet.'; ?>
                </p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Applicant</th>
                            <th>Experience</th>
                            <th>Where</th>
                            <th>Contact</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <?php $branchNames = teacher_application_branch_names($pdo, (string)$r['preferred_branch_ids']); ?>
                            <tr>
                                <td data-label="Reference" style="white-space:nowrap;">
                                    <strong style="font-family:ui-monospace,Menlo,Consolas,monospace;"><?php echo e((string)$r['reference_code']); ?></strong><br>
                                    <span class="muted-text" style="font-size:12px;"><?php echo e(date('j M Y', strtotime((string)$r['created_at']))); ?></span>
                                </td>
                                <td data-label="Applicant">
                                    <?php echo e((string)$r['full_name']); ?>
                                    <?php if ($r['specialization']): ?>
                                        <br><span class="muted-text" style="font-size:12px;"><?php echo e((string)$r['specialization']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Experience"><?php echo (int)$r['years_of_experience']; ?> yr<?php echo (int)$r['years_of_experience'] === 1 ? '' : 's'; ?></td>
                                <td data-label="Where" style="font-size:13px;">
                                    <?php echo e($formats[$r['teaching_format']] ?? ''); ?><br>
                                    <span class="muted-text" style="font-size:12px;"><?php echo e($branchNames ? implode(', ', $branchNames) : '—'); ?></span>
                                </td>
                                <td data-label="Contact" style="font-size:13px;">
                                    <?php echo e((string)$r['email']); ?><br>
                                    <span class="muted-text"><?php echo e((string)$r['mobile_number']); ?></span>
                                </td>
                                <td data-label="Status"><?php echo teacher_application_status_pill((string)$r['status']); ?></td>
                                <td data-label="Action" style="white-space:nowrap;">
                                    <a class="btn btn-sm btn-primary" href="application.php?id=<?php echo (int)$r['id']; ?>">
                                        <?php echo $r['status'] === 'NEW' ? 'Review' : 'View'; ?>
                                    </a>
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
