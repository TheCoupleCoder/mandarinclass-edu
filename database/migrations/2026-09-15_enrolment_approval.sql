-- ---------------------------------------------------------------------------
-- Public enrolment — admin approval workflow
-- Date: 2026-09-15 (runs after 2026-09-15_enrolment_submissions.sql)
--
-- Adds the two statuses the review loop needs and the one field the visitor is
-- allowed to see about a rejection.
--
-- THE REVIEW LOOP
--   PENDING  --visitor uploads receipt-->  PAID
--   PAID     --admin approves-->           COMPLETED   (account created, enrolled)
--   PAID     --admin rejects-->            REJECTED    (visitor asked for better proof)
--   REJECTED --visitor uploads again-->    AMEND
--   AMEND    --admin approves/rejects-->   COMPLETED / REJECTED
--
-- AMEND exists rather than sending the row back to PAID so the queue can tell
-- "never been looked at" from "looked at, bounced, and now resubmitted". The
-- second is the more urgent of the two — someone is waiting on a reply they
-- have already been made to wait for once — and a single PAID status would
-- hide that distinction from whoever works the queue.
--
-- COMPLETED replaces the earlier CONFIRMED placeholder, which nothing ever
-- wrote: the approval step creates the account and the enrolment, so the word
-- for it is "completed", not "confirmed". The enum keeps CONFIRMED out
-- entirely rather than carrying a synonym nobody sets.
--
-- rejection_reason is shown VERBATIM to the visitor on the public status page,
-- which is the whole point of it being a separate column from admin_notes:
--   rejection_reason -> the visitor reads this ("the amount doesn't match")
--   admin_notes      -> internal, never rendered on a public page
-- Keeping one field for both would eventually put a private note about a
-- customer in front of that customer.
--
-- Idempotent: every ALTER is guarded, safe to re-run.
-- ---------------------------------------------------------------------------

-- 1) Widen the status enum. MODIFY is not conditional, but it is harmless to
--    repeat: re-applying the same definition is a no-op.
ALTER TABLE enrolment_submissions
    MODIFY COLUMN status
        ENUM('PENDING','PAID','AMEND','COMPLETED','REJECTED','CANCELLED')
        NOT NULL DEFAULT 'PENDING';

-- 2) Reason shown to the visitor when a submission is rejected.
SET @col := (SELECT COUNT(*) FROM information_schema.columns
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'enrolment_submissions'
      AND COLUMN_NAME = 'rejection_reason');
SET @sql := IF(@col = 0,
    'ALTER TABLE enrolment_submissions ADD COLUMN rejection_reason VARCHAR(500) NULL AFTER admin_notes',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) How many times this submission has been bounced back for better proof.
--    Surfaced in the queue: a third rejection usually means the problem is not
--    the screenshot, and someone should pick up the phone instead.
SET @col := (SELECT COUNT(*) FROM information_schema.columns
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'enrolment_submissions'
      AND COLUMN_NAME = 'rejection_count');
SET @sql := IF(@col = 0,
    'ALTER TABLE enrolment_submissions ADD COLUMN rejection_count INT NOT NULL DEFAULT 0 AFTER rejection_reason',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4) Any pre-existing CONFIRMED rows (there should be none — nothing wrote it)
--    become COMPLETED so the word disappears from the data as well as the enum.
UPDATE enrolment_submissions SET status = 'COMPLETED' WHERE status = 'CONFIRMED';

-- 5) The queue is worked by status, newest first; this index serves that
--    ordering directly instead of filesorting the whole table once the
--    submissions pile up.
SET @idx := (SELECT COUNT(*) FROM information_schema.statistics
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'enrolment_submissions'
      AND INDEX_NAME = 'idx_es_status_created');
SET @sql := IF(@idx = 0,
    'ALTER TABLE enrolment_submissions ADD INDEX idx_es_status_created (status, created_at)',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
