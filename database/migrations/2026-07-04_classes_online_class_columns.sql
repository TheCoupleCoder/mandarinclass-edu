-- ---------------------------------------------------------------------------
-- Classes: online-class columns
-- Date written: 2026-07-04 (backfill — see note below)
--
-- Adds the app-managed extra columns to `classes` used by the Online Classes
-- feature and general class scheduling: is_online, capacity, subject,
-- meeting_provider, meeting_id, meeting_link, meeting_password, start_date,
-- end_date. Mirrors ensure_online_class_columns() in includes/functions.php.
--
-- Backfill note: these columns have existed in production since before this
-- repo's migrations/ folder tracked changes (module_online_classes is
-- already enabled in 2026-06-16_release_feature_flags.sql, implying these
-- columns predate that migration). No migration file for them existed until
-- now; this one closes that gap. The true introduction date in production
-- is earlier and unknown. No ordering hazard: the only other migration that
-- references classes.is_online (2026-07-03_performance_indexes.sql) already
-- checks column existence before indexing it, so it is safe regardless of
-- the order these two files run in.
--
-- Idempotent: each column is guarded by an information_schema check, safe to
-- re-run.
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'is_online');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN is_online TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'capacity');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN capacity INT UNSIGNED NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'subject');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN subject VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_provider');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_provider VARCHAR(20) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_id VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_link');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_link VARCHAR(500) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_password');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_password VARCHAR(100) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'start_date');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN start_date DATE NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'end_date');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN end_date DATE NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
