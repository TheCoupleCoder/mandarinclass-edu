<?php
/**
 * Tab bar that joins two report pages into one report (Money = payments +
 * deposits; Teacher attendance = check-in & hours + classes taught).
 * Set before including:
 *   $reportTabs = ['key' => ['label' => 'Payments & billing', 'href' => 'transaction-report.php'], ...];
 *   $reportTab  = 'key';   // the active tab
 * The date range is carried across when both pages use start/end dates.
 * Hidden when printing: a PDF is one tab's content.
 */
$carry = array_intersect_key($_GET, array_flip(['start_date', 'end_date', 'branch_id']));
?>
<nav class="rd-pills report-tabs no-print" aria-label="Report sections" style="margin:0 0 18px;">
    <?php foreach ($reportTabs as $tabKey => $tabDef): ?>
        <?php
        $sep  = strpos($tabDef['href'], '?') === false ? '?' : '&';
        $href = $tabDef['href'] . ($carry ? $sep . http_build_query($carry) : '');
        ?>
        <a class="rd-pill" href="<?php echo e($href); ?>" aria-pressed="<?php echo $tabKey === $reportTab ? 'true' : 'false'; ?>"><?php echo e($tabDef['label']); ?></a>
    <?php endforeach; ?>
</nav>
