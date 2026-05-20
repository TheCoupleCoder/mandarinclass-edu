<?php

require_once __DIR__ . '/includes/auth.php';

if (!is_logged_in()) {
    redirect('login.php');
}

redirect(dashboard_path_by_role(current_user_role()));