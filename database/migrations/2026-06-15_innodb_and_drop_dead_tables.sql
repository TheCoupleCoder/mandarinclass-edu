-- ============================================================================
-- Migration: convert core tables to InnoDB + drop dead online-slot tables
-- Date:     2026-06-15
-- DB:       mandari1_portal
--
-- Why:
--   * The app wraps multi-table writes in transactions (create user, delete
--     class/student, take attendance), but the original core tables were MyISAM
--     so those transactions never rolled back. Converting to InnoDB makes the
--     existing BEGIN/COMMIT/ROLLBACK code actually atomic.
--   * online_slots / online_bookings are an abandoned first-generation online
--     booking model — referenced in ZERO PHP files. The live feature uses
--     classes.is_online = 1 + student_classes instead.
--
-- Safe to re-run: engine ALTERs are idempotent; drops use IF EXISTS.
-- Tables carry NO foreign-key constraints, so engine conversion is low-risk.
-- Back up the database before running on production.
-- ============================================================================

-- 1) Drop dead tables (abandoned online-slot model).
DROP TABLE IF EXISTS `online_bookings`;
DROP TABLE IF EXISTS `online_slots`;

-- 2) Convert the MyISAM core tables to InnoDB.
ALTER TABLE `attendance`             ENGINE=InnoDB;
ALTER TABLE `audit_logs`             ENGINE=InnoDB;
ALTER TABLE `branches`               ENGINE=InnoDB;
ALTER TABLE `classes`                ENGINE=InnoDB;
ALTER TABLE `class_sessions`         ENGINE=InnoDB;
ALTER TABLE `payment_transactions`   ENGINE=InnoDB;
ALTER TABLE `students`               ENGINE=InnoDB;
ALTER TABLE `student_branches`       ENGINE=InnoDB;
ALTER TABLE `student_classes`        ENGINE=InnoDB;
ALTER TABLE `student_class_payments` ENGINE=InnoDB;
ALTER TABLE `teachers`               ENGINE=InnoDB;
ALTER TABLE `teacher_branches`       ENGINE=InnoDB;

-- 3) Verify (expect all InnoDB, and the two dead tables gone):
-- SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
-- WHERE TABLE_SCHEMA = DATABASE() ORDER BY ENGINE, TABLE_NAME;
