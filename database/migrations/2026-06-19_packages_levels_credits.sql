-- ---------------------------------------------------------------------------
-- Packages, Levels & Credits — Phase 1 schema (package setup)
-- Date: 2026-06-19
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

-- Packages are scoped to a BRANCH: each branch (e.g. PJ, Kajang) sets its own
-- offered packages and prices, so the same level can be priced differently — or
-- not offered at all — per branch.
CREATE TABLE IF NOT EXISTS packages (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    branch_id        INT           NOT NULL,
    level_id         INT           NOT NULL,
    label            VARCHAR(120)  NOT NULL,
    class_count      INT           NOT NULL,            -- credits granted per purchase
    price_per_class  DECIMAL(10,2) NOT NULL,
    monthly_price    DECIMAL(10,2) NOT NULL,            -- = class_count * price_per_class
    requires_deposit TINYINT(1)    NOT NULL DEFAULT 1,  -- 0 for the 10-class package
    status           ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_branch_level_classcount (branch_id, level_id, class_count),
    INDEX idx_packages_branch (branch_id),
    INDEX idx_packages_level (level_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Upgrade path: if an earlier build created `packages` without branch_id, add it,
-- backfill to the first active branch, and swap the unique key. Idempotent.
SET @has_branch := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'packages' AND COLUMN_NAME = 'branch_id'
);
SET @sql := IF(@has_branch = 0,
    'ALTER TABLE packages
        ADD COLUMN branch_id INT NOT NULL DEFAULT 0 AFTER id,
        DROP INDEX uniq_level_classcount,
        ADD UNIQUE KEY uniq_branch_level_classcount (branch_id, level_id, class_count),
        ADD INDEX idx_packages_branch (branch_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE packages
SET branch_id = (SELECT id FROM branches WHERE status = 'ACTIVE' ORDER BY id LIMIT 1)
WHERE branch_id = 0
  AND EXISTS (SELECT 1 FROM branches WHERE status = 'ACTIVE');

-- Register the admin module in the controlled-release feature-flag system.
-- (Table is created by the 2026-06-16 release migration / ensure_* on first load.)
INSERT INTO feature_flags (flag_key, label, description, category, is_enabled) VALUES
  ('module_packages', 'Packages & Credits', 'Set up course packages by programme, level, credits, and price.', 'Admin Modules', 1)
ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled);
