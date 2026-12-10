<?php
/**
 * Streams one feedback screenshot. uploads/feedback/ is denied to the web, so
 * this is the only way in: the sender of the feedback only.
 *   feedback-file.php?id=<feedback id>&n=<0-based screenshot index>
 */
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/feedback.php';
require_once __DIR__ . '/../../config/database.php';
require_login();

$id = (int)($_GET['id'] ?? 0);
$n  = (int)($_GET['n'] ?? -1);

$pdo = (new Database())->connect();
ensure_feedback_schema($pdo);
$q = $pdo->prepare("SELECT user_id, screenshots FROM portal_feedback WHERE id = :id LIMIT 1");
$q->execute(['id' => $id]);
$row = $q->fetch();

// Only the person who sent the feedback. No staff page shows other people's
// screenshots, and ids are sequential, so an admin allowance would let a
// branch manager walk through everyone's attachments.
$isOwner = $row && (int)$row['user_id'] === (int)($_SESSION['user_id'] ?? 0);
if (!$isOwner) {
    http_response_code(404);
    exit('Not found.');
}
$shots = feedback_screenshot_list($row['screenshots']);
$file  = $shots[$n] ?? null;
$path  = $file ? feedback_upload_dir() . '/' . $file : '';
if (!$file || !is_file($path)) {
    http_response_code(404);
    exit('Not found.');
}

$mimes = array_flip(feedback_shot_types());
header('Content-Type: ' . ($mimes[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: inline; filename="feedback-' . $id . '-' . ($n + 1) . '.' . pathinfo($file, PATHINFO_EXTENSION) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($path);
