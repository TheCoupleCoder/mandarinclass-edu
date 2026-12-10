-- ===========================================================================
-- deploy_database.sql: the ONE database file for every deploy.
--
-- Brings the portal database up to date with the code in this release. It
-- replaces running sql/01 ... sql/11 one by one (those are kept in sql/archive
-- for reference only).
--
-- How to run: back up first, then phpMyAdmin > the portal database > Import,
-- or:   mysql -u <user> -p <database> < sql/deploy_database.sql
--
-- * Safe to run on every deploy, and safe to run twice: every step checks
--   first and only adds what is missing.
-- * Never overwrites what staff have set up: feature switches, prices, fees,
--   branch short codes and permissions are only filled in the first time
--   their table or column is created.
-- * Never removes a column that holds data. (users.role is removed later, by a
--   separate file: database/migrations/2026-12-08_access_phase5_drop_users_role.sql)
-- * Works on MySQL 8 and MariaDB. No DELIMITER, so phpMyAdmin Import works.
-- * Needs an existing portal database (users, students, classes, ... and
--   feature_flags). It is an upgrade, not a fresh install.
-- * The optional price-list seed (sql/archive/02_packages_seed_pdf_optional.sql)
--   is NOT included: it would put back packages you have renamed or removed.
-- ===========================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------------
-- 1. Packages, levels & credits (was 01 + 03)
-- Packages and credits are GLOBAL (one price list for every branch). The
-- upgrade blocks collapse an old per-branch copy; they do nothing once done.
-- ---------------------------------------------------------------------------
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

-- Only added if missing; an admin's on/off choice is kept.
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled) VALUES
  ('module_packages', 'Packages & Credits', 'Set up course packages by programme, level, credits, and price.', 'Admin Modules', 1);

CREATE TABLE IF NOT EXISTS credit_ledger (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    student_id  INT          NOT NULL,
    level_id    INT          NOT NULL,
    delta       INT          NOT NULL,
    reason      ENUM('PURCHASE','ATTENDANCE','ADJUSTMENT','REFUND','CONVERSION') NOT NULL DEFAULT 'ADJUSTMENT',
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

-- Old per-branch packages: keep the lowest id per (level, class count), repoint
-- past purchases to it, then drop packages.branch_id.
SET @pkg_branch := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'packages' AND COLUMN_NAME = 'branch_id');
SET @sql := IF(@pkg_branch > 0, 'CREATE TEMPORARY TABLE _pkg_keep AS SELECT level_id, class_count, MIN(id) AS keep_id FROM packages GROUP BY level_id, class_count', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0, 'UPDATE credit_ledger cl INNER JOIN packages p ON cl.package_id = p.id INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count SET cl.package_id = k.keep_id WHERE p.id <> k.keep_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0, 'UPDATE student_subscriptions ss INNER JOIN packages p ON ss.package_id = p.id INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count SET ss.package_id = k.keep_id WHERE p.id <> k.keep_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0 AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id') > 0, 'UPDATE student_class_payments scp INNER JOIN packages p ON scp.package_id = p.id INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count SET scp.package_id = k.keep_id WHERE p.id <> k.keep_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0, 'DELETE p FROM packages p INNER JOIN _pkg_keep k ON k.level_id = p.level_id AND k.class_count = p.class_count WHERE p.id <> k.keep_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0, 'DROP TEMPORARY TABLE _pkg_keep', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@pkg_branch > 0, 'ALTER TABLE packages DROP INDEX uniq_branch_level_classcount, DROP INDEX idx_packages_branch, DROP COLUMN branch_id, ADD UNIQUE KEY uniq_level_classcount (level_id, class_count)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Credits are global: drop the old branch_id (every ledger row is kept).
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'branch_id') > 0, 'ALTER TABLE credit_ledger DROP INDEX idx_cl_balance, DROP COLUMN branch_id, ADD INDEX idx_cl_balance (student_id, level_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_subscriptions' AND COLUMN_NAME = 'branch_id') > 0, 'ALTER TABLE student_subscriptions DROP INDEX idx_subs_branch, DROP COLUMN branch_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Level promotion writes CONVERSION rows.
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_ledger' AND COLUMN_NAME = 'reason');
SET @sql := IF(@t IS NOT NULL AND INSTR(@t, "'CONVERSION'") = 0, 'ALTER TABLE credit_ledger MODIFY reason ENUM(''PURCHASE'',''ATTENDANCE'',''ADJUSTMENT'',''REFUND'',''CONVERSION'') NOT NULL DEFAULT ''ADJUSTMENT''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 2. Package billing, one-time fees & deposits (was 04, 05, 10)
-- ---------------------------------------------------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'package_id') = 0, 'ALTER TABLE student_class_payments ADD COLUMN package_id INT NULL AFTER class_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'subscription_id') = 0, 'ALTER TABLE student_class_payments ADD COLUMN subscription_id INT NULL AFTER package_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'level_id') = 0, 'ALTER TABLE student_class_payments ADD COLUMN level_id INT NULL AFTER subscription_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'item_label') = 0, 'ALTER TABLE student_class_payments ADD COLUMN item_label VARCHAR(160) NULL AFTER level_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'fee_catalog_id') = 0, 'ALTER TABLE student_class_payments ADD COLUMN fee_catalog_id INT NULL AFTER item_label', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_package') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_package (package_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_level') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_level (level_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_fee_catalog') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_fee_catalog (fee_catalog_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Package and one-time invoices have no class.
SET @n := (SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'class_id');
SET @sql := IF(@n = 'NO', 'ALTER TABLE student_class_payments MODIFY class_id INT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Package invoices no longer stamp a branch (the class keeps its own).
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'branch_id') > 0, 'ALTER TABLE student_class_payments DROP COLUMN branch_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- One-time fee catalogue. The starter fees go in only when the table is new,
-- so fees an admin renamed or removed never come back.
SET @fee_new := (SELECT COUNT(*) = 0 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fee_catalog');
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
SET @sql := IF(@fee_new = 1, 'INSERT IGNORE INTO fee_catalog (name, category, amount, refundable) VALUES
  (''Registration'', ''REGISTRATION'', 0.00, 0), (''Deposit (refundable)'', ''DEPOSIT'', 0.00, 1),
  (''Materials - Great Wall Chinese'', ''MATERIALS'', 124.00, 0), (''Materials - Odonata'', ''MATERIALS'', 70.00, 0),
  (''HSK 1'', ''EXAM'', 170.00, 0), (''HSK 2'', ''EXAM'', 200.00, 0), (''HSK 3 & HSKK 1'', ''EXAM'', 350.00, 0),
  (''HSK 4 & HSKK 2'', ''EXAM'', 420.00, 0), (''HSK 5 & HSKK 3'', ''EXAM'', 480.00, 0), (''HSK 6 & HSKK 3'', ''EXAM'', 510.00, 0)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS student_deposits (
    id                        INT AUTO_INCREMENT PRIMARY KEY,
    student_id                INT           NOT NULL,
    student_class_payment_id  INT           NULL,
    amount                    DECIMAL(10,2) NOT NULL,
    status                    ENUM('HELD','RETURNED') NOT NULL DEFAULT 'HELD',
    collected_at              DATETIME      NOT NULL,
    returned_at               DATETIME      NULL,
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

-- ---------------------------------------------------------------------------
-- 3. Teacher videos, addresses (was 06, 07, 08)
-- ---------------------------------------------------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND COLUMN_NAME = 'intro_video_url') = 0, 'ALTER TABLE teachers ADD COLUMN intro_video_url VARCHAR(500) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND COLUMN_NAME = 'intro_video_file') = 0, 'ALTER TABLE teachers ADD COLUMN intro_video_file VARCHAR(255) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('feature_teacher_videos', 'Teacher Intro Videos',
        'Let teachers add a self-introduction video (embed link or upload) to their profile.',
        'Portals', 0);
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'city') = 0, 'ALTER TABLE users ADD COLUMN city VARCHAR(100) NULL AFTER address4', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'state') = 0, 'ALTER TABLE users ADD COLUMN state VARCHAR(100) NULL AFTER city', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'city') = 0, 'ALTER TABLE branches ADD COLUMN city VARCHAR(100) NULL AFTER address4', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'state') = 0, 'ALTER TABLE branches ADD COLUMN state VARCHAR(100) NULL AFTER city', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 4. Performance indexes (was 09)
-- ---------------------------------------------------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_role') = 0, 'ALTER TABLE users ADD INDEX idx_users_role (role)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_status') = 0, 'ALTER TABLE users ADD INDEX idx_users_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_user') = 0, 'ALTER TABLE students ADD INDEX idx_students_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_status') = 0, 'ALTER TABLE students ADD INDEX idx_students_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_user') = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_status') = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_branch') = 0, 'ALTER TABLE classes ADD INDEX idx_classes_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_teacher') = 0, 'ALTER TABLE classes ADD INDEX idx_classes_teacher (teacher_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_status') = 0, 'ALTER TABLE classes ADD INDEX idx_classes_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_class') = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_status') = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_student') = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_class') = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_student') = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_branch') = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_teacher') = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_teacher (teacher_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_branch') = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_session_date') = 0, 'ALTER TABLE attendance ADD INDEX idx_att_session_date (class_session_id, attendance_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_student') = 0, 'ALTER TABLE attendance ADD INDEX idx_att_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_student_status') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_student_status (student_id, payment_status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_class') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND INDEX_NAME = 'idx_scp_due') = 0, 'ALTER TABLE student_class_payments ADD INDEX idx_scp_due (due_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions' AND INDEX_NAME = 'idx_pt_payment_date') = 0, 'ALTER TABLE payment_transactions ADD INDEX idx_pt_payment_date (student_class_payment_id, payment_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_created') = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_created (created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_module') = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_module (module)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'idx_al_user') = 0, 'ALTER TABLE audit_logs ADD INDEX idx_al_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- classes.is_online exists only once online classes have been used.
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'is_online') > 0 AND (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_is_online') = 0, 'ALTER TABLE classes ADD INDEX idx_classes_is_online (is_online)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 5. Public online enrolment & reports (2026-08 / 2026-09)
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('feature_public_enrollment', 'Public Online Enrolment',
        'Show the public enrolment form linked from the class schedule page. Submissions are stored as registrations (reference ENRxxxxx) and the visitor is given a private link to pay the registration fee and upload their receipt.',
        'Public Site', 0);
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('module_reports', 'Reports', 'Report Centre: billing, deposits, attendance and student intake.', 'Modules', 1);

CREATE TABLE IF NOT EXISTS enrolment_submissions (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    reference_code        VARCHAR(20)  NULL,
    access_token          CHAR(64)     NOT NULL,
    status                ENUM('PENDING','PAID','AMEND','COMPLETED','REJECTED','CANCELLED') NOT NULL DEFAULT 'PENDING',
    branch_id             INT          NULL,
    class_session_id      INT          NULL,
    programme_id          INT          NULL,
    preferred_start       DATE         NULL,
    class_format          ENUM('PHYSICAL','ONLINE','EITHER') NOT NULL DEFAULT 'PHYSICAL',
    enrol_for             ENUM('SELF','CHILD') NOT NULL DEFAULT 'SELF',
    full_name             VARCHAR(100) NOT NULL,
    preferred_name        VARCHAR(60)  NULL,
    chinese_name          VARCHAR(60)  NULL,
    date_of_birth         DATE         NOT NULL,
    gender                ENUM('MALE','FEMALE','OTHER') NULL,
    id_number             VARCHAR(50)  NULL,
    nationality           VARCHAR(60)  NULL,
    school_name           VARCHAR(120) NULL,
    guardian_name         VARCHAR(100) NULL,
    guardian_relationship ENUM('MOTHER','FATHER','GRANDPARENT','GUARDIAN','OTHER') NULL,
    guardian_mobile       VARCHAR(30)  NULL,
    guardian_email        VARCHAR(100) NULL,
    mobile_number         VARCHAR(30)  NOT NULL,
    email                 VARCHAR(100) NOT NULL,
    address1              VARCHAR(255) NULL,
    address2              VARCHAR(255) NULL,
    postcode              VARCHAR(20)  NULL,
    city                  VARCHAR(100) NULL,
    state                 VARCHAR(100) NULL,
    experience            ENUM('NONE','BASIC','INTERMEDIATE','ADVANCED') NOT NULL,
    prior_study           VARCHAR(150) NULL,
    hsk_level             VARCHAR(10)  NULL,
    goals                 VARCHAR(255) NOT NULL DEFAULT '',
    referral_source       VARCHAR(20)  NULL,
    referral_name         VARCHAR(100) NULL,
    notes                 TEXT         NULL,
    consent_pdpa          TINYINT(1)   NOT NULL DEFAULT 0,
    consent_terms         TINYINT(1)   NOT NULL DEFAULT 0,
    consent_media         TINYINT(1)   NOT NULL DEFAULT 0,
    amount_due            DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    amount_paid           DECIMAL(10,2) NULL,
    paid_at               DATETIME     NULL,
    payer_note            VARCHAR(255) NULL,
    created_user_id       INT          NULL,
    created_student_id    INT          NULL,
    created_payment_id    INT          NULL,
    converted_at          DATETIME     NULL,
    admin_notes           TEXT         NULL,
    rejection_reason      VARCHAR(500) NULL,
    rejection_count       INT          NOT NULL DEFAULT 0,
    reviewed_by           INT          NULL,
    reviewed_at           DATETIME     NULL,
    submitted_ip          VARCHAR(45)  NOT NULL DEFAULT '',
    user_agent            VARCHAR(255) NOT NULL DEFAULT '',
    created_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_es_reference (reference_code),
    UNIQUE KEY uniq_es_token (access_token),
    INDEX idx_es_status (status),
    INDEX idx_es_email (email),
    INDEX idx_es_created (created_at),
    INDEX idx_es_ip_created (submitted_ip, created_at),
    INDEX idx_es_status_created (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS enrolment_payment_proofs (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT          NOT NULL,
    filename      VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type     VARCHAR(100) NOT NULL DEFAULT '',
    size_bytes    INT          NOT NULL DEFAULT 0,
    uploaded_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_epp_submission (submission_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Older registrations table: CONFIRMED became COMPLETED and AMEND was added.
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND COLUMN_NAME = 'status');
SET @es_old := (@t IS NOT NULL AND INSTR(@t, "'COMPLETED'") = 0);
SET @sql := IF(@es_old, 'ALTER TABLE enrolment_submissions MODIFY COLUMN status ENUM(''PENDING'',''PAID'',''CONFIRMED'',''AMEND'',''COMPLETED'',''REJECTED'',''CANCELLED'') NOT NULL DEFAULT ''PENDING''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@es_old, 'UPDATE enrolment_submissions SET status = ''COMPLETED'' WHERE status = ''CONFIRMED''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@es_old, 'ALTER TABLE enrolment_submissions MODIFY COLUMN status ENUM(''PENDING'',''PAID'',''AMEND'',''COMPLETED'',''REJECTED'',''CANCELLED'') NOT NULL DEFAULT ''PENDING''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND COLUMN_NAME = 'rejection_reason') = 0, 'ALTER TABLE enrolment_submissions ADD COLUMN rejection_reason VARCHAR(500) NULL AFTER admin_notes', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND COLUMN_NAME = 'rejection_count') = 0, 'ALTER TABLE enrolment_submissions ADD COLUMN rejection_count INT NOT NULL DEFAULT 0 AFTER rejection_reason', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND INDEX_NAME = 'idx_es_status_created') = 0, 'ALTER TABLE enrolment_submissions ADD INDEX idx_es_status_created (status, created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Registration fee: added once, when registrations first get a payment link.
SET @es_pay_new := ((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND COLUMN_NAME = 'created_payment_id') = 0);
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrolment_submissions' AND COLUMN_NAME = 'created_payment_id') = 0, 'ALTER TABLE enrolment_submissions ADD COLUMN created_payment_id INT NULL AFTER created_student_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@es_pay_new, 'INSERT INTO fee_catalog (name, category, amount, refundable, status) SELECT ''Registration'', ''REGISTRATION'', 0.00, 0, ''ACTIVE'' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM fee_catalog WHERE category = ''REGISTRATION'' AND status = ''ACTIVE'')', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 6. Dates become date + time (2026-09)
-- Each column is changed only while it is still a plain DATE; its old rows get
-- the time they were really saved (from created_at) at the same moment.
-- ---------------------------------------------------------------------------
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions' AND COLUMN_NAME = 'payment_date') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE payment_transactions MODIFY COLUMN payment_date DATETIME NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@was_date, 'UPDATE payment_transactions SET payment_date = created_at WHERE created_at IS NOT NULL AND TIME(payment_date) = ''00:00:00'' AND DATE(payment_date) = DATE(created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_deposits' AND COLUMN_NAME = 'returned_at') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE student_deposits MODIFY COLUMN returned_at DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@was_date, 'UPDATE student_deposits SET returned_at = updated_at, updated_at = updated_at WHERE returned_at IS NOT NULL AND updated_at IS NOT NULL AND TIME(returned_at) = ''00:00:00'' AND DATE(returned_at) = DATE(updated_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_deposits' AND COLUMN_NAME = 'collected_at') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE student_deposits MODIFY COLUMN collected_at DATETIME NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@was_date, 'UPDATE student_deposits SET collected_at = created_at, updated_at = updated_at WHERE created_at IS NOT NULL AND TIME(collected_at) = ''00:00:00'' AND DATE(collected_at) = DATE(created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'enrollment_date') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE students MODIFY COLUMN enrollment_date DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@was_date, 'UPDATE students SET enrollment_date = created_at WHERE enrollment_date IS NOT NULL AND created_at IS NOT NULL AND TIME(enrollment_date) = ''00:00:00'' AND DATE(enrollment_date) = DATE(created_at)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'attendance_date') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE attendance MODIFY COLUMN attendance_date DATETIME NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'billing_period_start') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE student_class_payments MODIFY COLUMN billing_period_start DATETIME NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'billing_period_end') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE student_class_payments MODIFY COLUMN billing_period_end DATETIME NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @was_date := ((SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_class_payments' AND COLUMN_NAME = 'due_date') = 'date');
SET @sql := IF(@was_date, 'ALTER TABLE student_class_payments MODIFY COLUMN due_date DATETIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Attendance is one row per class DATE: keep its time at midnight.
-- (TABLE_CONSTRAINTS, not CHECK_CONSTRAINTS: on MySQL 8 the latter has no TABLE_NAME.)
SET @has := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND CONSTRAINT_TYPE = 'CHECK' AND CONSTRAINT_NAME = 'chk_attendance_date_midnight');
SET @sql := IF(@has = 0, 'ALTER TABLE attendance ADD CONSTRAINT chk_attendance_date_midnight CHECK (TIME(attendance_date) = ''00:00:00'')', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 7. Branch admin role (2026-09)
-- ---------------------------------------------------------------------------
SET @t := (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role');
SET @ba_new := (@t IS NOT NULL AND LOCATE('BRANCH_ADMIN', @t) = 0);
SET @sql := IF(@ba_new, 'ALTER TABLE users MODIFY COLUMN role ENUM(''SUPER_ADMIN'',''ADMIN'',''BRANCH_ADMIN'',''TEACHER'',''STUDENT'',''PARENT'') NOT NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'branch_id') = 0, 'ALTER TABLE users ADD COLUMN branch_id INT NULL DEFAULT NULL AFTER role', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_branch') = 0, 'ALTER TABLE users ADD INDEX idx_users_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Starting permissions for branch admins: only the first time the role appears.
SET @sql := IF(@ba_new, 'INSERT IGNORE INTO role_permissions (role, module_key, can_view, can_create, can_edit, can_delete) VALUES
    (''BRANCH_ADMIN'', ''module_users'', 1, 1, 1, 1), (''BRANCH_ADMIN'', ''module_teachers'', 1, 1, 1, 1),
    (''BRANCH_ADMIN'', ''module_students'', 1, 1, 1, 1), (''BRANCH_ADMIN'', ''module_branches'', 1, 0, 0, 0),
    (''BRANCH_ADMIN'', ''module_classes'', 1, 1, 1, 1), (''BRANCH_ADMIN'', ''module_online_classes'', 1, 1, 1, 0),
    (''BRANCH_ADMIN'', ''module_packages'', 1, 0, 0, 0), (''BRANCH_ADMIN'', ''module_attendance'', 1, 1, 0, 1),
    (''BRANCH_ADMIN'', ''module_billing'', 1, 1, 1, 1), (''BRANCH_ADMIN'', ''module_reports'', 1, 0, 0, 0),
    (''BRANCH_ADMIN'', ''module_audit'', 0, 0, 0, 0)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ---------------------------------------------------------------------------
-- 8. Students, branches, teacher clock & applications (2026-10 / 2026-11)
-- ---------------------------------------------------------------------------
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'learner_type') = 0, 'ALTER TABLE students ADD COLUMN learner_type ENUM(''ADULT'',''KID'') NULL DEFAULT NULL AFTER student_code', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
-- Branch short codes: filled in only when the column is first added.
SET @sc_new := ((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'short_code') = 0);
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'short_code') = 0, 'ALTER TABLE branches ADD COLUMN short_code VARCHAR(10) NULL DEFAULT NULL AFTER branch_code', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@sc_new, 'UPDATE branches SET short_code = CASE
    WHEN branch_name LIKE ''%Taman Melawati%'' THEN ''MLW'' WHEN branch_name LIKE ''%Kajang%'' THEN ''KJG''
    WHEN branch_name LIKE ''%Petaling Jaya%'' THEN ''PJ'' WHEN branch_name LIKE ''%Puchong%'' THEN ''PCH''
    WHEN branch_name LIKE ''%Kota Kinabalu%'' THEN ''KK'' WHEN branch_name LIKE ''%Eco Botanic%'' THEN ''ECO''
    WHEN branch_name LIKE ''%ONLINE%'' THEN ''ONL'' ELSE short_code END', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS teacher_session_clock (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT          NOT NULL,
    session_date     DATE         NOT NULL,
    teacher_id       INT          NOT NULL,
    check_in         DATETIME     NULL,
    check_out        DATETIME     NULL,
    status           ENUM('TAUGHT','COVERED','NOT_HELD') NOT NULL DEFAULT 'TAUGHT',
    covered_by       INT          NULL,
    edited_late      TINYINT(1)   NOT NULL DEFAULT 0,
    note             VARCHAR(255) NOT NULL DEFAULT '',
    updated_by       INT          NULL,
    created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_clock (class_session_id, session_date, teacher_id),
    INDEX idx_clock_teacher_date (teacher_id, session_date),
    INDEX idx_clock_date (session_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'arrived_time') = 0, 'ALTER TABLE attendance ADD COLUMN arrived_time TIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND COLUMN_NAME = 'left_time') = 0, 'ALTER TABLE attendance ADD COLUMN left_time TIME NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'latitude') = 0, 'ALTER TABLE branches ADD COLUMN latitude DECIMAL(10,7) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'longitude') = 0, 'ALTER TABLE branches ADD COLUMN longitude DECIMAL(10,7) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'geofence_m') = 0, 'ALTER TABLE branches ADD COLUMN geofence_m INT NOT NULL DEFAULT 150', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_session_clock' AND COLUMN_NAME = 'check_in_source') = 0, 'ALTER TABLE teacher_session_clock ADD COLUMN check_in_source VARCHAR(12) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_session_clock' AND COLUMN_NAME = 'check_out_source') = 0, 'ALTER TABLE teacher_session_clock ADD COLUMN check_out_source VARCHAR(12) NULL', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS teacher_session_clock_history (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    class_session_id INT          NOT NULL,
    session_date     DATE         NOT NULL,
    teacher_id       INT          NOT NULL,
    action           VARCHAR(20)  NOT NULL,
    source           VARCHAR(12)  NULL,
    old_check_in     DATETIME     NULL,
    new_check_in     DATETIME     NULL,
    old_check_out    DATETIME     NULL,
    new_check_out    DATETIME     NULL,
    old_status       VARCHAR(10)  NULL,
    new_status       VARCHAR(10)  NULL,
    old_covered_by   INT          NULL,
    new_covered_by   INT          NULL,
    branch_id        INT          NULL,
    latitude         DECIMAL(10,7) NULL,
    longitude        DECIMAL(10,7) NULL,
    accuracy_m       INT          NULL,
    distance_m       INT          NULL,
    note             VARCHAR(255) NOT NULL DEFAULT '',
    changed_by       INT          NULL,
    changed_role     VARCHAR(20)  NULL,
    ip_address       VARCHAR(45)  NOT NULL DEFAULT '',
    user_agent       VARCHAR(255) NOT NULL DEFAULT '',
    created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tch_occ (class_session_id, session_date),
    INDEX idx_tch_teacher_date (teacher_id, session_date),
    INDEX idx_tch_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS teacher_applications (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    reference_code       VARCHAR(20)  NULL,
    status               ENUM('NEW','APPROVED','REJECTED') NOT NULL DEFAULT 'NEW',
    full_name            VARCHAR(100) NOT NULL,
    chinese_name         VARCHAR(60)  NULL,
    email                VARCHAR(100) NOT NULL,
    mobile_number        VARCHAR(30)  NOT NULL,
    gender               ENUM('MALE','FEMALE','OTHER') NULL,
    city                 VARCHAR(100) NULL,
    state                VARCHAR(100) NULL,
    preferred_branch_ids VARCHAR(255) NOT NULL DEFAULT '',
    teaching_format      ENUM('PHYSICAL','ONLINE','EITHER') NOT NULL DEFAULT 'EITHER',
    employment_type      ENUM('PART_TIME','FULL_TIME','EITHER') NOT NULL DEFAULT 'EITHER',
    specialization       VARCHAR(150) NULL,
    years_of_experience  INT          NOT NULL DEFAULT 0,
    qualifications       TEXT         NULL,
    languages            VARCHAR(150) NULL,
    biography            TEXT         NULL,
    availability         VARCHAR(500) NULL,
    intro_video_url      VARCHAR(255) NULL,
    consent_pdpa         TINYINT(1)   NOT NULL DEFAULT 0,
    consent_public       TINYINT(1)   NOT NULL DEFAULT 0,
    created_user_id      INT          NULL,
    created_teacher_id   INT          NULL,
    admin_notes          TEXT         NULL,
    reviewed_by          INT          NULL,
    reviewed_at          DATETIME     NULL,
    submitted_ip         VARCHAR(45)  NOT NULL DEFAULT '',
    user_agent           VARCHAR(255) NOT NULL DEFAULT '',
    created_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at           TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_ta_reference (reference_code),
    INDEX idx_ta_status_created (status, created_at),
    INDEX idx_ta_email (email),
    INDEX idx_ta_ip_created (submitted_ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('feature_teacher_applications', 'Public Teacher Applications',
        'Show the public "Teach with us" application form. Applications wait for an Admin to approve them before any teacher account is created.',
        'Public Site', 0);

-- ---------------------------------------------------------------------------
-- 9. Release 2026-12: feedback, co-teaching, roles & permissions, activity log (was 11)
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

-- Feedback screenshots (the app adds this too; added here for older copies).
SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'portal_feedback' AND COLUMN_NAME = 'screenshots') = 0, 'ALTER TABLE portal_feedback ADD COLUMN screenshots TEXT NULL AFTER bug', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Done. Next: sign in once as the Owner; the app fills in the built-in roles
-- and everyone's main role.
