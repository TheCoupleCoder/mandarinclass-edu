-- ---------------------------------------------------------------------------
-- Replacement / makeup classes
-- Date: 2026-06-16
--
-- A one-off replacement session scheduled to make up a cancelled / not-held
-- occurrence of a recurring class session. Attendance for the makeup is stored
-- in the normal `attendance` table against the ORIGINAL class_session_id with
-- attendance_date = replacement_date, so no attendance schema change is needed.
--
-- Idempotent: safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_session_replacements (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    class_id                  INT          NOT NULL,
    original_class_session_id INT          NOT NULL,
    original_date             DATE         NOT NULL,
    replacement_date          DATE         NOT NULL,
    start_time                TIME         NOT NULL,
    end_time                  TIME         NOT NULL,
    note                      VARCHAR(255) NOT NULL DEFAULT '',
    created_by                INT          NULL,
    created_at                TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_original (original_class_session_id, original_date),
    INDEX idx_csr_class (class_id),
    INDEX idx_csr_date (replacement_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
