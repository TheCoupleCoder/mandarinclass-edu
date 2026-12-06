-- ---------------------------------------------------------------------------
-- Portal feedback (menu › Feedback)
-- Date: 2026-12-06
--
-- Teachers and admins send what's hard, what to improve and bugs from
-- modules/account/feedback.php. Each row is saved here, then emailed to
-- FEEDBACK_EMAIL (config/constants.php).
--
-- Running this file is optional: ensure_feedback_schema() in
-- includes/feedback.php does the same on page load.
-- Idempotent: safe to run more than once.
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
