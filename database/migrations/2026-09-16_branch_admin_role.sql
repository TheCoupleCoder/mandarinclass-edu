-- ---------------------------------------------------------------------------
-- BRANCH_ADMIN role — a branch-scoped administrator
-- Date: 2026-09-16
--
-- A BRANCH_ADMIN uses the same admin portal as an ADMIN, but every list,
-- detail page and action is filtered to a single branch: the one in the new
-- users.branch_id column. They can never see, edit or even address a record
-- belonging to another branch.
--
-- Three pieces:
--   0. users.role — an ENUM, so the new value must be added to the type first.
--   1. users.branch_id — the branch a BRANCH_ADMIN is pinned to. NULL for every
--      other role: SUPER_ADMIN/ADMIN are unscoped, while teachers and students
--      are scoped through teacher_branches / student_branches instead. A
--      BRANCH_ADMIN whose branch_id is NULL sees nothing (fails closed).
--   2. role_permissions rows for the new role. These match
--      default_role_permission(ROLE_BRANCH_ADMIN, ...) in
--      includes/functions.php: full CRUD everywhere except
--        • module_branches — view only (may read their own branch, not manage
--          branches);
--        • module_packages — view only (packages, levels, programmes, fees and
--          credits are GLOBAL, so one branch editing them changes all of them);
--        • module_audit    — no access (head-office tool).
--      Actions a module does not support are masked off (reports/audit are
--      view-only, attendance has no 'edit', online classes have no 'delete') —
--      see module_applicable_actions().
--      module_backup is deliberately absent from the matrix entirely — it is
--      SUPER_ADMIN-only and governed by neither flags nor permissions.
--
-- Running this file is optional: ensure_user_branch_column() and
-- ensure_role_permissions_table() create the same column and rows on page load.
-- It exists so a deploy can apply the schema without anyone opening the portal.
--
-- Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

-- 1. users.role must accept the new value -----------------------------------
-- `role` is an ENUM, so BRANCH_ADMIN has to be added to the type before any
-- account can hold it — an INSERT with an unlisted value is rejected (or
-- silently blanked under a lax sql_mode). Guarded on the current definition so
-- re-running is a no-op and a column already widened is left alone.
SET @role_type := (SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role');
SET @sql := IF(@role_type IS NOT NULL AND LOCATE('BRANCH_ADMIN', @role_type) = 0,
    "ALTER TABLE users MODIFY COLUMN role ENUM('SUPER_ADMIN','ADMIN','BRANCH_ADMIN','TEACHER','STUDENT','PARENT') NOT NULL",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. users.branch_id ---------------------------------------------------------
SET @col := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@col = 0,
    'ALTER TABLE users ADD COLUMN branch_id INT NULL DEFAULT NULL AFTER role',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_branch');
SET @sql := IF(@idx = 0,
    'ALTER TABLE users ADD INDEX idx_users_branch (branch_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Permission matrix rows for BRANCH_ADMIN ---------------------------------
-- INSERT IGNORE: if the portal has already seeded these rows and an admin has
-- since customised them, their edits stand.
INSERT IGNORE INTO role_permissions (role, module_key, can_view, can_create, can_edit, can_delete) VALUES
    ('BRANCH_ADMIN', 'module_users',          1, 1, 1, 1),
    ('BRANCH_ADMIN', 'module_teachers',       1, 1, 1, 1),
    ('BRANCH_ADMIN', 'module_students',       1, 1, 1, 1),
    ('BRANCH_ADMIN', 'module_branches',       1, 0, 0, 0),
    ('BRANCH_ADMIN', 'module_classes',        1, 1, 1, 1),
    ('BRANCH_ADMIN', 'module_online_classes', 1, 1, 1, 0),
    ('BRANCH_ADMIN', 'module_packages',       1, 0, 0, 0),
    ('BRANCH_ADMIN', 'module_attendance',     1, 1, 0, 1),
    ('BRANCH_ADMIN', 'module_billing',        1, 1, 1, 1),
    ('BRANCH_ADMIN', 'module_reports',        1, 0, 0, 0),
    ('BRANCH_ADMIN', 'module_audit',          0, 0, 0, 0);
