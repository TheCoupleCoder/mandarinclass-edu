-- ---------------------------------------------------------------------------
-- Teacher public-visibility consent flag
-- Date: 2026-06-16
--
-- Adds teachers.is_public so activating a teacher account no longer auto-
-- publishes their photo/bio/qualifications on the public website. New teachers
-- default to hidden (opt-in); an admin publishes them via Teachers -> Edit ->
-- "Show on public website".
--
-- Existing teachers are backfilled to is_public = 1 to preserve the current
-- live behaviour (they are already public today).
--
-- NOTE: run once. MySQL does not support ADD COLUMN IF NOT EXISTS; if this has
-- already been applied, skip the ALTER.
-- ---------------------------------------------------------------------------

ALTER TABLE teachers
    ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 0 AFTER status;

-- Preserve current behaviour: every teacher already live stays visible.
UPDATE teachers SET is_public = 1;
