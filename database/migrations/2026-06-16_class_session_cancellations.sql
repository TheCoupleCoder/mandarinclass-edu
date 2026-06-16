-- ---------------------------------------------------------------------------
-- Session-level "class not held" flag (cancellations / public holidays)
-- Date: 2026-06-16
--
-- Records when a specific class session on a specific date did NOT run
-- (cancelled, public holiday, etc.). This is class-wide, distinct from the
-- per-student HOLIDAY attendance status — it lets reports tell "no attendance
-- because the class didn't meet" apart from genuine non-attendance.
--
-- Idempotent: safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_session_cancellations (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT          NOT NULL,
    class_id         INT          NOT NULL,
    session_date     DATE         NOT NULL,
    reason           VARCHAR(20)  NOT NULL DEFAULT 'CANCELLED',
    note             VARCHAR(255) NOT NULL DEFAULT '',
    created_by       INT          NULL,
    created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_session_date (class_session_id, session_date),
    INDEX idx_csc_class (class_id),
    INDEX idx_csc_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
