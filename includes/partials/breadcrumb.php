<?php
/**
 * Shared breadcrumb trail for pages nested under a list (e.g. Billing →
 * Invoice #123), replacing an ad-hoc "← Back to X" link.
 *
 * Expects $breadcrumbs in scope: array of ['label' => string, 'href' => ?string],
 * ordered outer → inner. Href is optional on any crumb; the *last* crumb is
 * always rendered as the current page regardless of whether it has an href.
 * "Dashboard" (role-aware) is prepended automatically — do not include it.
 *
 * Usage — place inside .topbar, above the <h1>:
 *   <?php $breadcrumbs = [
 *       ['label' => 'Billing', 'href' => BASE_URL . '/modules/admin/billing/index.php'],
 *       ['label' => $payment['student_name']],
 *   ]; require __DIR__ . '/../../../includes/partials/breadcrumb.php'; ?>
 */
$bcTrail = array_merge(
    [['label' => 'Dashboard', 'href' => BASE_URL . '/' . dashboard_path_by_role((string)current_user_role())]],
    $breadcrumbs ?? []
);
$bcLast = count($bcTrail) - 1;
?>
<nav class="breadcrumb" aria-label="Breadcrumb">
    <?php foreach ($bcTrail as $bcI => $bcCrumb): ?>
        <?php if ($bcI > 0): ?><span class="breadcrumb-sep">/</span><?php endif; ?>
        <?php if ($bcI < $bcLast && !empty($bcCrumb['href'])): ?>
            <a href="<?php echo e($bcCrumb['href']); ?>"><?php echo e($bcCrumb['label']); ?></a>
        <?php else: ?>
            <span class="breadcrumb-current"><?php echo e($bcCrumb['label']); ?></span>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>
<?php unset($breadcrumbs, $bcTrail, $bcLast, $bcI, $bcCrumb); ?>
