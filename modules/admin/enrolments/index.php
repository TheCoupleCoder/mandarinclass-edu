<?php
/**
 * Admin — public registration queue.
 *
 * Everything that came in through modules/public/enroll.php, grouped by what
 * the admin has to do about it. The default tab is "Awaiting review", because
 * that is the only tab with work in it; the others are there to answer "what
 * happened to that family's registration".
 *
 * Permissions ride on module_students rather than a new module key: approving a
 * registration creates a student and enrols them, so anyone allowed to create
 * students is by definition allowed to do this, and anyone who is not, is not.
 * Adding a module_enrolments key would mean a new row in the permission matrix
 * that every existing admin starts out failing.
 *
 * Not gated on feature_public_enrollment: switching the public form off must
 * not strand the registrations already sitting in the queue.
 */

$pageTitle = 'Registrations';

require_once __DIR__ . '/../../../includes/header.php';

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_students');
require_permission('view', 'module_students');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/enrolment-review.php';

$db  = new Database();
$pdo = $db->connect();

ensure_enrolment_schema($pdo);

/* ------------------------------------------------------------------ tabs -- */

// REVIEW is a pseudo-status covering the two that need a decision, so the tab
// the admin lives in is one click rather than two.
$tabs = [
    'REVIEW'    => 'Awaiting review',
    'PENDING'   => 'Awaiting payment',
    'COMPLETED' => 'Completed',
    'REJECTED'  => 'More proof needed',
    'ALL'       => 'All',
];

$tab = strtoupper(trim($_GET['tab'] ?? 'REVIEW'));
if (!isset($tabs[$tab])) {
    $tab = 'REVIEW';
}

// Branch admin: the queue, the tab counts and every row below cover only
// registrations for their own branch.
$countParams = [];
$countSql = "SELECT status, COUNT(*) AS cnt FROM enrolment_submissions WHERE 1 = 1"
    . branch_scope_sql('branch_id', $countParams) . " GROUP BY status";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($countParams);

$counts = array_fill_keys(array_keys($tabs), 0);
foreach ($countStmt->fetchAll() as $row) {
    $status = (string)$row['status'];
    $cnt    = (int)$row['cnt'];
    $counts['ALL'] += $cnt;
    if (enrolment_awaiting_review($status)) {
        $counts['REVIEW'] += $cnt;
    }
    if (isset($counts[$status])) {
        $counts[$status] += $cnt;
    }
}

/* ------------------------------------------------------------------ rows -- */

$where  = 'WHERE 1 = 1';
$params = [];
if ($tab === 'REVIEW') {
    $where .= " AND es.status IN ('AMEND','PAID')";
} elseif ($tab !== 'ALL') {
    $where .= " AND es.status = :status";
    $params['status'] = $tab;
}
$where .= branch_scope_sql('es.branch_id', $params);

$stmt = $pdo->prepare("
    SELECT es.id, es.reference_code, es.status, es.full_name, es.email, es.mobile_number,
           es.guardian_name, es.guardian_email, es.enrol_for, es.date_of_birth,
           es.amount_due, es.amount_paid, es.paid_at, es.created_at, es.rejection_count,
           es.created_student_id,
           b.branch_name,
           c.class_name, cs.day_of_week, cs.start_time, cs.end_time, c.is_online,
           (SELECT COUNT(*) FROM enrolment_payment_proofs p WHERE p.submission_id = es.id) AS proof_count
    FROM enrolment_submissions es
    LEFT JOIN branches b        ON es.branch_id = b.id
    LEFT JOIN class_sessions cs ON es.class_session_id = cs.id
    LEFT JOIN classes c         ON cs.class_id = c.id
    $where
    -- AMEND first: those people have already been kept waiting once.
    ORDER BY FIELD(es.status,'AMEND','PAID','PENDING','REJECTED','COMPLETED','CANCELLED'),
             es.created_at DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

require_once __DIR__ . '/../../../includes/sidebar.php';
?>

<main class="main-content">
    <div class="topbar">
        <div>
            <h1>Registrations</h1>
            <p class="muted-text" style="margin:4px 0 0;">
                Enrolment requests submitted from the public website.
            </p>
        </div>
    </div>

    <div class="page-content">

        <?php flash_render(); ?>

        <div style="display:flex;gap:4px;margin-bottom:20px;border-bottom:2px solid var(--border);flex-wrap:wrap;">
            <?php foreach ($tabs as $val => $label): ?>
                <?php $isActive = $tab === $val; ?>
                <a href="?tab=<?php echo $val; ?>"
                   style="padding:10px 20px;font-weight:600;font-size:14px;border-bottom:2px solid <?php echo $isActive ? 'var(--primary)' : 'transparent'; ?>;margin-bottom:-2px;color:<?php echo $isActive ? 'var(--primary)' : 'var(--text-muted)'; ?>;text-decoration:none;display:flex;align-items:center;gap:8px;">
                    <?php echo e($label); ?>
                    <?php if ($counts[$val] > 0): ?>
                        <span style="background:<?php echo $val === 'REVIEW' ? 'var(--danger)' : 'var(--border)'; ?>;color:<?php echo $val === 'REVIEW' ? '#fff' : 'var(--text-muted)'; ?>;border-radius:10px;padding:1px 8px;font-size:11px;font-weight:700;">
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
                        <?php echo count($rows); ?> registration<?php echo count($rows) === 1 ? '' : 's'; ?>
                    </p>
                </div>
            </div>

            <?php if (!$rows): ?>
                <p style="text-align:center;color:var(--text-muted);padding:40px 0;">
                    <?php if ($tab === 'REVIEW'): ?>
                        Nothing waiting for a decision — the queue is clear.
                    <?php else: ?>
                        No registrations in this tab yet.
                    <?php endif; ?>
                </p>
            <?php else: ?>
                <div class="table-scroll">
                    <table>
                        <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Student</th>
                            <th>Class requested</th>
                            <th>Contact</th>
                            <th>Paid</th>
                            <th>Receipts</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <td data-label="Reference" style="white-space:nowrap;">
                                    <strong style="font-family:ui-monospace,Menlo,Consolas,monospace;">
                                        <?php echo e((string)$r['reference_code']); ?>
                                    </strong><br>
                                    <span class="muted-text" style="font-size:12px;">
                                        <?php echo e(date('j M Y', strtotime((string)$r['created_at']))); ?>
                                    </span>
                                </td>

                                <td data-label="Student">
                                    <?php echo e((string)$r['full_name']); ?>
                                    <?php if ($r['enrol_for'] === 'CHILD' && $r['guardian_name']): ?>
                                        <br><span class="muted-text" style="font-size:12px;">
                                            Guardian: <?php echo e((string)$r['guardian_name']); ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td data-label="Class requested" style="font-size:13px;">
                                    <?php if ($r['class_name']): ?>
                                        <?php echo e(enrolment_session_label($r)); ?><br>
                                    <?php else: ?>
                                        <span class="muted-text">No class chosen</span><br>
                                    <?php endif; ?>
                                    <span class="muted-text" style="font-size:12px;">
                                        <?php echo e((string)($r['branch_name'] ?? '—')); ?>
                                    </span>
                                </td>

                                <td data-label="Contact" style="font-size:13px;">
                                    <?php echo e((string)$r['email']); ?><br>
                                    <span class="muted-text"><?php echo e((string)$r['mobile_number']); ?></span>
                                </td>

                                <td data-label="Paid" style="white-space:nowrap;">
                                    <?php if ($r['paid_at']): ?>
                                        RM <?php echo e(number_format((float)$r['amount_paid'], 2)); ?><br>
                                        <span class="muted-text" style="font-size:12px;">
                                            <?php echo e(date('j M, g:i a', strtotime((string)$r['paid_at']))); ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="muted-text">—</span>
                                    <?php endif; ?>
                                </td>

                                <td data-label="Receipts" style="text-align:center;">
                                    <?php echo (int)$r['proof_count']; ?>
                                    <?php if ((int)$r['rejection_count'] > 0): ?>
                                        <br><span class="pill pill-danger" style="font-size:11px;">
                                            bounced <?php echo (int)$r['rejection_count']; ?>×
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td data-label="Status"><?php echo enrolment_status_pill((string)$r['status']); ?></td>

                                <td data-label="Action" style="white-space:nowrap;">
                                    <a class="btn btn-sm btn-primary"
                                       href="<?php echo BASE_URL; ?>/modules/admin/enrolments/view.php?id=<?php echo (int)$r['id']; ?>">
                                        <?php echo enrolment_awaiting_review((string)$r['status']) ? 'Review' : 'View'; ?>
                                    </a>
                                    <?php if ($r['created_student_id']): ?>
                                        <a class="btn btn-sm"
                                           href="<?php echo BASE_URL; ?>/modules/admin/students/edit.php?id=<?php echo (int)$r['created_student_id']; ?>">
                                            Student
                                        </a>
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
