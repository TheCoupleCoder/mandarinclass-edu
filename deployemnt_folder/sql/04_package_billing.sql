-- ---------------------------------------------------------------------------
-- Package Billing — Phase 3
-- Date: 2026-06-19 (branch_id removed 2026-07-16, see bottom of this file)
--
-- Lets `student_class_payments` carry PACKAGE invoices (not just per-class fees).
-- A package invoice has class_id NULL and package_id/subscription_id/level_id
-- set; amount_due = packages.monthly_price. Paying it in full grants the
-- package's credits (handled in modules/admin/billing/record-payment.php).
--
-- Legacy per-class billing keeps working unchanged. This is the additive step of
-- the "full replacement"; dropping classes.fee_amount happens only once all
-- billing has moved to packages (a later, separate migration).
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php ensure_package_billing_columns().
-- Run AFTER 2026-06-19_credits_engine.sql.
-- ---------------------------------------------------------------------------

-- Add package columns only if absent.
SET @has_pkg := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id'
);
SET @sql := IF(@has_pkg = 0,
    'ALTER TABLE student_class_payments
        ADD COLUMN package_id      INT NULL AFTER class_id,
        ADD COLUMN subscription_id INT NULL AFTER package_id,
        ADD COLUMN level_id        INT NULL AFTER subscription_id,
        ADD INDEX idx_scp_package (package_id),
        ADD INDEX idx_scp_level (level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Allow class_id to be NULL for package invoices.
SET @class_nullable := (
    SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'class_id'
);
SET @sql := IF(@class_nullable = 'NO',
    'ALTER TABLE student_class_payments MODIFY class_id INT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- Upgrade (2026-07-16): package invoices no longer stamp a branch
-- Packages are global now, so the denormalized branch_id (copied from the
-- package at invoice time) is meaningless — drop it. The class's own
-- branch_id (for legacy class-billed rows) is unaffected. Idempotent.
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_class_payments DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
