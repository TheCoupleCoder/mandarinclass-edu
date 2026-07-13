-- ---------------------------------------------------------------------------
-- Flexible classes: any teacher, per-student level, drop-in booking
-- Date: 2026-07-10
--
-- Client feedback after the attendance/billing demo: classes are no longer
-- taught by one fixed teacher, students are not locked into one weekly
-- roster slot, and the level being taught depends on the student, not the
-- class. This migration is purely additive:
--
--   class_session_teacher_assignments  who actually taught a given
--                                       (class_session_id, session_date)
--                                       occurrence
--   class_session_bookings             which students booked a given
--                                       occurrence (replaces the standing
--                                       weekly roster as the attendance gate)
--   attendance.teacher_id              denormalized cache of the occurrence's
--                                       teacher, frozen at write time
--   attendance.level_id                level actually charged for THIS
--                                       student's row, frozen at write time
--
-- classes.teacher_id / classes.level_id are left in place (existing joins
-- keep working) but stop being authoritative going forward.
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php
-- ensure_flexible_classes_schema().
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_session_teacher_assignments (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT      NOT NULL,
    session_date     DATE     NOT NULL,
    teacher_id       INT      NOT NULL,
    created_by       INT      NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_session_teacher_date (class_session_id, session_date),
    INDEX idx_csta_teacher (teacher_id),
    INDEX idx_csta_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS class_session_bookings (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT      NOT NULL,
    session_date     DATE     NOT NULL,
    student_id       INT      NOT NULL,
    status           ENUM('BOOKED','CANCELLED') NOT NULL DEFAULT 'BOOKED',
    booked_by        INT      NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_session_date_student (class_session_id, session_date, student_id),
    INDEX idx_csb_student (student_id),
    INDEX idx_csb_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'teacher_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE attendance ADD COLUMN teacher_id INT NULL, ADD INDEX idx_att_teacher (teacher_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'level_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE attendance ADD COLUMN level_id INT NULL, ADD INDEX idx_att_level (level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
