-- ---------------------------------------------------------------------------
-- Refundable deposit tracker
-- Date: 2026-07-17
--
-- A deposit is charged as an ordinary ONE_TIME student_class_payments line
-- (fee_catalog_id pointing at a DEPOSIT-category fee, e.g. "Deposit
-- (refundable)"). Once that line is fully paid, includes/functions.php
-- deposit_charge() records it here as HELD; deposit_return() flips it to
-- RETURNED when the centre gives the money back. Two entry points feed this:
-- Record Package Sale (billing/sell-package.php, pays instantly) and New
-- Student Invoice's existing deposit fee (billing/first-invoice.php, paid
-- later via Record Payment or a proof approval).
--
-- Idempotent: safe to re-run. Mirrors ensure_deposits_schema() /
-- ensure_package_billing_columns() in includes/functions.php.
-- Run AFTER 2026-06-19_fee_catalog.sql.
-- ---------------------------------------------------------------------------

-- Points a one-time fee line back at the fee_catalog row that created it, so
-- its category (DEPOSIT) can be told apart from other one-time fees without
-- string-matching item_label.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'fee_catalog_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE student_class_payments
        ADD COLUMN fee_catalog_id INT NULL AFTER item_label,
        ADD INDEX idx_scp_fee_catalog (fee_catalog_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS student_deposits (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    student_id                INT           NOT NULL,
    student_class_payment_id  INT           NULL,
    amount                    DECIMAL(10,2) NOT NULL,
    status                    ENUM('HELD','RETURNED') NOT NULL DEFAULT 'HELD',
    collected_at              DATE          NOT NULL,
    returned_at               DATE          NULL,
    returned_amount           DECIMAL(10,2) NULL,
    returned_method           VARCHAR(30)   NULL,
    note                      VARCHAR(255)  NOT NULL DEFAULT '',
    created_by                INT           NULL,
    returned_by               INT           NULL,
    created_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_sd_payment (student_class_payment_id),
    INDEX idx_sd_student (student_id),
    INDEX idx_sd_status  (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
