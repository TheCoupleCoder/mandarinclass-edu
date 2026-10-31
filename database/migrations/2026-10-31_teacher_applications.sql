-- ---------------------------------------------------------------------------
-- Public teacher applications ("Teach with us")
-- Date: 2026-10-31
--
-- teacher_applications holds what a visitor submits on
-- modules/public/teach-with-us.php. Nothing is written to users / teachers
-- until an ADMIN or SUPER_ADMIN approves the row in Teachers → Applications.
--
--   NEW  --approve-->  APPROVED  (created_user_id / created_teacher_id set)
--   NEW  --decline-->  REJECTED
--
-- The release flag ships OFF: the form is on the open internet.
--
-- Running this file is optional: ensure_teacher_applications_schema() in
-- includes/teacher-applications.php does the same on page load.
-- Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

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
VALUES (
    'feature_teacher_applications',
    'Public Teacher Applications',
    'Show the public "Teach with us" application form. Applications wait for an Admin to approve them before any teacher account is created.',
    'Public Site',
    0
);
