<?php
/**
 * Portal switcher (permission redesign, phase 4). Someone with roles in more
 * than one portal (e.g. Teacher + an office role) picks which one they are
 * working in; access_resolve_session() applies it on every request.
 */
require_once __DIR__ . '/../../includes/auth.php';

require_login();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('index.php');
}
enforce_csrf_protection();

$portal = (string)($_POST['portal'] ?? '');
if (in_array($portal, access_switchable_portals(), true)) {
    $_SESSION['access_portal'] = $portal;
    access_resolve_session();
    audit_log('SWITCH_PORTAL', 'ACCESS', 'Switched to the ' . $portal . ' portal');
}

redirect(dashboard_path_by_role(current_user_role() ?? ''));
