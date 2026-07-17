-- ---------------------------------------------------------------------------
-- Student levels are global, not per branch
-- Date: 2026-07-16
--
-- student_levels (added 2026-07-15 for direct level assignment/promotion,
-- replacing the old billing-derived student_level_candidates()) was scoped
-- per (student, branch) — a student could be assigned a different level at
-- each branch they attend. That's wrong for this business: a student's
-- pedagogical level is the same wherever they show up, it isn't a
-- per-location thing. Only PACKAGES/CREDITS stay branch-scoped (a separate,
-- client-confirmed billing decision — a student's paid balance genuinely
-- does differ per branch, since packages are priced per branch).
--
-- This migration collapses any student left with more than one ACTIVE row
-- (one per branch, under the old model) down to a single ACTIVE row — the
-- most recently started one — then drops branch_id. Idempotent: creates the
-- table fresh in its final (branch-less) shape if it doesn't exist yet, or
-- migrates it in place if it does. Safe to re-run. Mirrors
-- includes/functions.php ensure_student_levels_schema().
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS student_levels (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    level_id    INT          NOT NULL,
    status      ENUM('ACTIVE','ENDED') NOT NULL DEFAULT 'ACTIVE',
    started_at  DATE         NOT NULL,
    ended_at    DATE         NULL,
    note        VARCHAR(255) NOT NULL DEFAULT '',
    created_by  INT          NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sl_student (student_id),
    INDEX idx_sl_active  (student_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_levels' AND COLUMN_NAME = 'branch_id');

SET @sql := IF(@has_col > 0,
    'UPDATE student_levels sl
     INNER JOIN (
         SELECT student_id, MAX(id) AS keep_id
         FROM student_levels
         WHERE status = \'ACTIVE\'
         GROUP BY student_id
     ) keep ON sl.student_id = keep.student_id
     SET sl.status = \'ENDED\', sl.ended_at = CURDATE()
     WHERE sl.status = \'ACTIVE\' AND sl.id <> keep.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_levels
        DROP INDEX idx_sl_branch,
        DROP INDEX idx_sl_active,
        DROP COLUMN branch_id,
        ADD INDEX idx_sl_active (student_id, status)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
