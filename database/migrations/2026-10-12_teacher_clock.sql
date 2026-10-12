-- ---------------------------------------------------------------------------
-- Teacher check-in / check-out + optional student arrival / leave times
-- Date: 2026-10-12
--
-- teacher_session_clock records the TEACHER's own attendance for one class
-- occurrence (class_session_id + session_date): when they checked in and out,
-- or that another teacher covered it / the class was not held. It is kept
-- separate from student attendance on purpose — a class may run 8–10 pm while
-- students arrive or leave at other times; the teacher's hours don't follow them.
-- edited_late = 1 when the teacher corrected the times after the class day, so
-- the office can see it.
--
-- attendance.arrived_time / left_time are optional notes on a student's mark.
--
-- Running this file is optional: ensure_teacher_clock_table() and
-- ensure_attendance_time_columns() in includes/teaching.php do the same on page
-- load. Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS teacher_session_clock (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT          NOT NULL,
    session_date     DATE         NOT NULL,
    teacher_id       INT          NOT NULL,
    check_in         DATETIME     NULL,
    check_out        DATETIME     NULL,
    status           ENUM('TAUGHT','COVERED','NOT_HELD') NOT NULL DEFAULT 'TAUGHT',
    covered_by       INT          NULL,
    edited_late      TINYINT(1)   NOT NULL DEFAULT 0,
    note             VARCHAR(255) NOT NULL DEFAULT '',
    updated_by       INT          NULL,
    created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_clock (class_session_id, session_date, teacher_id),
    INDEX idx_clock_teacher_date (teacher_id, session_date),
    INDEX idx_clock_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @c1 := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'arrived_time');
SET @sql := IF(@c1 = 0, 'ALTER TABLE attendance ADD COLUMN arrived_time TIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @c2 := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'left_time');
SET @sql := IF(@c2 = 0, 'ALTER TABLE attendance ADD COLUMN left_time TIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
