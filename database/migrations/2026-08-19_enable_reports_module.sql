-- ---------------------------------------------------------------------------
-- Release the Reports module to ADMIN accounts
-- Date: 2026-08-19
--
-- Nothing in the code blocked admins: every page under modules/admin/reports/
-- already accepts ROLE_ADMIN, and default_role_permission() grants ADMIN full
-- rights on every module except module_backup — role_permissions already had
-- ADMIN / module_reports / can_view = 1.
--
-- The single blocker was the release flag. module_reports shipped disabled, and
-- require_feature() / require_permission() are both bypassed by SUPER_ADMIN but
-- not by ADMIN, so a super admin could open the Report Centre while every admin
-- was redirected away and the sidebar link was hidden for them.
--
-- Enabling the flag also restores the sidebar entry, which is rendered behind
-- can('view', 'module_reports') in includes/sidebar.php.
--
-- Scope of this change: ADMIN and SUPER_ADMIN only. TEACHER, STUDENT and PARENT
-- all have can_view = 0 on module_reports, so they stay blocked with the flag on
-- (verified: they still receive a redirect).
--
-- Equivalent to ticking Release Control → Reports. Use whichever suits the
-- deploy — this file exists so production can be updated without anyone opening
-- the UI. Idempotent: safe to run more than once.
-- ---------------------------------------------------------------------------

-- Create the row if this deployment predates it, then make sure it is on.
INSERT IGNORE INTO feature_flags (flag_key, label, description, category, is_enabled)
VALUES ('module_reports', 'Reports', 'Report Centre — billing, deposits, attendance and student intake.', 'Modules', 1);

UPDATE feature_flags
SET is_enabled = 1
WHERE flag_key = 'module_reports';
