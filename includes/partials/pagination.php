<?php
/**
 * Shared pagination control (Prev / windowed page numbers / Next) plus a
 * "Showing X–Y of Z" line. Expects in scope: $page, $perPage, $total,
 * $totalPages (the shape returned by paginate()). Preserves every current
 * query-string param except the page one, so filters/search survive page changes.
 *
 * Set $pagParam before including to drive a second paginated table on the same
 * page from its own query param (e.g. 'mpage'), so the two don't move together.
 * Defaults to 'page'. Set $pagHash (e.g. '#missing-attendance') to land back on
 * that section instead of the top of the page. Both are unset afterwards, so
 * each include states its own.
 */
$pagParam = $pagParam ?? 'page';
$pagHash  = $pagHash  ?? '';

$pagBaseParams = $_GET;
unset($pagBaseParams[$pagParam]);

$pagUrl = static function (int $p) use ($pagBaseParams, $pagParam, $pagHash): string {
    $args = $pagBaseParams;
    if ($p > 1) {
        $args[$pagParam] = $p;
    } else {
        unset($args[$pagParam]);
    }
    return '?' . http_build_query($args) . $pagHash;
};

$pagShownFrom = $total > 0 ? (($page - 1) * $perPage) + 1 : 0;
$pagShownTo   = min($page * $perPage, $total);
?>
<div style="display:flex;align-items:center;justify-content:space-between;margin-top:16px;flex-wrap:wrap;gap:12px;">
    <p class="muted-text" style="margin:0;font-size:13px;">
        Showing <?php echo $pagShownFrom; ?>–<?php echo $pagShownTo; ?> of <?php echo $total; ?>
    </p>

    <?php if ($totalPages > 1): ?>
    <div class="pagination" style="margin-top:0;">
        <?php if ($page > 1): ?>
            <a href="<?php echo e($pagUrl($page - 1)); ?>">&larr; Prev</a>
        <?php else: ?>
            <span class="disabled">&larr; Prev</span>
        <?php endif; ?>

        <?php
        // Windowed page numbers: first, last, and current ±2, with … gaps —
        // keeps the control short even when there are hundreds of pages.
        $pagPrevShown = null;
        for ($p = 1; $p <= $totalPages; $p++):
            if ($p !== 1 && $p !== $totalPages && abs($p - $page) > 2) {
                continue;
            }
            if ($pagPrevShown !== null && $p - $pagPrevShown > 1): ?>
                <span class="disabled">&hellip;</span>
            <?php endif;
            $pagPrevShown = $p;
        ?>
            <?php if ($p === $page): ?>
                <span class="current"><?php echo $p; ?></span>
            <?php else: ?>
                <a href="<?php echo e($pagUrl($p)); ?>"><?php echo $p; ?></a>
            <?php endif; ?>
        <?php endfor; ?>

        <?php if ($page < $totalPages): ?>
            <a href="<?php echo e($pagUrl($page + 1)); ?>">Next &rarr;</a>
        <?php else: ?>
            <span class="disabled">Next &rarr;</span>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php unset($pagParam, $pagHash); // each include declares its own
