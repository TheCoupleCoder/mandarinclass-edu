-- ---------------------------------------------------------------------------
-- Public enrolment submissions — PHASE 2 (the write path)
-- Date: 2026-09-15
--
-- Phase 1 shipped modules/public/enroll.php as a form that stored nothing.
-- This adds the two tables behind it, so a visitor's submission becomes a
-- durable record that can be traced from first contact through to payment,
-- and later to the user/student rows created from it.
--
-- Mirrors ensure_enrolment_schema() in includes/enrolment.php — that function
-- creates the same tables at runtime, so a deploy that forgets this file still
-- works. This file exists so a deploy can create them up front.
--
-- TWO IDENTIFIERS, DELIBERATELY DIFFERENT JOBS
--   reference_code  "ENR00042" — the human one. Quoted in emails, WhatsApp and
--                   on the payment page so staff and visitor can talk about the
--                   same registration. Guessable, and that is fine: it opens
--                   nothing on its own.
--   access_token    64 hex chars — the secret in the status/payment URL. The
--                   visitor has no account and no password, so this token IS
--                   the authorisation to view and pay a submission. Never put
--                   it in an email subject, a log line, or a page the search
--                   engines can reach.
-- Splitting them is the point: a sequential code in a URL would let anyone
-- walk ENR00001…ENR00999 and read every applicant's name, IC and phone number.
--
-- reference_code is NULLable so it can be derived from the AUTO_INCREMENT id
-- immediately after insert (see enrolment_assign_reference_code()). Picking
-- MAX()+1 before the insert races under concurrent submissions; deriving it
-- from the id the insert just produced cannot. MySQL permits many NULLs in a
-- UNIQUE index, so the brief NULL window is legal — a row only ever holds NULL
-- inside the submitting transaction.
--
-- No foreign keys to users/students/classes on purpose: these are rows from
-- the open internet referring to things a visitor picked from a dropdown, and
-- a submission must survive the class it mentioned being deleted. The columns
-- are advisory pointers, always re-validated before use. payment_proofs
-- (Section 685 of schema.sql) takes the same approach.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS enrolment_submissions (
    id                    INT AUTO_INCREMENT PRIMARY KEY,

    -- Identity (see header)
    reference_code        VARCHAR(20)  NULL,
    access_token          CHAR(64)     NOT NULL,

    -- PENDING  → submitted, awaiting payment
    -- PAID     → visitor uploaded proof; awaiting staff verification
    -- CONFIRMED→ staff verified payment and created the account
    -- REJECTED → staff could not accept it (proof invalid, class full, …)
    -- CANCELLED→ withdrawn by the visitor or timed out
    -- Only PENDING and PAID are reachable from the public pages; the rest are
    -- for the admin review screen that follows this phase.
    status                ENUM('PENDING','PAID','CONFIRMED','REJECTED','CANCELLED')
                          NOT NULL DEFAULT 'PENDING',

    -- ── What they want to study (advisory pointers, re-validated on use) ──
    branch_id             INT          NULL,
    class_session_id      INT          NULL,
    programme_id          INT          NULL,
    preferred_start       DATE         NULL,
    class_format          ENUM('PHYSICAL','ONLINE','EITHER') NOT NULL DEFAULT 'PHYSICAL',

    -- ── The student ──
    -- Column names track users.* / students.* so the account-creation step is a
    -- mapping exercise rather than a translation one.
    enrol_for             ENUM('SELF','CHILD') NOT NULL DEFAULT 'SELF',
    full_name             VARCHAR(100) NOT NULL,
    preferred_name        VARCHAR(60)  NULL,
    chinese_name          VARCHAR(60)  NULL,
    date_of_birth         DATE         NOT NULL,
    gender                ENUM('MALE','FEMALE','OTHER') NULL,
    id_number             VARCHAR(50)  NULL,
    nationality           VARCHAR(60)  NULL,
    school_name           VARCHAR(120) NULL,

    -- ── Parent / guardian (required when the student is under 18) ──
    guardian_name         VARCHAR(100) NULL,
    guardian_relationship ENUM('MOTHER','FATHER','GRANDPARENT','GUARDIAN','OTHER') NULL,
    guardian_mobile       VARCHAR(30)  NULL,
    guardian_email        VARCHAR(100) NULL,

    -- ── Contact ──
    mobile_number         VARCHAR(30)  NOT NULL,
    email                 VARCHAR(100) NOT NULL,
    address1              VARCHAR(255) NULL,
    address2              VARCHAR(255) NULL,
    postcode              VARCHAR(20)  NULL,
    city                  VARCHAR(100) NULL,
    state                 VARCHAR(100) NULL,

    -- ── Mandarin background ──
    experience            ENUM('NONE','BASIC','INTERMEDIATE','ADVANCED') NOT NULL,
    prior_study           VARCHAR(150) NULL,
    hsk_level             VARCHAR(10)  NULL,
    -- Comma-separated goal keys (SCHOOL,EXAM,BUSINESS,TRAVEL,HERITAGE,INTEREST).
    -- A join table would be tidier, but these are never queried individually —
    -- they are read back to a human on one screen — and a CSV keeps a
    -- submission a single row, which is what the review screen wants.
    goals                 VARCHAR(255) NOT NULL DEFAULT '',

    -- ── Anything else ──
    referral_source       VARCHAR(20)  NULL,
    referral_name         VARCHAR(100) NULL,
    notes                 TEXT         NULL,

    -- ── Consent (PDPA evidence — record the answer, never infer it) ──
    consent_pdpa          TINYINT(1)   NOT NULL DEFAULT 0,
    consent_terms         TINYINT(1)   NOT NULL DEFAULT 0,
    consent_media         TINYINT(1)   NOT NULL DEFAULT 0,

    -- ── Payment ──
    -- amount_due is frozen at submission time from the configured registration
    -- fee. Reading the live constant on the payment page instead would change
    -- the price under someone who submitted last week.
    amount_due            DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    amount_paid           DECIMAL(10,2) NULL,
    paid_at               DATETIME     NULL,
    payer_note            VARCHAR(255) NULL,

    -- ── Conversion to a real account (filled by the step after this one) ──
    created_user_id       INT          NULL,
    created_student_id    INT          NULL,
    converted_at          DATETIME     NULL,

    -- ── Staff review ──
    admin_notes           TEXT         NULL,
    reviewed_by           INT          NULL,
    reviewed_at           DATETIME     NULL,

    -- ── Provenance (abuse investigation; client_ip() is Cloudflare-aware) ──
    submitted_ip          VARCHAR(45)  NOT NULL DEFAULT '',
    user_agent            VARCHAR(255) NOT NULL DEFAULT '',

    created_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uniq_es_reference (reference_code),
    UNIQUE KEY uniq_es_token (access_token),
    INDEX idx_es_status (status),
    INDEX idx_es_email (email),
    INDEX idx_es_created (created_at),
    -- Serves the per-IP submission throttle, which counts recent rows per IP.
    INDEX idx_es_ip_created (submitted_ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- Proof-of-payment files attached to a submission.
--
-- A separate table rather than columns on enrolment_submissions because a
-- visitor legitimately uploads more than once: the first screenshot is cropped,
-- they paid in two transfers, staff asked for a clearer copy. Keeping every
-- upload means the review screen can show what was actually sent and when,
-- instead of only whatever overwrote the last attempt.
--
-- Deliberately NOT the existing payment_proofs table: that one hangs off
-- student_class_payments and student_id, neither of which exists yet for
-- someone who has not been enrolled. Same idea, different anchor.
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


-- ---------------------------------------------------------------------------
-- The flag's description was written for phase 1 ("leave off while enrolment
-- submissions are not yet processed"). They are processed now, and a release
-- note that still tells the admin not to switch it on is worse than none.
-- The flag itself stays at whatever it currently is — turning a public page on
-- is a decision for Release Control, not for a migration.
-- ---------------------------------------------------------------------------

UPDATE feature_flags
SET description = 'Show the public enrolment form linked from the class schedule page. Submissions are stored as registrations (reference ENRxxxxx) and the visitor is given a private link to pay the registration fee and upload their receipt.'
WHERE flag_key = 'feature_public_enrollment';
