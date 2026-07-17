-- ---------------------------------------------------------------------------
-- Credits Engine — Phase 2
-- Date: 2026-06-19 (branch_id removed 2026-07-16, see bottom of this file)
--
-- Adds the credit ledger and student subscriptions on top of the Phase 1
-- package setup. A student's credit balance for a level is simply the SUM of
-- ledger deltas — GLOBAL, not per branch: credits earned at any branch spend
-- at any branch. Credits CARRY FORWARD (never expire) and are allowed to go
-- NEGATIVE (a student may attend with no credits and end up owing).
--
--   credit_ledger        append-only +/- movements (PURCHASE / ATTENDANCE / ...)
--   student_subscriptions which package a student is on for a given month
--   classes.level_id      maps an in-person/online class to a level's credit bucket
--
-- Phase 3 (billing) writes PURCHASE rows on payment; Phase 4 (attendance) writes
-- ATTENDANCE -1 rows. This migration only builds the store + a manual admin tool.
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php ensure_credits_schema().
-- Run AFTER 2026-06-19_packages_levels_credits.sql.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS credit_ledger (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    level_id    INT          NOT NULL,
    delta       INT          NOT NULL,                       -- +N granted, -1 attended
    reason      ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND','CONVERSION') NOT NULL DEFAULT 'ADJUSTMENT',
    package_id  INT          NULL,                           -- source package for a PURCHASE
    source_type VARCHAR(40)  NOT NULL DEFAULT 'manual',      -- payment / attendance / manual
    source_id   INT          NULL,                           -- id in the source table
    note        VARCHAR(255) NOT NULL DEFAULT '',
    created_by  INT          NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cl_balance (student_id, level_id),
    INDEX idx_cl_student (student_id),
    INDEX idx_cl_source  (source_type, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS student_subscriptions (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    package_id  INT          NOT NULL,
    level_id    INT          NOT NULL,                       -- denormalised from package's level
    period      CHAR(7)      NOT NULL,                       -- 'YYYY-MM'
    status      ENUM('ACTIVE','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
    created_by  INT          NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_student_level_period (student_id, level_id, period),
    INDEX idx_subs_student (student_id),
    INDEX idx_subs_package (package_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Map a class to the level whose credits its attendance consumes (Phase 4).
SET @has_level := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'level_id'
);
SET @sql := IF(@has_level = 0,
    'ALTER TABLE classes ADD COLUMN level_id INT NULL AFTER branch_id, ADD INDEX idx_classes_level (level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- Upgrade (2026-07-16): credits are global, not per branch
-- See database/migrations/2026-07-16_packages_credits_global.sql. Drop
-- branch_id from both tables — the SUM(delta) balance query automatically
-- merges what were previously separate per-branch totals for the same
-- (student, level), since every historical ledger row is preserved, just no
-- longer partitioned by branch. Idempotent.
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE credit_ledger
        DROP INDEX idx_cl_balance,
        DROP COLUMN branch_id,
        ADD INDEX idx_cl_balance (student_id, level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_subscriptions DROP INDEX idx_subs_branch, DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- Upgrade (2026-07-17): level-promotion credit conversion (see promote-level.php)
-- writes CONVERSION ledger rows. Widen the reason ENUM to accept it — without
-- this, MySQL silently coerces an out-of-range ENUM value to '' instead of
-- erroring. Idempotent.
-- ---------------------------------------------------------------------------

SET @reason_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'reason');
SET @sql := IF(@reason_type IS NOT NULL AND INSTR(@reason_type, "'CONVERSION'") = 0,
    "ALTER TABLE credit_ledger MODIFY reason ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND','CONVERSION') NOT NULL DEFAULT 'ADJUSTMENT'",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
