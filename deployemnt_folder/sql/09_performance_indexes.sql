-- ---------------------------------------------------------------------------
-- Performance indexes on the original base tables
-- Date: 2026-07-03
--
-- The base tables (users, students, teachers, classes, class_sessions,
-- student_classes, student_branches, teacher_branches, attendance,
-- student_class_payments, payment_transactions, audit_logs) predate this
-- project's migrations/ folder and its ensure_*_table() indexing discipline —
-- every newer table (packages, levels, credit_ledger, class_session_
-- cancellations/replacements, payment_proofs, fee_catalog, ...) already has
-- indexes on its FK-style and filter columns; these never got the same
-- treatment. Columns below were chosen from actual WHERE/JOIN/ORDER BY usage
-- across the codebase (grepped, not guessed) — e.g. students.user_id and
-- teachers.user_id are looked up on nearly every request to resolve the
-- logged-in user's profile; attendance and student_class_payments are the
-- two tables that grow without bound and are queried by student_id/date
-- range/status on every dashboard load; audit_logs is append-only and always
-- sorted by created_at DESC.
--
-- Idempotent: every ADD INDEX is guarded by an information_schema.STATISTICS
-- check (safe to re-run; matches the @has_x / PREPARE / EXECUTE idiom already
-- used in 2026-06-19_credits_engine.sql). No columns are added or changed —
-- indexes only, so this carries no data-loss risk and needs no rollback data
-- backup. Run any time; does not require app downtime (InnoDB builds
-- secondary indexes online without locking reads/writes, though a very large
-- existing attendance/audit_logs table may take a few seconds to minutes).
-- ---------------------------------------------------------------------------

-- users -----------------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_role');
SET @sql := IF(@idx = 0, 'ALTER TABLE users ADD INDEX idx_users_role (role)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE users ADD INDEX idx_users_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- students ----------------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_user');
SET @sql := IF(@idx = 0, 'ALTER TABLE students ADD INDEX idx_students_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND INDEX_NAME = 'idx_students_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE students ADD INDEX idx_students_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- teachers ------------------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_user');
SET @sql := IF(@idx = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_user (user_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teachers' AND INDEX_NAME = 'idx_teachers_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE teachers ADD INDEX idx_teachers_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- classes ---------------------------------------------------------------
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

-- classes.is_online is added at runtime by ensure_online_class_columns(); only
-- index it if that column has already been created on this database.
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'is_online');
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'idx_classes_is_online');
SET @sql := IF(@col > 0 AND @idx = 0, 'ALTER TABLE classes ADD INDEX idx_classes_is_online (is_online)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- class_sessions ------------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_class');
SET @sql := IF(@idx = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_sessions' AND INDEX_NAME = 'idx_cs_status');
SET @sql := IF(@idx = 0, 'ALTER TABLE class_sessions ADD INDEX idx_cs_status (status)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_classes (current roster) ------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_classes' AND INDEX_NAME = 'idx_sc_class');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_classes ADD INDEX idx_sc_class (class_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_branches ------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_branches' AND INDEX_NAME = 'idx_sb_branch');
SET @sql := IF(@idx = 0, 'ALTER TABLE student_branches ADD INDEX idx_sb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- teacher_branches ------------------------------------------------------
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_teacher');
SET @sql := IF(@idx = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_teacher (teacher_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'teacher_branches' AND INDEX_NAME = 'idx_tb_branch');
SET @sql := IF(@idx = 0, 'ALTER TABLE teacher_branches ADD INDEX idx_tb_branch (branch_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- attendance (unbounded growth — one row per student per class per day) -----
-- Existing UNIQUE uq_attendance(class_id, student_id, attendance_date) already
-- serves WHERE class_id=... alone; these two cover the patterns it doesn't:
-- the register/cancel/replacement flows filter by class_session_id + a date
-- range, and student dashboards filter by student_id alone.
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_session_date');
SET @sql := IF(@idx = 0, 'ALTER TABLE attendance ADD INDEX idx_att_session_date (class_session_id, attendance_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attendance' AND INDEX_NAME = 'idx_att_student');
SET @sql := IF(@idx = 0, 'ALTER TABLE attendance ADD INDEX idx_att_student (student_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- student_class_payments (unbounded growth — one row per student per period) -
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

-- payment_transactions ----------------------------------------------------
-- Every billing detail page: WHERE student_class_payment_id = ? ORDER BY
-- payment_date DESC — one composite index satisfies both the filter and sort.
SET @idx := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_transactions' AND INDEX_NAME = 'idx_pt_payment_date');
SET @sql := IF(@idx = 0, 'ALTER TABLE payment_transactions ADD INDEX idx_pt_payment_date (student_class_payment_id, payment_date)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- audit_logs (append-only, unbounded growth, always sorted by created_at) ---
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
