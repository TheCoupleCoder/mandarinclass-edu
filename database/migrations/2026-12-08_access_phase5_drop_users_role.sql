-- ---------------------------------------------------------------------------
-- Permission redesign, phase 5 CLEAN-UP: remove users.role
-- Date: 2026-12-08   Design: _brain/06 - Dev/Permission Redesign.md
--
-- DO NOT run this with the deploy. Run it BY HAND, later, only when:
--   1. the phase 5 code has been live on production for a while,
--   2. the check below returns 0 rows (every account has a main role and it
--      matches users.role),
--   3. you have a fresh backup (Settings -> Backup).
-- After this the code can no longer be rolled back to a version before phase 5
-- without restoring users.role from the backup.
-- ---------------------------------------------------------------------------

-- CHECK FIRST — must return no rows:
SELECT u.id, u.username, u.role, r.legacy_role AS main_role
FROM users u
LEFT JOIN user_roles ur ON ur.user_id = u.id AND ur.is_home = 1
LEFT JOIN roles r ON r.id = ur.role_id
WHERE r.legacy_role IS NULL
   OR r.legacy_role COLLATE utf8mb4_general_ci <> CONVERT(u.role USING utf8mb4) COLLATE utf8mb4_general_ci;

-- THEN:
ALTER TABLE users DROP COLUMN role;
