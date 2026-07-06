-- ---------------------------------------------------------------------------
-- Payment proofs table
-- Date written: 2026-07-04 (backfill — see note below)
--
-- Stores uploaded proof-of-payment files (receipt/transfer screenshot) linked
-- to a student_class_payments row, with an admin review workflow
-- (PENDING/APPROVED/REJECTED). Mirrors ensure_payment_proofs_table() in
-- includes/functions.php.
--
-- Backfill note: this table has existed in production since before this
-- repo's migrations/ folder tracked changes (it self-creates at runtime via
-- ensure_payment_proofs_table()). No migration file for it existed until
-- now; this one closes that gap. The true introduction date in production
-- is earlier and unknown — dating this file 2026-07-04 records when the
-- migration file itself was authored, not when the feature shipped.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, safe to re-run.
-- ---------------------------------------------------------------------------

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
