-- ---------------------------------------------------------------------------
-- Packages, Levels & Credits — Phase 1 schema (package setup)
-- Date: 2026-06-19 (branch_id removed 2026-07-16, see bottom of this file)
--
-- Introduces the package/level/credit billing model from the 2026 Marketing Kit.
-- A programme (e.g. Great Wall Chinese) has levels; each level is sold as one of
-- several monthly packages priced as `price_per_class * class_count`. The
-- class_count IS the number of credits granted when a student buys the package —
-- each attended session later burns one credit (credit ledger ships in Phase 2).
--
-- This migration creates the three setup tables and registers the
-- `module_packages` feature flag. It does NOT yet touch billing or attendance.
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php ensure_packages_schema().
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS programmes (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(120)  NOT NULL,
    audience      ENUM('ADULTS','CHILDREN','GENERAL') NOT NULL DEFAULT 'GENERAL',
    materials_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_programme_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS levels (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    programme_id INT          NOT NULL,
    name         VARCHAR(120) NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_level (programme_id, name),
    INDEX idx_levels_programme (programme_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Packages are GLOBAL — one shared price list applies at every branch, not
-- set per branch (reversed 2026-07-16; see the upgrade block below).
CREATE TABLE IF NOT EXISTS packages (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    level_id         INT           NOT NULL,
    label            VARCHAR(120)  NOT NULL,
    class_count      INT           NOT NULL,            -- credits granted per purchase
    price_per_class  DECIMAL(10,2) NOT NULL,
    monthly_price    DECIMAL(10,2) NOT NULL,            -- = class_count * price_per_class
    requires_deposit TINYINT(1)    NOT NULL DEFAULT 1,  -- 0 for the 10-class package
    status           ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_level_classcount (level_id, class_count),
    INDEX idx_packages_level (level_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Register the admin module in the controlled-release feature-flag system.
-- (Table is created by the 2026-06-16 release migration / ensure_* on first load.)
INSERT INTO feature_flags (flag_key, label, description, category, is_enabled) VALUES
  ('module_packages', 'Packages & Credits', 'Set up course packages by programme, level, credits, and price.', 'Admin Modules', 1)
ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled);

-- ---------------------------------------------------------------------------
-- Upgrade (2026-07-16): packages are global, not per branch
-- See database/migrations/2026-07-16_packages_credits_global.sql for the
-- full rationale. An earlier deploy priced packages per branch — every
-- branch had its own identically-priced row per (level, class_count).
-- Collapse to the lowest id per group before dropping branch_id, repointing
-- any historical credit_ledger / student_subscriptions /
-- student_class_payments rows that reference a duplicate first so past
-- purchases still resolve to a package name. Idempotent.
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'packages' AND COLUMN_NAME = 'branch_id');

SET @sql := IF(@has_col > 0,
    'CREATE TEMPORARY TABLE _pkg_keep AS
     SELECT level_id, class_count, MIN(id) AS keep_id
     FROM packages
     GROUP BY level_id, class_count',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_cl := (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger');
SET @sql := IF(@has_col > 0 AND @has_cl > 0,
    'UPDATE credit_ledger cl
     INNER JOIN packages p ON cl.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET cl.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_ss := (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions');
SET @sql := IF(@has_col > 0 AND @has_ss > 0,
    'UPDATE student_subscriptions ss
     INNER JOIN packages p ON ss.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET ss.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_scp_pkg := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id');
SET @sql := IF(@has_col > 0 AND @has_scp_pkg > 0,
    'UPDATE student_class_payments scp
     INNER JOIN packages p ON scp.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET scp.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0,
    'DELETE p FROM packages p
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0, 'DROP TEMPORARY TABLE _pkg_keep', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0,
    'ALTER TABLE packages
        DROP INDEX uniq_branch_level_classcount,
        DROP INDEX idx_packages_branch,
        DROP COLUMN branch_id,
        ADD UNIQUE KEY uniq_level_classcount (level_id, class_count)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
