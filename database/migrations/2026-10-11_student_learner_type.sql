-- ---------------------------------------------------------------------------
-- Student learner type — Adult / Kid
-- Date: 2026-10-11
--
-- students.learner_type categorises a student as ADULT or KID. It is set by
-- an ADMIN / BRANCH_ADMIN on the student's edit form and is deliberately NOT
-- derived from date of birth — the school groups learners by programme, not
-- legal age. NULL means "not categorised yet" (every pre-existing student).
--
-- Students created from an approved public registration are pre-filled from
-- the form's "enrolling for" answer (SELF -> ADULT, CHILD -> KID); the admin
-- can change it afterwards.
--
-- Running this file is optional: ensure_student_learner_type_column() in
-- includes/functions.php adds the same column on page load.
--
-- Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

SET @col_exists := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'learner_type'
);
SET @sql := IF(@col_exists = 0,
    "ALTER TABLE students ADD COLUMN learner_type ENUM('ADULT','KID') NULL DEFAULT NULL AFTER student_code",
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
