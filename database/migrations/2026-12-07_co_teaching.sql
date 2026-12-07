-- ---------------------------------------------------------------------------
-- Co-teaching + per-branch location check
-- Date: 2026-12-07
--
-- 1. class_session_teacher_assignments: one class date (class_session_id +
--    session_date) may now have SEVERAL teachers. The unique key moves from
--    (class_session_id, session_date) to (class_session_id, session_date,
--    teacher_id). How many is set on Settings → Teaching rules
--    (app_settings.max_teachers_per_class, default 5). Online classes stay at 1.
--
-- 2. app_settings: small key → value settings set by the office.
--
-- 3. branches.location_check: 1 (default, same as before) = teachers'
--    location is checked at check-in / check-out at that branch; 0 = not asked.
--
-- Running this file is optional: includes/functions.php
-- ensure_class_session_teacher_assignments_table() / ensure_app_settings_table()
-- and includes/teaching.php ensure_teacher_clock_location_schema() do the same
-- on page load. Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

-- 1. Co-teaching key (add the new key before dropping the old one).
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_session_teacher_assignments'
      AND INDEX_NAME = 'uniq_session_date_teacher');
SET @sql := IF(@has = 0,
    'ALTER TABLE class_session_teacher_assignments ADD UNIQUE KEY uniq_session_date_teacher (class_session_id, session_date, teacher_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_session_teacher_assignments'
      AND INDEX_NAME = 'uniq_session_teacher_date');
SET @sql := IF(@has > 0,
    'ALTER TABLE class_session_teacher_assignments DROP INDEX uniq_session_teacher_date',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Settings.
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(500) NOT NULL DEFAULT '',
    updated_by    INT          NULL,
    updated_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('max_teachers_per_class', '5');

-- 3. Per-branch location check.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'location_check');
SET @sql := IF(@has = 0,
    'ALTER TABLE branches ADD COLUMN location_check TINYINT(1) NOT NULL DEFAULT 1',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
