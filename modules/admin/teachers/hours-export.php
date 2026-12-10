<?php
/**
 * CSV of every class each teacher taught in a month, with their own check-in,
 * check-out and hours (teacher_session_clock). Branch admins get their own
 * branch's teachers only. ?month=YYYY-MM (default this month).
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_once __DIR__ . '/../../../includes/functions.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_teachers');
require_permission('view', 'module_teachers');

require_once __DIR__ . '/../../../config/database.php';
$pdo = (new Database())->connect();
ensure_teacher_clock_table($pdo);

$month = $_GET['month'] ?? date('Y-m', app_now());
if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
    $month = date('Y-m', app_now());
}
$start = $month . '-01';
$end = min(date('Y-m-t', strtotime($start)), app_today());

$p = [];
$sql = "SELECT t.id, t.employee_code, u.full_name FROM teachers t JOIN users u ON u.id = t.user_id WHERE 1 = 1";
if (is_branch_scoped()) {
    $sql .= " AND t.id IN (SELECT teacher_id FROM teacher_branches WHERE 1 = 1" . branch_scope_sql('branch_id', $p) . ")";
}
$q = $pdo->prepare($sql . " ORDER BY u.full_name");
$q->execute($p);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="teacher-hours-' . $month . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Chinese names correctly
fputcsv($out, ['Teacher', 'Code', 'Date', 'Class', 'Where', 'Scheduled start', 'Scheduled end', 'Checked in', 'Checked out', 'Hours', 'Status']);
foreach ($q->fetchAll() as $t) {
    foreach (array_reverse(teacher_hours_log($pdo, (int)$t['id'], $start, $end, is_branch_scoped() ? (current_branch_ids() ?: [0]) : null)) as $r) {
        fputcsv($out, [
            $t['full_name'], $t['employee_code'], $r['date'], $r['class_name'], $r['is_online'] ? 'Online' : $r['branch_name'],
            substr($r['start_time'], 0, 5), substr($r['end_time'], 0, 5),
            $r['check_in'] ? substr($r['check_in'], 11, 5) : '', $r['check_out'] ? substr($r['check_out'], 11, 5) : '',
            $r['minutes'] ? number_format($r['minutes'] / 60, 2) : '', teacher_hours_status($r['status'])[0],
        ]);
    }
}
fclose($out);
audit_log('EXPORT_TEACHER_HOURS', 'TEACHERS', 'Exported teacher hours for ' . $month);
