<?php
/**
 * Email (SMTP) configuration — TEMPLATE.
 *
 * Copy this file to config/mail.php (which is gitignored) and fill in the real
 * values. Leave `enabled` false until it's filled in — send_email() no-ops while
 * disabled, so nothing breaks.
 *
 * mandarinclass.my email runs on Zoho, so send via Zoho SMTP. Use a real mailbox
 * (e.g. noreply@mandarinclass.my) and a Zoho **App Password** if 2FA is on.
 */

return [
    'enabled'    => false,                       // set true once filled in
    'host'       => 'smtp.zoho.com',
    'port'       => 465,                         // 465 = SSL, 587 = TLS
    'secure'     => 'ssl',                       // 'ssl' for 465, 'tls' for 587
    'username'   => 'noreply@mandarinclass.my',  // a real Zoho mailbox
    'password'   => '',                          // Zoho App Password (NOT your login password if 2FA)
    'from_email' => 'noreply@mandarinclass.my',  // must match an address you can send as
    'from_name'  => 'EDU Mandarin (KL)',
    'reply_to'   => 'admin@mandarinclass.my',    // optional; '' to omit
    'timeout'    => 20,
];
