-- ---------------------------------------------------------------------------
-- Reporting — carry a time on the dates, and backfill the times we already have
-- Date: 2026-09-15
--
-- Every DATE column the reports read becomes DATETIME, so a report row can say
-- "15 Sep 2026, 4:00 pm" instead of just "15 Sep 2026", and two payments on the
-- same day sort in the order they actually happened.
--
-- ─────────────────────────────────────────────────────────────────────────────
-- TWO KINDS OF DATE LIVE IN HERE, AND THEY ARE NOT THE SAME THING
--
-- MOMENT columns — something happened at an instant. These get a real time
-- written into them from now on:
--     payment_transactions.payment_date
--     student_deposits.collected_at / returned_at
--     students.enrollment_date
--
-- SLOT / BOUNDARY columns — these name a day or bound a period, and are
-- compared with =, joined on, or used as range edges. They are widened to
-- DATETIME for consistency, but they KEEP 00:00:00 and no code writes a real
-- time into them:
--     attendance.attendance_date
--     student_class_payments.billing_period_start / billing_period_end
--     student_class_payments.due_date
--
-- Why attendance_date must stay at midnight, specifically:
--   attendance carries UNIQUE KEY uq_attendance (class_id, student_id,
--   attendance_date). That key is the only thing stopping one student having
--   two attendance rows for the same class on the same day. Put a real time in
--   that column and the key stops meaning "once per day" — a student could be
--   PRESENT at 09:00 and ABSENT at 14:00 on the 15th, and the register would
--   show whichever row it happened to read. The register, bookings,
--   cancellations and replacements also all match this column against a plain
--   'Y-m-d' string. The moment an attendance row was actually recorded is
--   already kept, accurately, in attendance.created_at / updated_at — that is
--   the column the attendance report now shows a time from.
--
-- ─────────────────────────────────────────────────────────────────────────────
-- THE RANGE-FILTER TRAP THIS CREATES
--
--   WHERE payment_date BETWEEN '2026-09-01' AND '2026-09-30'
--
-- was exact while the column was a DATE. Against a DATETIME it silently means
-- "... AND '2026-09-30 00:00:00'", so every payment taken during the working
-- day on the 30th drops out of the report — and nothing errors, the totals are
-- just quietly wrong. Every such filter has been rewritten as
--
--   WHERE payment_date >= :start AND payment_date < :end + INTERVAL 1 DAY
--
-- which is both correct and still index-friendly (unlike DATE(payment_date)).
--
-- ─────────────────────────────────────────────────────────────────────────────
-- BACKFILL
--
-- A plain ALTER leaves every existing row at 00:00:00, which would make all
-- historic rows sort as a midnight block. Where the row also has a created_at
-- (a real timestamp) AND its date matches, the time is copied across, so
-- history keeps the order it actually happened in. Rows whose created_at falls
-- on a different day are left at midnight on purpose: those are backdated
-- entries, and inventing a time for them would be worse than admitting we do
-- not know it.
--
-- Idempotent: MODIFY is repeatable, and the backfills only touch rows still at
-- exactly 00:00:00, so re-running never shifts a time twice.
-- ---------------------------------------------------------------------------

-- ── MOMENT columns ─────────────────────────────────────────────────────────

ALTER TABLE payment_transactions
    MODIFY COLUMN payment_date DATETIME NOT NULL;

UPDATE payment_transactions
SET payment_date = created_at
WHERE created_at IS NOT NULL
  AND TIME(payment_date) = '00:00:00'
  AND DATE(payment_date) = DATE(created_at);

ALTER TABLE student_deposits
    MODIFY COLUMN collected_at DATETIME NOT NULL,
    MODIFY COLUMN returned_at  DATETIME NULL;

-- ORDER MATTERS, AND SO DOES THE updated_at = updated_at.
--
-- student_deposits.updated_at is ON UPDATE CURRENT_TIMESTAMP, so ANY update to
-- a row rewrites it to "now". The returned_at backfill below reads updated_at
-- as its evidence of when the deposit went back — so if the collected_at
-- backfill runs first and bumps updated_at, that evidence is destroyed before
-- it is read, and every returned deposit is silently left at midnight.
--
-- Two defences: returned_at is backfilled FIRST, and both statements assign
-- updated_at to itself, which suppresses the automatic bump entirely. Either
-- alone would do; together they mean the order can be changed later without
-- quietly breaking it again.

UPDATE student_deposits
SET returned_at = updated_at,
    updated_at = updated_at
WHERE returned_at IS NOT NULL
  AND updated_at IS NOT NULL
  AND TIME(returned_at) = '00:00:00'
  AND DATE(returned_at) = DATE(updated_at);

UPDATE student_deposits
SET collected_at = created_at,
    updated_at   = updated_at
WHERE created_at IS NOT NULL
  AND TIME(collected_at) = '00:00:00'
  AND DATE(collected_at) = DATE(created_at);

ALTER TABLE students
    MODIFY COLUMN enrollment_date DATETIME NULL;

UPDATE students
SET enrollment_date = created_at
WHERE enrollment_date IS NOT NULL
  AND created_at IS NOT NULL
  AND TIME(enrollment_date) = '00:00:00'
  AND DATE(enrollment_date) = DATE(created_at);

-- ── SLOT / BOUNDARY columns (widened, but stay at midnight) ────────────────

ALTER TABLE attendance
    MODIFY COLUMN attendance_date DATETIME NOT NULL;

ALTER TABLE student_class_payments
    MODIFY COLUMN billing_period_start DATETIME NOT NULL,
    MODIFY COLUMN billing_period_end   DATETIME NOT NULL,
    MODIFY COLUMN due_date             DATETIME NULL;

-- Sanity check after running (expect uq_attendance still listed, and every
-- attendance_date at 00:00:00):
--   SHOW INDEX FROM attendance WHERE Key_name = 'uq_attendance';
--   SELECT COUNT(*) FROM attendance WHERE TIME(attendance_date) <> '00:00:00';

-- ---------------------------------------------------------------------------
-- Make the "slot columns stay at midnight" rule self-enforcing.
--
-- Everything above depends on attendance_date never carrying a real time: the
-- uq_attendance unique key stops meaning "once per student per day" the moment
-- one does, and a plain-date DELETE or WHERE silently stops matching the row.
-- Both failure modes are silent, which is the worst kind.
--
-- A CHECK turns that from a comment someone has to remember into something the
-- database refuses. MariaDB has enforced CHECK constraints since 10.2.1.
-- Wrapped in a guard so the migration still runs on a server that ignores them.
-- ---------------------------------------------------------------------------

SET @has_chk := (SELECT COUNT(*) FROM information_schema.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance'
      AND CONSTRAINT_NAME = 'chk_attendance_date_midnight');
SET @sql := IF(@has_chk = 0,
    'ALTER TABLE attendance ADD CONSTRAINT chk_attendance_date_midnight CHECK (TIME(attendance_date) = ''00:00:00'')',
    'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
