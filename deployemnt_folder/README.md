# Deployment Folder

This folder holds everything needed to deploy that **git cannot carry on its own** —
mainly database migrations that must be run against the production MySQL database.
Application source code (PHP, CSS, JS) deploys normally via git pull.

> Each release adds a dated section below. Run the SQL in the listed order, once,
> against the production database. All scripts are **idempotent** (safe to re-run).

---

## How to deploy (every release)

1. **Back up** the database (Super Admin → Backup, or phpMyAdmin → Export).
2. **Upload the code** (git pull). Never upload `config/app.php`,
   `config/database.php` or `config/mail.php`: they hold the server's own
   settings and differ from your laptop's.
3. **Run `sql/deploy_database.sql`** in phpMyAdmin → Import (or
   `mysql -u <user> -p <database> < sql/deploy_database.sql`). It is the **only**
   database file: it brings the database up to date from any earlier release,
   checks before every change, never overwrites what staff have set up (feature
   switches, prices, fees, permissions, branch codes), and is safe to run twice.
   The old one-per-release files in `sql/archive/` are kept for reference only.
4. **Sign in as the Owner** and open a few pages (Today, Students, Payments).
5. **Re-baseline the File Integrity Monitor** (Super Admin → Website security).

---

## Test on staging first (every release)

Staging runs the same code on the same domain with its **own database**.

**One-time setup on staging:** in staging's own `config/app.php`, add the line
below. Never add it on the live portal.
```php
define('APP_ENV', 'staging');
```
That makes staging show an orange "STAGING" bar, never send email (each one
shows as "Skipped" under Settings → Email), and gives the Owner
**Settings → Load production copy**.

**Optional, one-time: copy straight from the live database.** On the staging
server only, copy `config/staging.sample.php` to `config/staging.php` and fill in:
- `from`: the live database (host, name, user, password). It is only read. Best
  with a MySQL user that can only read it (cPanel → MySQL Databases: a new user
  added to the live database with just SELECT and SHOW VIEW).
- `to`: the staging database. Leave its `dbName` empty to use staging's own
  database (the one in `config/database.php`), which is what you normally want.

`config/staging.php` holds the live password: never put it in git or on the live
portal. The Load production copy page shows both databases and whether each one
connects; it refuses if From and To are the same database.

**Each release:**
1. Staging: upload the new code, then Settings → **Load production copy**, and either
   - **Copy live data to staging** (needs `config/staging.php`), type `REPLACE`; or
   - on the live portal download Settings → **Backup** (`.sql`), then upload that file
     on staging and type `REPLACE`. The whole file is checked first, so a cut-off
     download changes nothing.

   Staging's data is replaced; the live portal is never written to.
2. Staging: run `sql/deploy_database.sql`, sign in with your **live** password and
   test the pages the release changes.
3. When it all works, do the steps above on the live portal.

If the file is too big to upload, raise `upload_max_filesize` and `post_max_size`
for the staging site in cPanel → MultiPHP INI Editor, or upload it as `.sql.gz`.
Uploaded receipts, photos and videos are not in the database, so they may show
as missing on staging. Delete the backup file from your computer afterwards; it
holds real students' details.

---

## 2026-12 — Co-teaching, feedback, new roles & permissions

### What this release adds
- **Co-teaching:** several teachers per class date (Settings → Teaching rules sets
  the maximum, default 5) and a per-branch "check teachers' location" switch.
- **Feedback** form in the menu (saved and emailed).
- **New roles & permissions** tables. They arrive **switched off**: every area
  keeps following the old permission table, so nobody's access changes. The
  Roles & permissions screens stay hidden until you turn on
  *Roles & permissions (new)* in Feature switches.

### Deploy steps
1. Back up, then upload the code (steps 1–2 above).
2. Run **one** file, `sql/deploy_database.sql` (see "How to deploy" above):
   ```
   mysql -u <user> -p <database> < sql/deploy_database.sql
   ```
   (Optional: the app does the same on its first page load. Running it
   first is just more predictable.)
3. Sign in as the Owner. On that first sign-in the app fills in the built-in roles
   and gives every account its main role, copied from its current role.
4. Check: Students, Today and Payments open as before. A teacher can still check
   in. Then re-baseline the File Integrity Monitor.

Tested on the production backup of 2026-12-07 (11_release) and of 2026-12-10
(`deploy_database.sql`): the file runs twice without errors, every account gets
its role with 0 differences, and every page opens for each role exactly as
before. On the 2026-12-10 backup, `deploy_database.sql` leaves exactly the same
tables and data as the old `11_release` file did.

### Don't run yet
`database/migrations/2026-12-08_access_phase5_drop_users_role.sql` removes the
old `users.role` column. Run it only later, after the new roles have been
switched on and checked on production, and after a backup.

### Rollback
Upload the previous code. The old code ignores the new roles tables, feedback
table and `location_check`, and `users.role` is still kept up to date.

One thing must be put back: the old code expects **one teacher per class
date**. With the new key it would add a second teacher instead of replacing
the first. Put the old key back, which only works if no class date has two
teachers yet:
```sql
-- Any class dates with more than one teacher? Must return no rows.
SELECT class_session_id, session_date, COUNT(*) FROM class_session_teacher_assignments
GROUP BY class_session_id, session_date HAVING COUNT(*) > 1;

ALTER TABLE class_session_teacher_assignments
    ADD UNIQUE KEY uniq_session_teacher_date (class_session_id, session_date),
    DROP INDEX uniq_session_date_teacher;
```

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/deploy_database.sql` | Everything below plus all earlier releases, in one file | Yes |
| `sql/archive/11_release_2026_12.sql` | (reference) Feedback table, co-teaching key, `branches.location_check`, `app_settings`, the six roles tables, the switched-off feature switch | Recommended (the app also does it itself) |

---

## 2026-06-19 — Packages, Levels & Credits (Phase 1: package setup)

### What this release adds
- New admin module **Packages** (`modules/admin/packages/`) to set up course
  packages by **branch → programme → level → package**, where each package's class
  count is the number of **credits** a student receives when they pay.
- **Packages are branch-scoped** (`packages.branch_id`): each branch (e.g. PJ,
  Kajang) sets its own offered packages and prices for the shared programmes/levels.
- Three new tables: `programmes`, `levels`, `packages`.
- A new feature flag `module_packages` (enabled by default) and its entry in the
  role-permission matrix (ADMIN gets full CRUD; SUPER_ADMIN always).

> **Branch upgrade note:** if you ran an earlier copy of `01_*.sql` (before packages
> were branch-scoped), re-running it is safe — it adds `branch_id`, swaps the unique
> key to `(branch_id, level_id, class_count)`, and backfills existing packages to the
> first active branch. The runtime `ensure_packages_schema()` performs the same fix.

### Deploy steps
1. **Pull the source code** (git) to production as usual.
2. **Run the schema migration** against the production database:
   ```
   mysql -u <user> -p <database> < sql/archive/01_packages_levels_credits.sql
   ```
   > Not strictly required — the app self-creates these tables on first load via
   > `ensure_packages_schema()` — but running it explicitly is the clean, auditable
   > path and also registers the `module_packages` feature flag immediately.
3. **(Optional) Seed the 2026 catalogue** from the marketing-kit PDF
   (Great Wall Chinese + Odonata, 18 packages). The PDF prices cover "PJ & Kajang",
   so the seed applies the catalogue to **every active branch** (cross join); prune
   or re-price per branch afterwards in the UI. Skip if the client will enter
   packages manually:
   ```
   mysql -u <user> -p <database> < sql/archive/02_packages_seed_pdf_optional.sql
   ```
   > Requires at least one ACTIVE branch to exist, otherwise it seeds no packages.
4. **Verify**: log in as admin → the **Packages** item appears in the sidebar →
   open it and confirm the catalogue (if seeded) shows the correct monthly prices.

### Rollback
The change is additive. To fully reverse:
```sql
DROP TABLE IF EXISTS packages;
DROP TABLE IF EXISTS levels;
DROP TABLE IF EXISTS programmes;
DELETE FROM feature_flags WHERE flag_key = 'module_packages';
DELETE FROM role_permissions WHERE module_key = 'module_packages';
```
Then revert the source code commit. No existing tables are modified, so no data loss
risk to current billing/attendance.

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/01_packages_levels_credits.sql` | Creates the 3 tables + registers feature flag | Yes (or rely on runtime auto-create) |
| `sql/archive/02_packages_seed_pdf_optional.sql` | Loads the PDF catalogue (programmes/levels/18 packages) | Optional |

### Not in this phase (planned next)
- **Phase 4** — attendance deducts 1 credit per session; one-time fee catalog
  (registration / materials / deposit / HSK) + new-student first-invoice builder.

Confirmed business rules driving the later phases: credits **carry forward** (never
expire), attendance at zero credits is **allowed and goes negative**, and the package
model is a **full replacement** of flat per-class fees.

---

## 2026-06-19 — Package Billing (Phase 3)

### What this release adds
- `student_class_payments` can now carry **package invoices**: new nullable columns
  `package_id`, `subscription_id`, `branch_id`, `level_id`, and **`class_id` is now
  NULLable** (package invoices are not tied to a class). Legacy per-class billing is
  untouched and keeps working.
- New admin page **Bill Packages** (`billing/generate-packages.php`): pick a student,
  a package, and a month → creates a `student_subscriptions` row + an UNPAID invoice
  at `packages.monthly_price`.
- **Recording a package invoice as PAID auto-grants the package's credits** (a
  `credit_ledger` PURCHASE keyed to the payment, so it can't double-grant).
- Billing list / view / edit / record-payment are now package-aware (a "Billed Item"
  shows the class **or** the package/level).

### Deploy steps
1. Pull source (git).
2. Run the migration (after `03_*.sql`):
   ```
   mysql -u <user> -p <database> < sql/archive/04_package_billing.sql
   ```
   > Or rely on runtime `ensure_package_billing_columns()` (runs on the billing pages).
3. Verify: Billing → **Bill Packages** → create an invoice → **Record** full payment →
   confirm the student's credit balance increases on the Student Credits page.

### Rollback
Additive. To reverse (only if no package invoices exist yet):
```sql
ALTER TABLE student_class_payments
    DROP COLUMN package_id, DROP COLUMN subscription_id,
    DROP COLUMN branch_id,  DROP COLUMN level_id;
-- class_id can be left NULLable harmlessly; re-tighten only if all rows have a class_id.
```

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/04_package_billing.sql` | Adds package columns to `student_class_payments`, makes `class_id` nullable | Yes (or rely on runtime auto-create) |

### Follow-ups — now resolved (Phase 4 pass)
All billing pages are package-aware: `transactions.php`, `proofs.php`,
`proof-review.php` (now also grants credits on approval of a fully-paid package
invoice), `delete-transaction.php` (claws back auto-granted credits if a paid
package invoice reverts), and the **student portal** payment history & detail.

---

## 2026-06-19 — Attendance Credits, Fee Catalogue & First Invoice (Phase 4)

### What this release adds
- **Attendance deducts credits.** Classes can be mapped to a level (new selector in
  class create/edit, using `classes.level_id`). Marking a student **PRESENT/LATE**
  burns 1 credit for `(student, branch, level)`; changing the status returns it.
  Keyed to the attendance row so it is idempotent and handles makeups correctly
  (you only spend a credit for sessions actually attended). Classes with no level
  are unaffected.
- **One-time fee catalogue** (`fee_catalog`): registration, materials, deposit,
  HSK/HSKK exam fees. Managed at **Packages → One-time Fees** (`packages/fees.php`).
- **New Student Invoice** (`billing/first-invoice.php`): builds the marketing-kit
  first payment — 1st-month package + selected one-time fees — as separate invoice
  lines. One-time fees use a new `student_class_payments.item_label` column.

### Deploy steps
1. Pull source (git).
2. Run the migration (after `04_*.sql`):
   ```
   mysql -u <user> -p <database> < sql/archive/05_fee_catalog.sql
   ```
   > `classes.level_id` was already added by `03_credits_engine.sql`. Runtime
   > `ensure_fee_catalog_schema()` / `ensure_package_billing_columns()` also self-heal.
   > The migration seeds the PDF's known one-time fees (materials 124/70, HSK tiers);
   > Registration and Deposit seed at RM0.00 for the admin to set.
3. Verify: map a class to a level → take attendance (mark Present) → the student's
   credit balance drops by 1. Then Billing → **New Student Invoice** → build a first
   payment and confirm the lines + grand total.

### Rollback
Additive:
```sql
DROP TABLE IF EXISTS fee_catalog;
ALTER TABLE student_class_payments DROP COLUMN item_label;
-- classes.level_id belongs to Phase 2; leave it unless rolling that back too.
```

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/05_fee_catalog.sql` | Creates `fee_catalog`, adds `item_label`, seeds PDF fees | Yes (or rely on runtime auto-create) |

---

## 2026-06-21 — Email Notifications (Zoho SMTP)

### What this release adds
- A dependency-free SMTP mailer (`includes/mailer.php`) + `send_email()` helper — no
  Composer/PHPMailer needed.
- An `email_log` table (auto-created) recording every send (SENT/FAILED/SKIPPED).
- **Super Admin → Email Test** (`modules/admin/email-test.php`) to verify SMTP and
  view the log.
- First notification wired: **payment received** (sent to the student when a package
  invoice is recorded as fully PAID; mentions credits if granted).
- A **release-control flag**: Feature Flags → **Email Notifications** (category
  *Notifications*), **seeded OFF by default** — automated email is opt-in. `send_email()`
  treats the flag as off unless explicitly enabled, so nothing sends until a super
  admin turns it on (and SMTP is configured). The Email Test tool bypasses it (always
  available to Super Admin for diagnosis).

### ⚠️ Required manual step on production (git can't carry it)
`config/mail.php` is **gitignored** — create it on the server from the template:
```
cp config/mail.sample.php config/mail.php
```
Then edit `config/mail.php`:
- `password` → a **Zoho App Password** (mailbox `noreply@mandarinclass.my`).
- `enabled` → `true`.

Mail goes through **Zoho** (the domain's MX/SPF/DKIM are already on Zoho — do **not**
send via the cPanel server, or it fails SPF/DMARC). Host `smtp.zoho.com:465` (SSL).
While `enabled` is false or the file is missing, `send_email()` safely no-ops.

### Verify
Super Admin → **Email Test** → send to yourself → confirm delivery and a `SENT` row.
Then record a package payment in full → the student gets a "Payment received" email.

### Notes
- Sending is synchronous (adds ~1–3s to the payment save). Fine at low volume; queue
  later if needed.
- No SQL migration needed — `email_log` self-creates. No rollback beyond removing
  `config/mail.php` and reverting the source.

---

## 2026-06-19 — Credits Engine (Phase 2)

### What this release adds
- **`credit_ledger`** — append-only +/- movements. A student's balance for a
  `(branch, level)` is `SUM(delta)`. Credits **carry forward** and may go **negative**.
- **`student_subscriptions`** — which package a student is on for a given month
  (`YYYY-MM`); one package per level per month. Drives Phase 3 billing.
- **`classes.level_id`** — new nullable column mapping a class to the level whose
  credits its attendance will consume (used in Phase 4).
- Admin screens (under the existing `module_packages` flag): **Student Credits**
  (`credits.php`) → per-student page (`credit-student.php`) showing balances + full
  ledger history, with **Grant a Package** and **Manual Adjustment** actions.

### Deploy steps
1. Pull source (git) as usual.
2. Run the migration (after `01_*.sql`):
   ```
   mysql -u <user> -p <database> < sql/archive/03_credits_engine.sql
   ```
   > Or rely on runtime `ensure_credits_schema()`, which creates the same tables and
   > adds `classes.level_id` on first load of any Packages/Credits page.
3. Verify: admin → sidebar **Student Credits** → open a student → grant a package →
   confirm the balance increases and a ledger row appears.

### Rollback
Additive only:
```sql
DROP TABLE IF EXISTS credit_ledger;
DROP TABLE IF EXISTS student_subscriptions;
ALTER TABLE classes DROP COLUMN level_id;   -- only if it was added by this release
```
`classes.level_id` is nullable and unused until Phase 4, so dropping it is safe.

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/03_credits_engine.sql` | Creates `credit_ledger`, `student_subscriptions`, adds `classes.level_id` | Yes (or rely on runtime auto-create) |

---

## 2026-07-03 — Performance Indexes on Base Tables

### What this release adds
No new tables or columns — **indexes only**, on the original base tables that
predate this project's migrations/ folder (`users`, `students`, `teachers`,
`classes`, `class_sessions`, `student_classes`, `student_branches`,
`teacher_branches`, `attendance`, `student_class_payments`,
`payment_transactions`, `audit_logs`). Every newer table already got proper
indexes when it was created; these never had. Columns were chosen from actual
`WHERE`/`JOIN`/`ORDER BY` usage across the app, not guessed — the two biggest
wins are `attendance` (filtered by `class_session_id` + date range on every
register view, and by `student_id` on every student dashboard) and
`student_class_payments` (filtered by `student_id` + `payment_status` on every
payment history page) — both tables grow without bound and were doing full
table scans. `audit_logs` (append-only, always sorted by `created_at DESC`)
gets the same treatment.

27 indexes across 11 tables — full list and reasoning in the migration file's
header comment.

### Deploy steps
1. Pull the source code (git) as usual — no PHP/CSS/JS changed by this release,
   this step is just to stay current.
2. Run the migration:
   ```
   mysql -u <user> -p <database> < sql/archive/09_performance_indexes.sql
   ```
   No runtime PHP equivalent — unlike a missing column, a missing index only
   makes a query slower, never wrong, so there's nothing to self-heal at
   request time. The SQL file must be run manually (once).
3. **Verify**: `SHOW INDEX FROM attendance;` and `SHOW INDEX FROM student_class_payments;`
   should each list the new `idx_*` names. Load the Audit Logs page and a
   student's Payment History — both should feel the same or faster, never
   slower; nothing changes visibly since this is a backend-only change.

### Rollback
Purely additive (no data changed, no column added) — if ever needed, drop the
named indexes, e.g.:
```sql
ALTER TABLE attendance DROP INDEX idx_att_session_date, DROP INDEX idx_att_student;
ALTER TABLE student_class_payments DROP INDEX idx_scp_student_status, DROP INDEX idx_scp_class, DROP INDEX idx_scp_due;
-- (see the migration file for the remaining idx_* names per table)
```

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/09_performance_indexes.sql` | Adds 27 indexes across 11 base tables | Recommended (safe to skip — app works identically, just slower on large tables) |

---

## 2026-07-17 — Refundable Deposit Tracker

### What this release adds
- **`student_deposits`** — tracks a deposit's lifecycle: HELD → RETURNED. A
  deposit is charged as an ordinary `ONE_TIME` `student_class_payments` line
  (via a `DEPOSIT`-category `fee_catalog` fee); once that line is fully paid,
  it's recorded here as held.
- **`student_class_payments.fee_catalog_id`** — new nullable column linking a
  one-time fee invoice line back to the `fee_catalog` row that created it, so
  a deposit charge can be told apart from any other one-time fee by category
  instead of matching on the free-text label.
- Two entry points now create a tracked deposit: **Record Package Sale**
  (`billing/sell-package.php`) has a new "Also charge a refundable deposit"
  option that pays instantly, and the existing "Deposit (refundable)" fee on
  **New Student Invoice** (`billing/first-invoice.php`) is tracked once it's
  paid in full — whether via **Record Payment** or a **proof approval**.
- New admin page **Return Deposit** (`billing/return-deposit.php`): lists
  every currently-held deposit and records the return (amount, method, note).
  Linked from Billing's new "Deposits Held" stat card / button.
- The student's **Profile** (self-view, admin view, or read-only teacher view)
  shows a "Deposit" card listing every deposit charged and its status, with a
  direct "Return" link for admins.

### Deploy steps
1. Pull source (git).
2. Run the migration:
   ```
   mysql -u <user> -p <database> < sql/archive/10_student_deposits.sql
   ```
   > Or rely on runtime `ensure_deposits_schema()` / `ensure_package_billing_columns()`,
   > which create the same table/column on first load of any billing page.
3. Verify: **Billing → Record Package Sale** → sell a package with the deposit
   checkbox ticked → the student's **Profile** shows the deposit as Held →
   **Billing → Return Deposit** → return it → status flips to Returned.

### Rollback
Additive. To reverse (only if no deposits have been charged yet):
```sql
DROP TABLE IF EXISTS student_deposits;
ALTER TABLE student_class_payments DROP COLUMN fee_catalog_id;
```

### Files
| File | Purpose | Required? |
|------|---------|-----------|
| `sql/archive/10_student_deposits.sql` | Creates `student_deposits`, adds `student_class_payments.fee_catalog_id` | Yes (or rely on runtime auto-create) |
