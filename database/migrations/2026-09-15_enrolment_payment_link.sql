-- ---------------------------------------------------------------------------
-- Public enrolment — link an approved registration to its billing record
-- Date: 2026-09-15 (runs after 2026-09-15_enrolment_approval.sql)
--
-- Approving a registration now also books the registration fee the visitor
-- already paid into the billing tables, so it appears in the Transaction
-- Report, the Billing collected totals, and the student's own payment history.
-- Until this, that RM was real money the reports could not see: it sat only on
-- enrolment_submissions.amount_paid, which nothing in modules/admin/reports
-- reads.
--
-- WHAT APPROVAL WRITES (all inside the same transaction as the account)
--   student_class_payments  one ONE_TIME row, already PAID, tagged with the
--                           fee_catalog row whose category is REGISTRATION —
--                           that category is what transaction-report.php sums
--                           into its "Registration" column
--   payment_transactions    the actual receipt line, dated when the visitor
--                           paid (paid_at), not when the admin got round to
--                           approving it; otherwise a Friday payment approved
--                           on Monday lands in the wrong reporting week
--
-- created_payment_id closes the loop in the other direction, so the admin
-- review screen can link straight to the billing record it created, and so a
-- re-approval could never double-book (there is already a status guard, but a
-- visible link is what makes a double-booking obvious if one ever happens).
--
-- Idempotent: guarded, safe to re-run.
-- ---------------------------------------------------------------------------

SET @col := (SELECT COUNT(*) FROM information_schema.columns
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'enrolment_submissions'
      AND COLUMN_NAME = 'created_payment_id');
SET @sql := IF(@col = 0,
    'ALTER TABLE enrolment_submissions ADD COLUMN created_payment_id INT NULL AFTER created_student_id',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- The registration fee needs a fee_catalog row with category REGISTRATION for
-- the report to bucket it correctly. A stock install has one ("Registration");
-- this only fills the gap on an install where it was deleted, and never
-- overwrites an existing one — the centre's own amount wins.
INSERT INTO fee_catalog (name, category, amount, refundable, status)
SELECT 'Registration', 'REGISTRATION', 0.00, 0, 'ACTIVE'
WHERE NOT EXISTS (
    SELECT 1 FROM fee_catalog WHERE category = 'REGISTRATION' AND status = 'ACTIVE'
);
