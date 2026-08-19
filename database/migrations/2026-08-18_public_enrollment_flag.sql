-- ---------------------------------------------------------------------------
-- Public online enrolment — release flag
-- Date: 2026-08-18
--
-- Phase 1 ships the public enrolment FORM only (modules/public/enroll.php).
-- Nothing is submitted or stored yet: the page validates, shows the visitor a
-- summary of what they entered, and points them at WhatsApp to finish. Phase 2
-- adds the POST handler and an enrolment_submissions table.
--
-- Because the page lives on the open internet, the flag ships DISABLED so real
-- visitors keep taking the WhatsApp path rather than filling in a form that
-- cannot be sent. modules/admin/features/index.php seeds the same row on load
-- (INSERT IGNORE), so running this file is optional — it exists so a deploy can
-- create the row without anyone opening Release Control first.
--
-- To preview before release: sign in as SUPER_ADMIN, who bypasses the flag
-- (see public_enrollment_enabled() in includes/functions.php).
-- To release: Release Control → Public Site → Public Online Enrolment, or
--   UPDATE feature_flags SET is_enabled = 1 WHERE flag_key = 'feature_public_enrollment';
--
-- Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES (
    'feature_public_enrollment',
    'Public Online Enrolment',
    'Show the public enrolment form linked from the class schedule page. Leave off while enrolment submissions are not yet processed — visitors are sent to WhatsApp instead.',
    'Public Site',
    0
);
