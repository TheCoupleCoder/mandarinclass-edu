<?php

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

if (current_user_role() !== ROLE_SUPER_ADMIN && current_user_role() !== ROLE_ADMIN) {
    redirect('index.php');
}
require_feature('module_classes');
require_permission('edit', 'module_classes');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('modules/admin/classes/index.php');
}

enforce_csrf_protection();

require_once __DIR__ . '/../../../config/database.php';

$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    redirect('modules/admin/classes/index.php');
}

$db  = new Database();
$pdo = $db->connect();

$stmt = $pdo->prepare("SELECT id, class_code, class_name, status, start_date, end_date FROM classes WHERE id = :id LIMIT 1");
$stmt->execute(['id' => $id]);
$class = $stmt->fetch();

if (!$class) {
    redirect('modules/admin/classes/index.php');
}

$today = app_today();

// Closing archives the class: stamp today as the end date if one isn't already
// set, and deactivate it. History is preserved; it can be reopened via Activate.
$endDate = (!empty($class['end_date']) && $class['end_date'] !== '0000-00-00')
    ? $class['end_date']
    : $today;

// Never stamp an end date earlier than the start date (e.g. closing a class that
// hasn't started yet), which would invert the period and reject all attendance.
if (!empty($class['start_date']) && $class['start_date'] !== '0000-00-00' && $endDate < $class['start_date']) {
    $endDate = $class['start_date'];
}

$pdo->prepare("
    UPDATE classes
    SET status = 'INACTIVE', end_date = :end_date
    WHERE id = :id
")->execute(['end_date' => $endDate, 'id' => $id]);

audit_log('CLOSE_CLASS', 'CLASSES',
    'Closed class ID ' . $id . ' (' . $class['class_code'] . ' ' . $class['class_name'] . '), end date ' . $endDate);

flash_set('success', 'Class closed and archived.');
redirect('modules/admin/classes/index.php');
