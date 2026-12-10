-- ---------------------------------------------------------------------------
-- One-time Fee Catalogue + first-invoice support — Phase 4
-- Date: 2026-06-19
--
-- Adds a reusable catalogue of one-time charges (registration, per-level
-- materials, refundable deposit, HSK/HSKK exam fees) plus a free-text
-- `item_label` on student_class_payments so a one-time fee invoice (class_id and
-- package_id both NULL) can describe itself.
--
-- Idempotent: safe to re-run. Mirrors ensure_fee_catalog_schema() /
-- ensure_package_billing_columns() in includes/functions.php.
-- Run AFTER 2026-06-19_package_billing.sql.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS fee_catalog (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(120)  NOT NULL,
    category   ENUM('REGISTRATION','MATERIALS','DEPOSIT','EXAM','OTHER') NOT NULL DEFAULT 'OTHER',
    amount     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    refundable TINYINT(1)    NOT NULL DEFAULT 0,
    status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_fee_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Free-text label for one-time fee invoices.
SET @has_label := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'item_label'
);
SET @sql := IF(@has_label = 0,
    'ALTER TABLE student_class_payments ADD COLUMN item_label VARCHAR(160) NULL AFTER level_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Seed the one-time fees stated in the 2026 Marketing Kit. Registration and
-- Deposit amounts are not given as standalone figures in the PDF, so they seed at
-- 0.00 for the admin to set. Idempotent (keyed on name). Optional but harmless.
INSERT IGNORE INTO fee_catalog (name, category, amount, refundable) VALUES
  ('Registration',                 'REGISTRATION',  0.00, 0),
  ('Deposit (refundable)',         'DEPOSIT',       0.00, 1),
  ('Materials - Great Wall Chinese','MATERIALS',  124.00, 0),
  ('Materials - Odonata',          'MATERIALS',    70.00, 0),
  ('HSK 1',                        'EXAM',        170.00, 0),
  ('HSK 2',                        'EXAM',        200.00, 0),
  ('HSK 3 & HSKK 1',               'EXAM',        350.00, 0),
  ('HSK 4 & HSKK 2',               'EXAM',        420.00, 0),
  ('HSK 5 & HSKK 3',               'EXAM',        480.00, 0),
  ('HSK 6 & HSKK 3',               'EXAM',        510.00, 0);
