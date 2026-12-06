-- ---------------------------------------------------------------------------
-- Teacher check-in: location check + change history
-- Date: 2026-11-03
--
-- branches.latitude / longitude / geofence_m
--     Where the branch is and how close (metres, default 150) a teacher must
--     be to check in or out of an in-person class there. Set in
--     Branches → Edit. A branch without coordinates still allows check-in,
--     but marks it UNVERIFIED.
--
-- teacher_session_clock.check_in_source / check_out_source
--     How each time was recorded: LOCATION, ONLINE, UNVERIFIED, MANUAL, ADMIN.
--
-- teacher_session_clock_history
--     Append-only: one row per change (old/new values, who, when, IP, and the
--     device location + distance from the branch). Refused check-ins from too
--     far away are logged as IN_DENIED / OUT_DENIED.
--
-- Running this file is optional: ensure_teacher_clock_location_schema() in
-- includes/teaching.php does the same on page load.
-- Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'latitude');
SET @sql := IF(@c = 0, 'ALTER TABLE branches ADD COLUMN latitude DECIMAL(10,7) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'longitude');
SET @sql := IF(@c = 0, 'ALTER TABLE branches ADD COLUMN longitude DECIMAL(10,7) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'geofence_m');
SET @sql := IF(@c = 0, 'ALTER TABLE branches ADD COLUMN geofence_m INT NOT NULL DEFAULT 150', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_session_clock' AND COLUMN_NAME = 'check_in_source');
SET @sql := IF(@c = 0, 'ALTER TABLE teacher_session_clock ADD COLUMN check_in_source VARCHAR(12) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
           WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_session_clock' AND COLUMN_NAME = 'check_out_source');
SET @sql := IF(@c = 0, 'ALTER TABLE teacher_session_clock ADD COLUMN check_out_source VARCHAR(12) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS teacher_session_clock_history (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT          NOT NULL,
    session_date     DATE         NOT NULL,
    teacher_id       INT          NOT NULL,
    action           VARCHAR(20)  NOT NULL,
    source           VARCHAR(12)  NULL,
    old_check_in     DATETIME     NULL,
    new_check_in     DATETIME     NULL,
    old_check_out    DATETIME     NULL,
    new_check_out    DATETIME     NULL,
    old_status       VARCHAR(10)  NULL,
    new_status       VARCHAR(10)  NULL,
    old_covered_by   INT          NULL,
    new_covered_by   INT          NULL,
    branch_id        INT          NULL,
    latitude         DECIMAL(10,7) NULL,
    longitude        DECIMAL(10,7) NULL,
    accuracy_m       INT          NULL,
    distance_m       INT          NULL,
    note             VARCHAR(255) NOT NULL DEFAULT '',
    changed_by       INT          NULL,
    changed_role     VARCHAR(20)  NULL,
    ip_address       VARCHAR(45)  NOT NULL DEFAULT '',
    user_agent       VARCHAR(255) NOT NULL DEFAULT '',
    created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tch_occ (class_session_id, session_date),
    INDEX idx_tch_teacher_date (teacher_id, session_date),
    INDEX idx_tch_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
