-- ---------------------------------------------------------------------------
-- Append-only teaching history log, for reporting
-- Date: 2026-07-16
--
-- class_session_teacher_assignments (added by 2026-07-10_flexible_classes.sql)
-- only ever holds the CURRENT teacher for a session occurrence: a takeover
-- overwrites the row in place (ON DUPLICATE KEY UPDATE) and a release deletes
-- it outright. That's fine for "who's currently down to teach this session?"
-- but it means a teacher's earlier stint on a session is lost the moment
-- someone else takes over or they release it — no good for reporting (e.g.
-- hours actually taught per teacher over a period).
--
-- This migration adds class_session_teacher_log: every ASSIGNED/RELEASED
-- event is appended here and never updated or deleted, so a report can
-- reconstruct full history. Wired into includes/functions.php's
-- set_session_teacher() and clear_session_teacher() — every call site that
-- already uses those (set-teacher.php, cell-save.php's auto-assign-on-first-
-- save, release-teacher.php) logs automatically, no call-site changes needed.
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php
-- ensure_class_session_teacher_log_table().
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS class_session_teacher_log (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT      NOT NULL,
    session_date     DATE     NOT NULL,
    teacher_id       INT      NOT NULL,
    action           ENUM('ASSIGNED','RELEASED') NOT NULL,
    created_by       INT      NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cstl_teacher (teacher_id),
    INDEX idx_cstl_session (class_session_id, session_date),
    INDEX idx_cstl_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
