<?php
// Teacher attendance report = check-in / hours (teacher-hours.php) + classes
// taught per teacher (attendance-report.php?view=teachers). $reportTab is set
// by the including page: 'hours' or 'classes'.
$reportTabs = [
    'hours'   => ['label' => 'Check-in & hours', 'href' => 'teacher-hours.php'],
    'classes' => ['label' => 'Classes taught by teacher', 'href' => 'attendance-report.php?view=teachers'],
];
require __DIR__ . '/report_tabs.php';
