<?php
// Money report = payments & billing (transaction-report.php) + deposits
// (deposit-report.php). $reportTab is set by the including page: 'payments' or 'deposits'.
$reportTabs = [
    'payments' => ['label' => 'Payments & billing', 'href' => 'transaction-report.php'],
    'deposits' => ['label' => 'Deposits', 'href' => 'deposit-report.php'],
];
require __DIR__ . '/report_tabs.php';
