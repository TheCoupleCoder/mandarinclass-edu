-- ---------------------------------------------------------------------------
-- Student enrollment history table (base creation)
-- Date written: 2026-07-04 (backfill — see note below)
--
-- Tracks join/leave spans of a student in a class (one open row per current
-- enrollment, closed by setting end_date on leave). Mirrors
-- ensure_enrollment_history_table() in includes/functions.php. Created
-- directly with DATETIME start_date/end_date (today's shape) rather than the
-- original DATE-only shape, so this file and
-- 2026-07-01_enrollment_history_datetime.sql together are a no-op on a
-- fresh database.
--
-- ORDERING WARNING: if you ever replay every file in database/migrations/ by
-- filename/date order against a brand-new, empty database,
-- 2026-07-01_enrollment_history_datetime.sql (which ALTERs this table) will
-- run BEFORE this file (dated 2026-07-04) and fail because the table won't
-- exist yet. Run this file first in that scenario, or just use
-- database/schema.sql for fresh installs — it already sequences this
-- correctly (Section 14, before performance indexes).
--
-- Backfill note: this table has existed in production since before this
-- repo's migrations/ folder tracked changes. Only its later column-widening
-- step (DATE -> DATETIME) was ever captured as a migration
-- (2026-07-01_enrollment_history_datetime.sql); the base CREATE TABLE never
-- was, until now. The true introduction date in production is earlier and
-- unknown.
--
-- Backfilling existing enrollments into history rows is NOT done here — it's
-- ongoing self-heal logic in ensure_enrollment_history_table() that runs on
-- every request (scoped to ACTIVE students only), so a fresh install fills
-- in automatically once the app runs.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS student_enrollment_history (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    student_id INT      NOT NULL,
    class_id   INT      NOT NULL,
    start_date DATETIME NOT NULL,
    end_date   DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_seh_student (student_id),
    INDEX idx_seh_class (class_id),
    INDEX idx_seh_open (student_id, class_id, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
