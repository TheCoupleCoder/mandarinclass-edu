-- ---------------------------------------------------------------------------
-- Enrollment history: precise join / leave timestamps
-- Date: 2026-07-01
--
-- Widen student_enrollment_history.start_date / end_date from DATE to DATETIME so
-- the exact moment a student joins or leaves a class is recorded (previously day-only).
--
-- Day-based consumers (attendance matrix, missing-attendance, attendance report) compare
-- against DATE(start_date) / DATE(end_date), so calendar-day enrollment behaviour is
-- unchanged — only the stored precision and the join/leave displays gain the time.
--
-- Safe to re-run: MODIFY to the same type is a metadata no-op. Existing DATE values
-- become midnight (00:00:00).
-- ---------------------------------------------------------------------------

ALTER TABLE student_enrollment_history
    MODIFY start_date DATETIME NOT NULL,
    MODIFY end_date   DATETIME NULL;
