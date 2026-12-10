-- =============================================================================
-- database/schema.sql — full current-state schema snapshot
-- DB: mandari1_portal
--
-- Purpose: stand up a BRAND NEW environment in one shot, instead of replaying
-- 13+ historical migrations. This file is a SNAPSHOT, not history — it always
-- represents "what the schema looks like today", nothing more.
--
-- database/migrations/*.sql remains the append-only historical changelog for
-- upgrading an EXISTING install. Do not delete or replace it. The two files
-- serve different jobs:
--   - migrations/   -> upgrade an existing database, one change at a time
--   - schema.sql     -> create a brand new database at today's shape, in one run
--
-- HOW TO REGENERATE THIS FILE AFTER A NEW MIGRATION LANDS (do this, don't hand-
-- append to it):
--   1) Write the new migration as usual in database/migrations/YYYY-MM-DD_*.sql.
--   2) Add the same CREATE/ALTER statements to the correct section below, in
--      dependency order (a table must exist before another references it).
--   3) If it's a genuinely new table with its own ensure_*_table() in
--      includes/functions.php, add a new section for it in the same order the
--      app would create it.
--   4) Test by running this whole file against an EMPTY database and diffing
--      `SHOW CREATE TABLE` output for every table against a fully-migrated
--      reference database — they must match exactly.
--
-- Idempotent throughout: every statement is guarded (CREATE TABLE IF NOT
-- EXISTS, or an information_schema check + PREPARE/EXECUTE for ALTERs), so
-- this file is also safe to re-run against a partially-set-up database.
-- =============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- =============================================================================
-- SECTION 1 — Legacy base tables
--
-- users, students, teachers, classes, class_sessions, student_classes,
-- student_branches, teacher_branches, attendance, student_class_payments,
-- payment_transactions, audit_logs, branches
--
-- These predate this project's migrations/ folder — their CREATE TABLE
-- statements do not exist anywhere in the repo, only in the live production
-- database. Generate them with:
--
--   mysqldump -u USERNAME -p --no-data --skip-add-drop-table --routines=false \
--     mandari1_portal users students teachers classes class_sessions \
--     student_classes student_branches teacher_branches attendance \
--     student_class_payments payment_transactions audit_logs branches \
--     > legacy_base_tables.sql
--
-- Then paste the output below, replacing this placeholder block. All 13
-- tables must end up ENGINE=InnoDB (converted in
-- database/migrations/2026-06-15_innodb_and_drop_dead_tables.sql; a fresh
-- mysqldump from current production will already show InnoDB).
-- =============================================================================

-- >>> PASTE mysqldump OUTPUT FOR THE 13 LEGACY TABLES HERE <<<


-- =============================================================================
-- SECTION 2 — Release feature flags
-- Mirrors: database/migrations/2026-06-16_release_feature_flags.sql
-- =============================================================================

CREATE TABLE IF NOT EXISTS feature_flags (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    flag_key    VARCHAR(100)  NOT NULL UNIQUE,
    label       VARCHAR(255)  NOT NULL,
    description VARCHAR(500)  NOT NULL DEFAULT '',
    category    VARCHAR(100)  NOT NULL DEFAULT 'General',
    is_enabled  TINYINT(1)    NOT NULL DEFAULT 1,
    updated_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO feature_flags (flag_key, label, description, category, is_enabled) VALUES
  ('module_users',          'User Management',    'Create, edit and manage system user accounts.',                                'Admin Modules',  1),
  ('module_teachers',       'Teacher Management', 'View and manage teacher records.',                                             'Admin Modules',  1),
  ('module_branches',       'Branch Management',  'Create and manage school branches.',                                           'Admin Modules',  1),
  ('module_classes',        'Class Management',   'Create and manage classes and weekly sessions.',                               'Admin Modules',  1),
  ('module_online_classes', 'Online Classes',     'Teachers publish weekly availability; students book a recurring online slot.', 'Online Classes', 1),
  ('portal_teacher',        'Teacher Portal',     'Allow teachers to log in and access their dashboard.',                         'Portals',        1),
  ('module_students',       'Student Management', 'View and manage student records.',                                             'Admin Modules',  0),
  ('module_attendance',     'Attendance',         'Take and review attendance for class sessions.',                               'Admin Modules',  0),
  ('module_billing',        'Billing',            'Generate invoices, record payments, and waive fees.',                          'Admin Modules',  0),
  ('module_reports',        'Reports',            'View attendance, billing, and student reports.',                               'Admin Modules',  0),
  ('module_audit',          'Audit Logs',         'View system activity and login audit trail.',                                  'Admin Modules',  0),
  ('portal_student',        'Student Portal',     'Allow students to log in and access their dashboard.',                         'Portals',        0),
  ('module_backup',         'Database Backup',    'Download a full database backup.',                                             'Admin Modules',  1),
  ('feature_teacher_videos', 'Teacher Intro Videos',
        'Let teachers add a self-introduction video (embed link or upload) to their profile.', 'Portals', 0)
ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled);


-- =============================================================================
-- SECTION 3 — Role-based permissions
-- Mirrors: includes/functions.php ensure_role_permissions_table()
-- (No dedicated migration file exists for this table.)
--
-- NOTE: table only — the default role/module rows are seeded by the app the
-- first time any page runs (ensure_role_permissions_table() loops over
-- permission_roles() / permission_modules() and INSERT IGNOREs). No static
-- SQL seed here; leave the table empty and let the app populate it on first
-- load.
-- =============================================================================

CREATE TABLE IF NOT EXISTS role_permissions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    role       VARCHAR(20)  NOT NULL,
    module_key VARCHAR(100) NOT NULL,
    can_view   TINYINT(1)   NOT NULL DEFAULT 0,
    can_create TINYINT(1)   NOT NULL DEFAULT 0,
    can_edit   TINYINT(1)   NOT NULL DEFAULT 0,
    can_delete TINYINT(1)   NOT NULL DEFAULT 0,
    updated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_role_module (role, module_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =============================================================================
-- SECTION 4 — Teacher: public-visibility consent flag
-- Mirrors: database/migrations/2026-06-16_teacher_public_visibility.sql
-- Depends on: legacy `teachers` table (Section 1)
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND COLUMN_NAME = 'is_public');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE teachers ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 0 AFTER status',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Fresh installs have no existing teachers to backfill; harmless no-op if empty.
UPDATE teachers SET is_public = 1 WHERE is_public = 0;


-- =============================================================================
-- SECTION 5 — Teacher: self-introduction video columns
-- Mirrors: database/migrations/2026-06-22_teacher_intro_video.sql
-- Depends on: legacy `teachers` table (Section 1), feature_flags (Section 2)
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND COLUMN_NAME = 'intro_video_url');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE teachers ADD COLUMN intro_video_url VARCHAR(500) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND COLUMN_NAME = 'intro_video_file');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE teachers ADD COLUMN intro_video_file VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- =============================================================================
-- SECTION 6 — User & Branch address: City & State
-- Mirrors: deployemnt_folder/sql/archive/07_user_address_city_state.sql,
--          deployemnt_folder/sql/archive/08_branch_address_city_state.sql
-- Depends on: legacy `users` / `branches` tables (Section 1)
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'city');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN city VARCHAR(100) NULL AFTER address4',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'state');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN state VARCHAR(100) NULL AFTER city',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'city');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE branches ADD COLUMN city VARCHAR(100) NULL AFTER address4',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'state');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE branches ADD COLUMN state VARCHAR(100) NULL AFTER city',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- =============================================================================
-- SECTION 7 — Classes: online-class columns
-- Mirrors: includes/functions.php ensure_online_class_columns()
-- (No dedicated migration file exists for this — self-heals at runtime only.)
-- Depends on: legacy `classes` table (Section 1)
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'is_online');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN is_online TINYINT(1) NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'capacity');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN capacity INT UNSIGNED NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'subject');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN subject VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_provider');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_provider VARCHAR(20) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_id VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_link');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_link VARCHAR(500) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'meeting_password');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN meeting_password VARCHAR(100) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'start_date');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN start_date DATE NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'end_date');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE classes ADD COLUMN end_date DATE NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- =============================================================================
-- SECTION 8 — Packages, Levels & Credits — Phase 1 (package setup)
-- Mirrors: database/migrations/2026-06-19_packages_levels_credits.sql
-- Depends on: legacy `branches` table (Section 1), feature_flags (Section 2)
-- =============================================================================

CREATE TABLE IF NOT EXISTS programmes (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    name          VARCHAR(120)  NOT NULL,
    audience      ENUM('ADULTS','CHILDREN','GENERAL') NOT NULL DEFAULT 'GENERAL',
    materials_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    status        ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at    TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_programme_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS levels (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    programme_id INT          NOT NULL,
    name         VARCHAR(120) NOT NULL,
    sort_order   INT          NOT NULL DEFAULT 0,
    status       ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_level (programme_id, name),
    INDEX idx_levels_programme (programme_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Packages are GLOBAL — one shared price list applies at every branch, not
-- set per branch. Mirrors includes/functions.php ensure_packages_schema().
CREATE TABLE IF NOT EXISTS packages (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    level_id         INT           NOT NULL,
    label            VARCHAR(120)  NOT NULL,
    class_count      INT           NOT NULL,
    price_per_class  DECIMAL(10,2) NOT NULL,
    monthly_price    DECIMAL(10,2) NOT NULL,
    requires_deposit TINYINT(1)    NOT NULL DEFAULT 1,
    status           ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_level_classcount (level_id, class_count),
    INDEX idx_packages_level (level_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO feature_flags (flag_key, label, description, category, is_enabled) VALUES
  ('module_packages', 'Packages & Credits', 'Set up course packages by programme, level, credits, and price.', 'Admin Modules', 1)
ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled);

-- Upgrade path: an earlier build priced packages per branch — every branch
-- had its own identically-priced row per (level, class_count). Collapse to
-- the lowest id per group before dropping branch_id, repointing any
-- historical ledger/subscription/payment rows that reference a duplicate
-- first so past purchases still resolve to a package name. Mirrors
-- database/migrations/2026-07-16_packages_credits_global.sql. Idempotent.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'packages' AND COLUMN_NAME = 'branch_id');

SET @sql := IF(@has_col > 0,
    'CREATE TEMPORARY TABLE _pkg_keep AS
     SELECT level_id, class_count, MIN(id) AS keep_id
     FROM packages
     GROUP BY level_id, class_count',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_cl := (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger');
SET @sql := IF(@has_col > 0 AND @has_cl > 0,
    'UPDATE credit_ledger cl
     INNER JOIN packages p ON cl.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET cl.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_ss := (SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions');
SET @sql := IF(@has_col > 0 AND @has_ss > 0,
    'UPDATE student_subscriptions ss
     INNER JOIN packages p ON ss.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET ss.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_scp_pkg := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id');
SET @sql := IF(@has_col > 0 AND @has_scp_pkg > 0,
    'UPDATE student_class_payments scp
     INNER JOIN packages p ON scp.package_id = p.id
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     SET scp.package_id = k.keep_id
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0,
    'DELETE p FROM packages p
     INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count
     WHERE p.id <> k.keep_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0, 'DROP TEMPORARY TABLE _pkg_keep', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_col > 0,
    'ALTER TABLE packages
        DROP INDEX uniq_branch_level_classcount,
        DROP INDEX idx_packages_branch,
        DROP COLUMN branch_id,
        ADD UNIQUE KEY uniq_level_classcount (level_id, class_count)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- =============================================================================
-- SECTION 9 — Packages seed data (2026 Marketing Kit) — OPTIONAL
-- Mirrors: database/migrations/2026-06-19_packages_seed_pdf.sql
-- Only run this section if you want the client's catalogue pre-populated;
-- admins can otherwise build it from the UI. Remove this section for a blank
-- catalogue.
-- =============================================================================

INSERT IGNORE INTO programmes (name, audience, materials_fee) VALUES
  ('Great Wall Chinese', 'ADULTS',   124.00),
  ('Odonata',            'CHILDREN',  70.00);

INSERT IGNORE INTO levels (programme_id, name, sort_order)
SELECT p.id, x.name, x.sort_order
FROM programmes p
JOIN (
    SELECT 'Level 1'   AS name, 1 AS sort_order
    UNION ALL SELECT 'Level 2-3', 2
    UNION ALL SELECT 'Level 4-6', 3
) x
WHERE p.name = 'Great Wall Chinese';

INSERT IGNORE INTO levels (programme_id, name, sort_order)
SELECT p.id, x.name, x.sort_order
FROM programmes p
JOIN (
    SELECT '100 - 200 words'           AS name, 1 AS sort_order
    UNION ALL SELECT '300 - 400 words',           2
    UNION ALL SELECT '500 - 800 words & above',   3
) x
WHERE p.name = 'Odonata';

INSERT IGNORE INTO packages (level_id, label, class_count, price_per_class, monthly_price, requires_deposit)
SELECT l.id,
       CONCAT(d.class_count, ' classes / month'),
       d.class_count,
       d.price_per_class,
       d.class_count * d.price_per_class,
       d.requires_deposit
FROM (
    SELECT 'Great Wall Chinese' AS prog, 'Level 1'   AS lvl,  4 AS class_count, 45.00 AS price_per_class, 1 AS requires_deposit
    UNION ALL SELECT 'Great Wall Chinese', 'Level 1',    8, 40.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 1',   10, 40.00, 0
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3',  4, 50.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3',  8, 45.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3', 10, 45.00, 0
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6',  4, 55.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6',  8, 50.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6', 10, 50.00, 0
    UNION ALL SELECT 'Odonata', '100 - 200 words',          4, 45.00, 1
    UNION ALL SELECT 'Odonata', '100 - 200 words',          8, 40.00, 1
    UNION ALL SELECT 'Odonata', '100 - 200 words',         10, 40.00, 0
    UNION ALL SELECT 'Odonata', '300 - 400 words',          4, 50.00, 1
    UNION ALL SELECT 'Odonata', '300 - 400 words',          8, 45.00, 1
    UNION ALL SELECT 'Odonata', '300 - 400 words',         10, 45.00, 0
    UNION ALL SELECT 'Odonata', '500 - 800 words & above',  4, 55.00, 1
    UNION ALL SELECT 'Odonata', '500 - 800 words & above',  8, 50.00, 1
    UNION ALL SELECT 'Odonata', '500 - 800 words & above', 10, 50.00, 0
) d
JOIN programmes p  ON p.name = d.prog
JOIN levels     l  ON l.programme_id = p.id AND l.name = d.lvl;


-- =============================================================================
-- SECTION 10 — Credits Engine — Phase 2
-- Mirrors: database/migrations/2026-06-19_credits_engine.sql
-- Depends on: Section 8 (packages), legacy `classes` table (Section 1)
-- =============================================================================

-- A student's balance for a level is SUM(delta) — GLOBAL, not per branch:
-- credits earned at any branch spend at any branch. Mirrors
-- includes/functions.php ensure_credits_schema().
CREATE TABLE IF NOT EXISTS credit_ledger (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    level_id    INT          NOT NULL,
    delta       INT          NOT NULL,
    reason      ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND') NOT NULL DEFAULT 'ADJUSTMENT',
    package_id  INT          NULL,
    source_type VARCHAR(40)  NOT NULL DEFAULT 'manual',
    source_id   INT          NULL,
    note        VARCHAR(255) NOT NULL DEFAULT '',
    created_by  INT          NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cl_balance (student_id, level_id),
    INDEX idx_cl_student (student_id),
    INDEX idx_cl_source  (source_type, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS student_subscriptions (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    package_id  INT          NOT NULL,
    level_id    INT          NOT NULL,
    period      CHAR(7)      NOT NULL,
    status      ENUM('ACTIVE','CANCELLED') NOT NULL DEFAULT 'ACTIVE',
    created_by  INT          NULL,
    created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_student_level_period (student_id, level_id, period),
    INDEX idx_subs_student (student_id),
    INDEX idx_subs_package (package_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Upgrade path: credit_ledger / student_subscriptions used to be scoped per
-- branch. Drop branch_id from both — the SUM(delta) balance query
-- automatically merges what were previously separate per-branch totals for
-- the same (student, level), since every historical ledger row is
-- preserved, just no longer partitioned by branch. Idempotent.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE credit_ledger
        DROP INDEX idx_cl_balance,
        DROP COLUMN branch_id,
        ADD INDEX idx_cl_balance (student_id, level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_subscriptions DROP INDEX idx_subs_branch, DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- classes.level_id briefly existed here for Phase 4 credit deduction; credits
-- are now deducted from each STUDENT's own assigned level instead (see
-- student_levels / student_current_level() below) — drop it if still present.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'level_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE classes DROP INDEX idx_classes_level, DROP COLUMN level_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- A student's assigned pedagogical level — GLOBAL, not per branch: the same
-- level applies at every branch a student attends. One ACTIVE row per
-- student; promoting ends the old row and inserts a new one, so this table
-- doubles as a promotion history. Mirrors includes/functions.php
-- ensure_student_levels_schema().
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

-- Upgrade path: an earlier build had student_levels scoped per (student,
-- branch). Collapse to one ACTIVE row per student (keep the most recently
-- started) before dropping branch_id, so no student is left with two
-- "current" levels.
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


-- =============================================================================
-- SECTION 11 — Package Billing — Phase 3
-- Mirrors: database/migrations/2026-06-19_package_billing.sql
-- Depends on: legacy `student_class_payments` table (Section 1)
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE student_class_payments
        ADD COLUMN package_id      INT NULL AFTER class_id,
        ADD COLUMN subscription_id INT NULL AFTER package_id,
        ADD COLUMN level_id        INT NULL AFTER subscription_id,
        ADD INDEX idx_scp_package (package_id),
        ADD INDEX idx_scp_level (level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @class_nullable := (SELECT IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'class_id');
SET @sql := IF(@class_nullable = 'NO',
    'ALTER TABLE student_class_payments MODIFY class_id INT NULL',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Upgrade path: package invoices used to stamp a branch_id (denormalized
-- from the package, which was branch-scoped at the time). Packages are
-- global now, so drop it — the class's own branch_id (for legacy
-- class-billed rows) is still available via billing_item_joins(). Idempotent.
SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col > 0,
    'ALTER TABLE student_class_payments DROP COLUMN branch_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- =============================================================================
-- SECTION 12 — One-time Fee Catalogue — Phase 4
-- Mirrors: database/migrations/2026-06-19_fee_catalog.sql
-- Depends on: Section 11 (student_class_payments.level_id must already exist)
-- =============================================================================

CREATE TABLE IF NOT EXISTS fee_catalog (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(120)  NOT NULL,
    category   ENUM('REGISTRATION','MATERIALS','DEPOSIT','EXAM','OTHER') NOT NULL DEFAULT 'OTHER',
    amount     DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    refundable TINYINT(1)    NOT NULL DEFAULT 0,
    status     ENUM('ACTIVE','INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_fee_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'item_label');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE student_class_payments ADD COLUMN item_label VARCHAR(160) NULL AFTER level_id',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO fee_catalog (name, category, amount, refundable) VALUES
  ('Registration',                 'REGISTRATION',  0.00, 0),
  ('Deposit (refundable)',         'DEPOSIT',       0.00, 1),
  ('Materials - Great Wall Chinese','MATERIALS',  124.00, 0),
  ('Materials - Odonata',          'MATERIALS',    70.00, 0),
  ('HSK 1',                        'EXAM',        170.00, 0),
  ('HSK 2',                        'EXAM',        200.00, 0),
  ('HSK 3 & HSKK 1',               'EXAM',        350.00, 0),
  ('HSK 4 & HSKK 2',               'EXAM',        420.00, 0),
  ('HSK 5 & HSKK 3',               'EXAM',        480.00, 0),
  ('HSK 6 & HSKK 3',               'EXAM',        510.00, 0);


-- =============================================================================
-- SECTION 13 — User avatars
-- Mirrors: includes/functions.php ensure_avatar_table()
-- (No dedicated migration file exists for this table.)
-- Depends on: legacy `users` table (Section 1)
-- =============================================================================

CREATE TABLE IF NOT EXISTS user_avatars (
    user_id    INT PRIMARY KEY,
    filename   VARCHAR(255) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =============================================================================
-- SECTION 14 — Student enrollment history
-- Mirrors: includes/functions.php ensure_enrollment_history_table()
--          (base table has no migration file; column widening does:
--          database/migrations/2026-07-01_enrollment_history_datetime.sql)
-- Depends on: legacy `students` / `classes` tables (Section 1)
--
-- Created directly with DATETIME columns (today's shape) — the historical
-- DATE-to-DATETIME widening step is not needed for a fresh install.
-- =============================================================================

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


-- =============================================================================
-- SECTION 15 — Payment proofs
-- Mirrors: includes/functions.php ensure_payment_proofs_table()
-- (No dedicated migration file exists for this table.)
-- Depends on: legacy `student_class_payments` / `students` tables (Section 1)
-- =============================================================================

CREATE TABLE IF NOT EXISTS payment_proofs (
    id                       INT AUTO_INCREMENT PRIMARY KEY,
    student_class_payment_id INT          NOT NULL,
    student_id               INT          NOT NULL,
    filename                 VARCHAR(255) NOT NULL,
    original_name            VARCHAR(255) NOT NULL,
    amount                   DECIMAL(10,2) NOT NULL,
    notes                    TEXT         NULL,
    status                   ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
    admin_notes              TEXT         NULL,
    reviewed_by              INT          NULL,
    reviewed_at              DATETIME     NULL,
    uploaded_at              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pp_payment (student_class_payment_id),
    INDEX idx_pp_student (student_id),
    INDEX idx_pp_status  (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =============================================================================
-- SECTION 16 — Class session "not held" (cancellations) & replacements
-- Mirrors: database/migrations/2026-06-16_class_session_cancellations.sql,
--          database/migrations/2026-06-16_class_session_replacements.sql
-- Depends on: legacy `classes` / `class_sessions` tables (Section 1)
-- =============================================================================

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

CREATE TABLE IF NOT EXISTS class_session_replacements (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    class_id                  INT          NOT NULL,
    original_class_session_id INT          NOT NULL,
    original_date             DATE         NOT NULL,
    replacement_date          DATE         NOT NULL,
    start_time                TIME         NOT NULL,
    end_time                  TIME         NOT NULL,
    note                      VARCHAR(255) NOT NULL DEFAULT '',
    created_by                INT          NULL,
    created_at                TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_original (original_class_session_id, original_date),
    INDEX idx_csr_class (class_id),
    INDEX idx_csr_date (replacement_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =============================================================================
-- SECTION 17 — Performance indexes on legacy base tables
-- Mirrors: database/migrations/2026-07-03_performance_indexes.sql
-- Run LAST — depends on every column added in Sections 1-16 existing.
-- =============================================================================

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_role');
SET @sql := IF(@idx = 0, 'ALTER TABLE users ADD INDEX idx_users_role (role)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE users ADD INDEX idx_users_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_user');
SET @sql := IF(@idx = 0, 'ALTER TABLE students ADD INDEX idx_students_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE students ADD INDEX idx_students_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_user');
SET @sql := IF(@idx = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_branch');
SET @sql := IF(@idx = 0, 'ALTER TABLE classes ADD INDEX idx_classes_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_teacher');
SET @sql := IF(@idx = 0, 'ALTER TABLE classes ADD INDEX idx_classes_teacher (teacher_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE classes ADD INDEX idx_classes_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_is_online');
SET @sql := IF(@idx = 0, 'ALTER TABLE classes ADD INDEX idx_classes_is_online (is_online)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_class');
SET @sql := IF(@idx = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_class');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_branch');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_teacher');
SET @sql := IF(@idx = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_teacher (teacher_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_branch');
SET @sql := IF(@idx = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_session_date');
SET @sql := IF(@idx = 0, 'ALTER TABLE attendance ADD INDEX idx_att_session_date (class_session_id, attendance_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE attendance ADD INDEX idx_att_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_student_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_student_status (student_id, payment_status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_class');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_due');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_due (due_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions' AND INDEX_NAME = 'idx_pt_payment_date');
SET @sql := IF(@idx = 0, 'ALTER TABLE payment_transactions ADD INDEX idx_pt_payment_date (student_class_payment_id, payment_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_created');
SET @sql := IF(@idx = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_created (created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_module');
SET @sql := IF(@idx = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_module (module)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_user');
SET @sql := IF(@idx = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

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



-- =============================================================================
-- SECTION 18 — Flexible classes: any teacher, per-student level, drop-in booking
-- Mirrors: database/migrations/2026-07-10_flexible_classes.sql
-- Depends on: legacy `classes` / `class_sessions` / `attendance` tables (Section 1)
--
-- classes.level_id was dropped (Section 10) — a class no longer carries one
-- fixed level, credits deduct from each student's own assigned level instead.
-- classes.teacher_id is kept as the class's "default teacher" (shown/settable
-- in the class create/edit/view screens), but it's not authoritative for who
-- may take attendance — any teacher assigned to the class's branch still can,
-- and per-occurrence actual-taught-by is tracked separately and takes
-- precedence — see includes/functions.php ensure_class_session_teacher_
-- assignments_table(), ensure_class_session_bookings_table(),
-- ensure_attendance_flex_columns().
-- =============================================================================

CREATE TABLE IF NOT EXISTS class_session_teacher_assignments (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT      NOT NULL,
    session_date     DATE     NOT NULL,
    teacher_id       INT      NOT NULL,
    created_by       INT      NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_session_date_teacher (class_session_id, session_date, teacher_id), -- co-teaching: one row per teacher
    INDEX idx_csta_teacher (teacher_id),
    INDEX idx_csta_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- class_session_teacher_assignments only ever holds the CURRENT assignment
-- (upserted on takeover, deleted on release) — this table is the durable,
-- append-only teaching history for reporting (e.g. hours taught per teacher).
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

CREATE TABLE IF NOT EXISTS class_session_bookings (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT      NOT NULL,
    session_date     DATE     NOT NULL,
    student_id       INT      NOT NULL,
    status           ENUM('BOOKED','CANCELLED') NOT NULL DEFAULT 'BOOKED',
    booked_by        INT      NULL,
    created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_session_date_student (class_session_id, session_date, student_id),
    INDEX idx_csb_student (student_id),
    INDEX idx_csb_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'teacher_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE attendance ADD COLUMN teacher_id INT NULL, ADD INDEX idx_att_teacher (teacher_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'level_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE attendance ADD COLUMN level_id INT NULL, ADD INDEX idx_att_level (level_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- v6 role_permissions bump (reconcile_role_permission_defaults): students may
-- now book(create) a class session seat for a specific date. Fresh installs get
-- this from the app's own runtime seeding; this UPDATE only matters when
-- restoring a schema onto an already-provisioned role_permissions table.
UPDATE role_permissions SET can_create = 1
    WHERE role = 'STUDENT' AND module_key = 'module_classes';


-- =============================================================================
-- SECTION 19 — Refundable deposit tracker
-- Mirrors: database/migrations/2026-07-17_student_deposits.sql
-- Depends on: Section 12 (fee_catalog), Section 11 (student_class_payments)
--
-- A deposit is charged as an ordinary ONE_TIME student_class_payments line
-- (fee_catalog_id pointing at a DEPOSIT-category fee). Once that line is
-- fully paid, includes/functions.php deposit_charge() records it here as
-- HELD; deposit_return() flips it to RETURNED. Two entry points feed this:
-- Record Package Sale (pays instantly) and New Student Invoice's existing
-- deposit fee (paid later via Record Payment or a proof approval).
-- =============================================================================

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'fee_catalog_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE student_class_payments
        ADD COLUMN fee_catalog_id INT NULL AFTER item_label,
        ADD INDEX idx_scp_fee_catalog (fee_catalog_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS student_deposits (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    student_id                INT           NOT NULL,
    student_class_payment_id  INT           NULL,
    amount                    DECIMAL(10,2) NOT NULL,
    status                    ENUM('HELD','RETURNED') NOT NULL DEFAULT 'HELD',
    collected_at              DATE          NOT NULL,
    returned_at               DATE          NULL,
    returned_amount           DECIMAL(10,2) NULL,
    returned_method           VARCHAR(30)   NULL,
    note                      VARCHAR(255)  NOT NULL DEFAULT '',
    created_by                INT           NULL,
    returned_by               INT           NULL,
    created_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_sd_payment (student_class_payment_id),
    INDEX idx_sd_student (student_id),
    INDEX idx_sd_status  (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- =============================================================================
-- SECTION 20 — BRANCH_ADMIN: users.branch_id
-- Mirrors: database/migrations/2026-09-16_branch_admin_role.sql
-- Depends on: legacy `users` / `branches` tables (Section 1)
--
-- The single branch a BRANCH_ADMIN is pinned to. NULL for every other role:
-- SUPER_ADMIN/ADMIN are unscoped, teachers and students are scoped through
-- teacher_branches / student_branches instead. A BRANCH_ADMIN with a NULL
-- branch_id sees nothing — current_branch_id() fails closed. The matching
-- role_permissions rows are seeded by the app (ensure_role_permissions_table()
-- now loops over BRANCH_ADMIN too), so none are listed here.
-- =============================================================================

-- `role` is an ENUM: the new value has to exist in the type before any account
-- can hold it. Guarded on the current definition, so this is a no-op once done.
SET @role_type := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role');
SET @sql := IF(@role_type IS NOT NULL AND LOCATE('BRANCH_ADMIN', @role_type) = 0,
    "ALTER TABLE users MODIFY COLUMN role ENUM('SUPER_ADMIN','ADMIN','BRANCH_ADMIN','TEACHER','STUDENT','PARENT') NOT NULL",
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN branch_id INT NULL DEFAULT NULL AFTER role',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_branch');
SET @sql := IF(@idx = 0,
    'ALTER TABLE users ADD INDEX idx_users_branch (branch_id)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- Permission redesign (phase 1, shadow mode) — see includes/access.php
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

SET FOREIGN_KEY_CHECKS = 1;
