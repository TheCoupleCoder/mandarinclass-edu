-- ---------------------------------------------------------------------------
-- User avatars table
-- Date written: 2026-07-04 (backfill — see note below)
--
-- One profile-picture filename per user. Mirrors ensure_avatar_table() in
-- includes/functions.php.
--
-- Backfill note: this table has existed in production since before this
-- repo's migrations/ folder tracked changes (it self-creates at runtime via
-- ensure_avatar_table(), called wherever avatars are read/written). No
-- migration file for it existed until now; this one closes that gap. The
-- true introduction date in production is earlier and unknown — dating this
-- file 2026-07-04 records when the migration file itself was authored, not
-- when the feature shipped.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, safe to re-run.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS user_avatars (
    user_id    INT PRIMARY KEY,
    filename   VARCHAR(255) NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
