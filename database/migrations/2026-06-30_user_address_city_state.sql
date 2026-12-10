-- ---------------------------------------------------------------------------
-- User address: City & State
-- Date: 2026-06-30
--
-- Adds two nullable columns to `users`:
--   city   -- city / town
--   state  -- state / province
-- Country already exists on `users`; only city and state are new. Mirrors
-- ensure_user_address_columns() in includes/functions.php (same names, types
-- and column order: city AFTER address4, state AFTER city).
--
-- Surfaced in: Add User, Edit User, Edit Profile (entry) and the user profile /
-- View User pages (display).
--
-- Backfill note: this migration originally shipped only as
-- deployemnt_folder/sql/archive/07_user_address_city_state.sql and was never copied
-- into this tracked migrations/ folder. Content is unchanged from that file;
-- this just closes the gap so migrations/ and deployemnt_folder/sql/ agree.
--
-- Idempotent: guarded by an information_schema check, safe to re-run.
-- ---------------------------------------------------------------------------

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'city');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN city VARCHAR(100) NULL AFTER address4',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'state');
SET @sql := IF(@has_col = 0,
    'ALTER TABLE users ADD COLUMN state VARCHAR(100) NULL AFTER city',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
