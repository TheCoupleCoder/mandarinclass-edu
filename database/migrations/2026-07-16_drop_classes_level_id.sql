-- ---------------------------------------------------------------------------
-- Drop classes.level_id; restore classes.teacher_id as a default teacher
-- Date: 2026-07-16
--
-- Follow-up to 2026-07-10_flexible_classes.sql, which left classes.teacher_id
-- and classes.level_id in place but non-authoritative. Since then:
--
--   - classes.level_id has stayed fully unused (credits deduct from each
--     STUDENT's own assigned level — see student_levels / student_current_level()
--     in includes/functions.php, wired in 2026-07-15). No code reads it and no
--     form sets it. This migration drops the column outright.
--
--   - classes.teacher_id is being brought back into UI as the class's "default
--     teacher" (shown/settable in the class create/edit/view screens), for
--     staffing/expectation purposes. It's still NOT authoritative for who may
--     take attendance — any teacher assigned to the class's branch still can,
--     and a teacher may still release a session for another teacher to take
--     over per-occurrence (class_session_teacher_assignments). So this column
--     is kept as-is; no schema change needed for it.
--
-- Idempotent: safe to re-run. Mirrors includes/functions.php
-- ensure_credits_schema().
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'level_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE classes DROP INDEX idx_classes_level, DROP COLUMN level_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
