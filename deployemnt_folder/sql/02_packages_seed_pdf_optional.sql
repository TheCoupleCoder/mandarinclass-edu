-- ---------------------------------------------------------------------------
-- Seed: 2026 Marketing Kit packages (Great Wall Chinese + Odonata)
-- Date: 2026-06-19
--
-- Loads the programmes, levels, and 18 packages exactly as printed in
-- reference/PJ & Kajang_Marketing_Kit 2026.pdf. Optional — run only if you want
-- the client's catalogue pre-populated; admins can otherwise build it in the UI.
--
-- Idempotent: keyed on programme name, (programme,level) name, and
-- (level, class_count), so re-running inserts nothing new. Safe to re-run.
-- Run AFTER 2026-06-19_packages_levels_credits.sql.
-- ---------------------------------------------------------------------------

INSERT IGNORE INTO programmes (name, audience, materials_fee) VALUES
  ('Great Wall Chinese', 'ADULTS',   124.00),
  ('Odonata',            'CHILDREN',  70.00);

-- Levels -------------------------------------------------------------------
INSERT IGNORE INTO levels (programme_id, name, sort_order)
SELECT p.id, x.name, x.sort_order
FROM programmes p
JOIN (
    SELECT 'Level 1'   AS name, 1 AS sort_order
    UNION ALL SELECT 'Level 2-3', 2
    UNION ALL SELECT 'Level 4-6', 3
) x
WHERE p.name = 'Great Wall Chinese';

INSERT IGNORE INTO levels (programme_id, name, sort_order)
SELECT p.id, x.name, x.sort_order
FROM programmes p
JOIN (
    SELECT '100 - 200 words'           AS name, 1 AS sort_order
    UNION ALL SELECT '300 - 400 words',           2
    UNION ALL SELECT '500 - 800 words & above',   3
) x
WHERE p.name = 'Odonata';

-- Packages -----------------------------------------------------------------
-- monthly_price is computed; requires_deposit = 0 for the 10-class package.
-- The PDF prices cover "PJ & Kajang", so the catalogue is applied to EVERY active
-- branch (cross join below). Branches can then be priced apart in the UI. If you
-- only want specific branches seeded, add a WHERE on br.branch_name / br.branch_code.
INSERT IGNORE INTO packages (branch_id, level_id, label, class_count, price_per_class, monthly_price, requires_deposit)
SELECT br.id,
       l.id,
       CONCAT(d.class_count, ' classes / month'),
       d.class_count,
       d.price_per_class,
       d.class_count * d.price_per_class,
       d.requires_deposit
FROM (
    -- Great Wall Chinese (Adults)
    SELECT 'Great Wall Chinese' AS prog, 'Level 1'   AS lvl,  4 AS class_count, 45.00 AS price_per_class, 1 AS requires_deposit
    UNION ALL SELECT 'Great Wall Chinese', 'Level 1',    8, 40.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 1',   10, 40.00, 0
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3',  4, 50.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3',  8, 45.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 2-3', 10, 45.00, 0
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6',  4, 55.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6',  8, 50.00, 1
    UNION ALL SELECT 'Great Wall Chinese', 'Level 4-6', 10, 50.00, 0
    -- Odonata (Children)
    UNION ALL SELECT 'Odonata', '100 - 200 words',          4, 45.00, 1
    UNION ALL SELECT 'Odonata', '100 - 200 words',          8, 40.00, 1
    UNION ALL SELECT 'Odonata', '100 - 200 words',         10, 40.00, 0
    UNION ALL SELECT 'Odonata', '300 - 400 words',          4, 50.00, 1
    UNION ALL SELECT 'Odonata', '300 - 400 words',          8, 45.00, 1
    UNION ALL SELECT 'Odonata', '300 - 400 words',         10, 45.00, 0
    UNION ALL SELECT 'Odonata', '500 - 800 words & above',  4, 55.00, 1
    UNION ALL SELECT 'Odonata', '500 - 800 words & above',  8, 50.00, 1
    UNION ALL SELECT 'Odonata', '500 - 800 words & above', 10, 50.00, 0
) d
JOIN programmes p  ON p.name = d.prog
JOIN levels     l  ON l.programme_id = p.id AND l.name = d.lvl
JOIN branches   br ON br.status = 'ACTIVE';
