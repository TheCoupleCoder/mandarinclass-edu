-- ---------------------------------------------------------------------------
-- Role-based permissions table
-- Date written: 2026-07-04 (backfill — see note below)
--
-- Stores per-(role, module) view/create/edit/delete bits used to gate the
-- admin UI. Mirrors ensure_role_permissions_table() in includes/functions.php.
--
-- Backfill note: this table has existed in production since before this
-- repo's migrations/ folder tracked changes (it self-creates at runtime via
-- ensure_role_permissions_table(), called on every request). No migration
-- file for it existed until now; this one closes that gap. The true
-- introduction date in production is earlier and unknown — dating this file
-- 2026-07-04 records when the migration file itself was authored, not when
-- the feature shipped.
--
-- Seed data intentionally NOT included here: the default role/module rows
-- are computed from permission_roles() / permission_modules() /
-- default_role_permission() in PHP and INSERT IGNORE'd by the app the first
-- time any page loads. Running this migration only creates an empty table;
-- the app populates it on first use, same as it always has.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS role_permissions (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    role       VARCHAR(20)  NOT NULL,
    module_key VARCHAR(100) NOT NULL,
    can_view   TINYINT(1)   NOT NULL DEFAULT 0,
    can_create TINYINT(1)   NOT NULL DEFAULT 0,
    can_edit   TINYINT(1)   NOT NULL DEFAULT 0,
    can_delete TINYINT(1)   NOT NULL DEFAULT 0,
    updated_at TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_role_module (role, module_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
