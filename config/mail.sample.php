<?php
/**
 * Email (SMTP) configuration — TEMPLATE.
 *
 * Copy this file to config/mail.php (which is gitignored) and fill in the real
 * values. Leave `enabled` false until it's filled in — send_email() no-ops while
 * disabled, so nothing breaks.
 *
 * TWO common setups:
 *  A) cPanel-hosted mailbox (mail lives on this server). Use the host's mail
 *     server + the mailbox password you set in cPanel:
 *       host => 'mail.mandarinclass.my' (see cPanel > Email Accounts >
 *       Connect Devices for the exact host/port), password => cPanel mailbox pw.
 *     If the TLS cert name doesn't match (e.g. same-server relay), set
 *       'verify_peer' => false.
 *  B) Zoho-hosted mail. host => 'smtp.zoho.com', and password => a Zoho
 *     **App Password** (not your login password) if 2FA is on.
 *
 * Run `php security/mail-test.php you@example.com` to auto-find a working combo.
 */

return [
    'enabled'     => false,                       // set true once filled in
    'host'        => 'mail.mandarinclass.my',     // cPanel mail server (or 'smtp.zoho.com' for Zoho)
    'port'        => 465,                         // 465 = SSL, 587 = TLS
    'secure'      => 'ssl',                       // 'ssl' for 465, 'tls' for 587
    'username'    => 'noreply@mandarinclass.my',  // the FULL email address (a real mailbox)
    'password'    => '',                          // cPanel mailbox password (or Zoho App Password)
    'from_email'  => 'noreply@mandarinclass.my',  // must match an address you can send as
    'from_name'   => 'EDU Mandarin (KL)',
    'reply_to'    => 'admin@mandarinclass.my',    // optional; '' to omit
    'verify_peer' => true,                        // set false for same-server/cert-mismatch relays
    'timeout'     => 20,
];
