<?php
/**
 * Taking and viewing attendance were merged into a single per-session screen
 * (view.php), where the register matrix is editable inline for anyone with the
 * 'create' permission. This stub preserves every existing take.php link — the
 * board, reports, and matrix headers — by forwarding to that page.
 */

require_once __DIR__ . '/../../../includes/auth.php';

require_login();

$params = $_GET;

// Legacy makeup links used ?makeup_date=; the unified page seeds "recent" from ?date=.
if (!empty($params['makeup_date']) && empty($params['date'])) {
    $params['date'] = $params['makeup_date'];
}
unset($params['makeup_date']);

$query = http_build_query($params);
redirect('modules/admin/attendance/view.php' . ($query !== '' ? '?' . $query : ''));
