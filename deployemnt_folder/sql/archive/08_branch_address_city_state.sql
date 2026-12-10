-- ---------------------------------------------------------------------------
-- Branch address: City & State
-- Date: 2026-06-30
--
-- Adds two nullable columns to `branches`:
--   city   -- city / town
--   state  -- state / province
-- Country already exists on `branches`; only city and state are new. Mirrors
-- ensure_branch_address_columns() in includes/functions.php (same names, types
-- and column order: city AFTER address4, state AFTER city).
--
-- Surfaced in: Add Branch / Edit Branch forms.
--
-- NOTE: run once. MySQL does not support ADD COLUMN IF NOT EXISTS; if this has
-- already been applied (e.g. auto-created at runtime by the ensure_* helper),
-- skip the ALTER.
-- ---------------------------------------------------------------------------

ALTER TABLE branches
    ADD COLUMN city  VARCHAR(100) NULL AFTER address4,
    ADD COLUMN state VARCHAR(100) NULL AFTER city;
