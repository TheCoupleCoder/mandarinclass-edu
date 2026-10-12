<?php
/**
 * "My Availability" was merged into My classes (portal redesign): online classes
 * are listed there with their bookings, Edit and Deactivate. This stub keeps old
 * links and the redirect from availability/cancel.php working.
 */
require_once __DIR__ . '/../../../includes/auth.php';
require_login();

redirect('modules/teacher/classes/index.php?type=online');
