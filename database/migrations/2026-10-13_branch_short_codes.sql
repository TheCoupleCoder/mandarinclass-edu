-- ---------------------------------------------------------------------------
-- Branch short form at the start of every student code
-- Date: 2026-10-13
--
-- branches.short_code holds the branch short form (MLW, KJG, PJ, PCH, KK, ECO,
-- ONL). New student codes are <short form><number>, e.g. MLW001, numbered per
-- branch, so admins and teachers can tell a student's branch from the code.
--
-- Running this file is optional: ensure_branch_short_codes() in
-- includes/functions.php adds the column on page load. The first time it does,
-- it also fills these short forms and RE-CODES EXISTING STUDENTS (by the branch
-- they were added to first, in the order they were added). Students with no
-- branch keep their code. That re-code is done in PHP, not in this file.
--
-- If you run this file by hand, the column will already exist and the PHP
-- re-code will NOT run — re-code students yourself in that case.
-- ---------------------------------------------------------------------------

ALTER TABLE branches ADD COLUMN short_code VARCHAR(10) NULL DEFAULT NULL AFTER branch_code;

UPDATE branches SET short_code = 'MLW' WHERE branch_name LIKE '%Taman Melawati%';
UPDATE branches SET short_code = 'KJG' WHERE branch_name LIKE '%Kajang%';
UPDATE branches SET short_code = 'PJ'  WHERE branch_name LIKE '%Petaling Jaya%';
UPDATE branches SET short_code = 'PCH' WHERE branch_name LIKE '%Puchong%';
UPDATE branches SET short_code = 'KK'  WHERE branch_name LIKE '%Kota Kinabalu%';
UPDATE branches SET short_code = 'ECO' WHERE branch_name LIKE '%Eco Botanic%';
UPDATE branches SET short_code = 'ONL' WHERE branch_name LIKE '%ONLINE%';
