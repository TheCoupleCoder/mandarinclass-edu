-- ===========================================================================
-- Release 2026-12: everything the database needs for this deploy, in ONE file
-- (portal feedback, co-teaching, branch location check, new roles tables).
--
-- How to run: phpMyAdmin → the portal database → Import (or SQL tab), or
--     mysql -u <user> -p <database> < 11_release_2026_12.sql
--
-- * Safe to run more than once: every step checks first.
-- * Works on MySQL 8 and MariaDB (no "ADD COLUMN IF NOT EXISTS").
-- * Optional: the app makes the same changes by itself on the first page load
--   after the deploy. Running it first just makes the deploy predictable.
-- * The built-in roles (Owner, Office admin, Branch manager, Teacher, Student,
--   Parent) and everyone's main role are filled in by the app on the first
--   sign-in, because they are copied from the current permission table.
-- * Does NOT remove users.role. That is a later, separate step:
--   database/migrations/2026-12-08_access_phase5_drop_users_role.sql
--
-- Replaces running these one by one:
--   2026-12-06_portal_feedback.sql, 2026-12-07_co_teaching.sql,
--   2026-12-08_access_roles_phase1.sql, 2026-12-08_access_phase5_home_roles.sql
-- ===========================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. Portal feedback (menu › Feedback)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS portal_feedback (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT          NOT NULL,
    role          VARCHAR(20)  NOT NULL DEFAULT '',
    full_name     VARCHAR(100) NOT NULL DEFAULT '',
    email         VARCHAR(100) NOT NULL DEFAULT '',
    page_area     VARCHAR(40)  NOT NULL DEFAULT '',
    problem       TEXT         NULL,
    improvement   TEXT         NULL,
    bug           TEXT         NULL,
    user_agent    VARCHAR(255) NOT NULL DEFAULT '',
    email_status  ENUM('SENT','FAILED','SKIPPED') NOT NULL DEFAULT 'SKIPPED',
    created_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pf_user_created (user_id, created_at),
    INDEX idx_pf_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------------
-- 2. Co-teaching: several teachers per class date
--    (the unique key gains teacher_id; add the new key before dropping the old)
-- ---------------------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_session_teacher_assignments'
      AND INDEX_NAME = 'uniq_session_date_teacher');
SET @sql := IF(@has = 0,
    'ALTER TABLE class_session_teacher_assignments ADD UNIQUE KEY uniq_session_date_teacher (class_session_id, session_date, teacher_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_session_teacher_assignments'
      AND INDEX_NAME = 'uniq_session_teacher_date');
SET @sql := IF(@has > 0,
    'ALTER TABLE class_session_teacher_assignments DROP INDEX uniq_session_teacher_date',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 3. Small office settings (Settings → Teaching rules, registration fee, …)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app_settings (
    setting_key   VARCHAR(100) NOT NULL PRIMARY KEY,
    setting_value VARCHAR(500) NOT NULL DEFAULT '',
    updated_by    INT          NULL,
    updated_at    TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('max_teachers_per_class', '5');

-- ---------------------------------------------------------------------------
-- 4. Per-branch location check at teacher check-in (1 = on, as before)
-- ---------------------------------------------------------------------------
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'location_check');
SET @sql := IF(@has = 0,
    'ALTER TABLE branches ADD COLUMN location_check TINYINT(1) NOT NULL DEFAULT 1',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 5. New roles & permissions tables
--    Nothing changes for staff yet: every area keeps following the old
--    permission table until it is switched over in Roles & permissions.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS roles (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    role_key    VARCHAR(40)  NULL,
    legacy_role VARCHAR(20)  NULL,
    name        VARCHAR(80)  NOT NULL,
    description VARCHAR(255) NOT NULL DEFAULT '',
    portal      ENUM('office','teacher','student','none') NOT NULL DEFAULT 'office',
    branch_rule ENUM('all','chosen','own') NOT NULL DEFAULT 'all',
    is_owner    TINYINT(1) NOT NULL DEFAULT 0,
    is_builtin  TINYINT(1) NOT NULL DEFAULT 0,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_role_key (role_key),
    UNIQUE KEY uniq_legacy_role (legacy_role),
    UNIQUE KEY uniq_role_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS role_areas (
    role_id  INT NOT NULL,
    area_key VARCHAR(40) NOT NULL,
    level    ENUM('none','view','edit','full') NOT NULL DEFAULT 'none',
    PRIMARY KEY (role_id, area_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS role_actions (
    role_id    INT NOT NULL,
    action_key VARCHAR(60) NOT NULL,
    PRIMARY KEY (role_id, action_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_roles (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    user_id    INT NOT NULL,
    role_id    INT NOT NULL,
    is_home    TINYINT(1) NOT NULL DEFAULT 0,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_user_role (user_id, role_id),
    KEY idx_user_roles_role (role_id),
    KEY idx_user_roles_home (user_id, is_home)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_role_branches (
    user_role_id INT NOT NULL,
    branch_id    INT NOT NULL,
    PRIMARY KEY (user_role_id, branch_id),
    KEY idx_urb_branch (branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS access_mismatches (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    page         VARCHAR(190) NOT NULL,
    role         VARCHAR(20)  NOT NULL,
    method       VARCHAR(8)   NOT NULL,
    old_verdict  VARCHAR(10)  NOT NULL,
    new_verdict  VARCHAR(10)  NOT NULL,
    new_reason   VARCHAR(255) NOT NULL DEFAULT '',
    hits         INT NOT NULL DEFAULT 1,
    last_user_id INT NULL,
    first_seen   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_mismatch (page, role, method, old_verdict, new_verdict)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- If an earlier copy of these tables exists without the newer parts, add them.
SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_roles' AND COLUMN_NAME = 'is_home');
SET @sql := IF(@has = 0,
    'ALTER TABLE user_roles ADD COLUMN is_home TINYINT(1) NOT NULL DEFAULT 0 AFTER role_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_roles' AND INDEX_NAME = 'idx_user_roles_home');
SET @sql := IF(@has = 0,
    'ALTER TABLE user_roles ADD KEY idx_user_roles_home (user_id, is_home)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE roles
    MODIFY portal ENUM('office','teacher','student','none') NOT NULL DEFAULT 'office';

-- The new Roles & permissions screens ship switched OFF (Feature switches).
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('feature_roles_editor', 'Roles & permissions (new)',
        'Show the new Roles & permissions screens (Owner only).',
        'Admin Modules', 0);

-- Activity log (2026-12): who acted (and the Owner behind "Log in as"),
-- which record, its branch, and before -> after values. Owner-only page;
-- entries older than one year are removed by the app. Safe to re-run.

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'real_user_id');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN real_user_id INT UNSIGNED NULL AFTER user_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'actor_name');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN actor_name VARCHAR(150) NULL AFTER real_user_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'entity_type');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN entity_type VARCHAR(30) NULL AFTER description', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'entity_id');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN entity_id INT UNSIGNED NULL AFTER entity_type', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'entity_label');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN entity_label VARCHAR(190) NULL AFTER entity_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN branch_id INT NULL AFTER entity_label', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND COLUMN_NAME = 'changes');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD COLUMN changes TEXT NULL AFTER branch_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_entity');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_entity (entity_type, entity_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_branch');
SET @sql := IF(@has = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Done. Next: sign in once as the Owner; the app fills in the built-in roles
-- and everyone's main role, then checks "0 differences" by itself.
