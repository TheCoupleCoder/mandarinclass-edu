-- ---------------------------------------------------------------------------
-- Packages and credits are global, not per branch
-- Date: 2026-07-16
--
-- Supersedes the "packages/credits stay branch-scoped" note in
-- 2026-07-16_student_levels_global.sql — that was a client-confirmed
-- decision from 2026-06-19, now explicitly reversed: one shared price list
-- applies at every branch, and a student's credit balance is global too
-- (earned at any branch, spent at any branch), mirroring how
-- student_levels already works.
--
-- credit_ledger is append-only (balance = SUM(delta)), so dropping its
-- branch_id doesn't require rewriting any ledger row — every historical
-- delta is preserved, and SUM(delta) GROUP BY (student_id, level_id) with no
-- branch in the key automatically merges what were previously separate
-- per-branch balances into one.
--
-- packages is not append-only, so the earlier per-branch seed data left one
-- identically-priced row per (level, class_count) per branch. This
-- collapses those to the lowest id per group before dropping branch_id —
-- repointing any historical credit_ledger / student_subscriptions /
-- student_class_payments rows that reference a duplicate to the surviving
-- row first, so past purchases still resolve to a package name.
--
-- Idempotent throughout: every ALTER is guarded by an information_schema
-- check, so this file is safe to re-run. Mirrors includes/functions.php
-- ensure_packages_schema() / ensure_credits_schema() /
-- ensure_package_billing_columns().
-- ---------------------------------------------------------------------------

-- packages ---------------------------------------------------------------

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

-- credit_ledger ------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE credit_ledger
        DROP INDEX idx_cl_balance,
        DROP COLUMN branch_id,
        ADD INDEX idx_cl_balance (student_id, level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_subscriptions ----------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_subscriptions DROP INDEX idx_subs_branch, DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_class_payments ----------------------------------------------------
-- Package invoices used to stamp a branch_id (denormalized from the
-- package, which was branch-scoped at the time). The class's own branch_id
-- (for legacy class-billed rows) is unaffected and stays available via
-- billing_item_joins().

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_class_payments DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
