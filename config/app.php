<?php

define('APP_NAME', 'Mandarin EDU Portal');
define('BASE_URL', 'https://mandarinclass.my/portal');
define('DEFAULT_TIMEZONE', 'Asia/Kuala_Lumpur');

date_default_timezone_set(DEFAULT_TIMEZONE);

// Date simulation for testing — lets a SUPER_ADMIN override "today" from the UI
// (modules/admin/time-travel.php). Auto-enabled on localhost only, so it can
// never take effect in production. See app_today()/app_now() in functions.php.
define('SIM_DATE_ENABLED', stripos(BASE_URL, 'localhost') !== false || stripos(BASE_URL, '127.0.0.1') !== false);

/* =========================================================================
   Public enrolment — registration fee and payee details
   Read via enrolment_registration_fee() / enrolment_payee_details() in
   includes/enrolment.php, which fall back to defaults if these are absent,
   so an older config/app.php cannot fatal a deploy.

   The fee is quoted to the visitor on the payment page and frozen onto the
   submission row at submit time — changing it here only affects NEW
   registrations, never one someone is part-way through paying.

   The DuitNow QR itself is a static file: drop it at
   assets/images/duitnow-qr.png (.jpg/.jpeg/.webp also work). When no such file
   exists the payment page shows the bank details below instead.
   ========================================================================= */

define('ENROLMENT_REGISTRATION_FEE', 100.00);
define('ENROLMENT_PAYEE_NAME', 'EDU Mandarin (KL)');
define('ENROLMENT_BANK_NAME', '');       // e.g. 'Maybank' — shown when set
define('ENROLMENT_BANK_ACCOUNT', '');    // e.g. '512345678901' — shown when set
