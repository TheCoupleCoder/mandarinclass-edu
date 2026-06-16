-- ---------------------------------------------------------------------------
-- Release feature-flag state — controlled rollout
-- Date: 2026-06-16
--
-- Sets which modules are visible to ADMIN-role users (and which portals are
-- open for login) for the initial client release. SUPER_ADMIN bypasses these
-- flags entirely and always sees everything.
--
-- Released : Users, Teachers, Branches, Classes, Online Classes, Teacher Portal
-- Hidden   : Students, Attendance, Billing, Reports, Audit Logs, Student Portal
-- Backup   : super-admin-only tool; flag is moot for ADMIN, left enabled.
--
-- Idempotent: creates the table if missing, inserts any absent flags, and
-- forces is_enabled to the release state without disturbing existing labels.
-- Safe to re-run.
-- ---------------------------------------------------------------------------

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
  -- ── RELEASED ──────────────────────────────────────────────
  ('module_users',          'User Management',    'Create, edit and manage system user accounts.',                                'Admin Modules',  1),
  ('module_teachers',       'Teacher Management', 'View and manage teacher records.',                                             'Admin Modules',  1),
  ('module_branches',       'Branch Management',  'Create and manage school branches.',                                           'Admin Modules',  1),
  ('module_classes',        'Class Management',   'Create and manage classes and weekly sessions.',                               'Admin Modules',  1),
  ('module_online_classes', 'Online Classes',     'Teachers publish weekly availability; students book a recurring online slot.', 'Online Classes', 1),
  ('portal_teacher',        'Teacher Portal',     'Allow teachers to log in and access their dashboard.',                         'Portals',        1),
  -- ── HIDDEN ────────────────────────────────────────────────
  ('module_students',       'Student Management', 'View and manage student records.',                                             'Admin Modules',  0),
  ('module_attendance',     'Attendance',         'Take and review attendance for class sessions.',                               'Admin Modules',  0),
  ('module_billing',        'Billing',            'Generate invoices, record payments, and waive fees.',                          'Admin Modules',  0),
  ('module_reports',        'Reports',            'View attendance, billing, and student reports.',                               'Admin Modules',  0),
  ('module_audit',          'Audit Logs',         'View system activity and login audit trail.',                                  'Admin Modules',  0),
  ('portal_student',        'Student Portal',     'Allow students to log in and access their dashboard.',                         'Portals',        0),
  -- ── SUPER-ADMIN ONLY (flag moot for ADMIN; left enabled) ──
  ('module_backup',         'Database Backup',    'Download a full database backup.',                                             'Admin Modules',  1)
ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled);
