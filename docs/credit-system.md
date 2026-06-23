# Credit System — How It Works

A practical guide to the package/credit billing model for mandarinclass-edu.
Audience: admins (how to operate it) and developers (how it's wired).

> For the full operational lifecycle — creating a class, enrolling students, taking
> attendance, and closing a class — see
> [class-and-enrollment-flow.md](class-and-enrollment-flow.md).

---

## 1. The idea in one paragraph

Students don't pay per class — they buy a **package** that grants a number of
**credits** for a level. Each class they **attend** spends one credit. Because a
credit is spent only on attendance (not on the calendar), missing a class costs
nothing: the credit stays in the student's balance and is spent later when they
attend a makeup. A balance is simply *credits bought − classes attended*.

> Example from the 2026 marketing kit: a **Level 1, 4-classes/month** package costs
> `RM45 × 4 = RM180` and grants **4 credits**. Attend 3 classes that month → 1 credit
> carries into next month.

---

## 2. Core concepts

| Concept | What it is |
|---------|-----------|
| **Programme** | A course family, e.g. *Great Wall Chinese* (Adults) or *Odonata* (Children). Global. |
| **Level** | A stage within a programme, e.g. *Level 1*, *100–200 words*. Global (shared across branches). |
| **Package** | A sellable monthly plan **for one branch**: a level × a class count, priced `price_per_class × class_count`. The class count **is** the credits granted. |
| **Credit** | The unit of attendance. Bought via a package, spent by attending. Tracked per **(student, branch, level)**. |
| **Subscription** | A record that a student is on a given package for a given month (`YYYY-MM`). |
| **One-time fee** | Registration, materials, deposit, HSK/HSKK exam — charged once, not monthly. |

### The three rules that define credit behaviour (client-confirmed)

1. **Credits carry forward.** They never expire. Balance is a running total.
2. **Balance may go negative.** A student can attend with no credits left and simply
   ends up owing (no blocking at the door).
3. **Per (student, branch, level).** Credits bought at PJ for Level 1 are separate
   from Kajang or from Level 2.

---

## 3. The balance, precisely

```
balance(student, branch, level) = SUM(credit_ledger.delta)   -- for that student+branch+level
```

The `credit_ledger` is **append-only**. Every movement is one row with a signed
`delta` and a `reason`:

| reason | delta | when |
|--------|-------|------|
| `PURCHASE` | `+class_count` | a package invoice is paid in full |
| `ATTENDANCE` | `-1` | a student is marked Present/Late for a class mapped to that level |
| `ADJUSTMENT` | `±N` | an admin corrects a balance by hand |
| `REFUND` | `−N` | an admin removes credits (e.g. a refund) |

There is **no `EXPIRY`** reason — credits don't expire by design.

---

## 4. The lifecycle (end to end)

```
  SET UP (once)                    PER STUDENT, PER MONTH
  ───────────                      ──────────────────────
  Programme                         ┌─ Bill a package ─────────────┐
    └─ Level                        │  creates: subscription       │
        └─ Package (per branch)     │           UNPAID invoice     │
            class_count = credits   │           (= monthly_price)  │
                                    └──────────────┬───────────────┘
  Map a Class → Level                              │
  (so attendance knows the bucket)        record full payment
                                                   │
                                         ┌─────────▼───────────┐
                                         │ +class_count credits│  PURCHASE
                                         │ land in the ledger  │
                                         └─────────┬───────────┘
                                                   │
                                        student attends a class
                                                   │
                                         ┌─────────▼───────────┐
                                         │  −1 credit          │  ATTENDANCE
                                         └─────────────────────┘
```

### 4.1 Buying credits (payment → grant)

A package invoice is an `student_class_payments` row with a `package_id` and
`class_id = NULL`. When it becomes **PAID** (via *Record Payment* **or** by approving
a payment proof), the system grants the package's `class_count` as a `PURCHASE`.

The grant is **idempotent**: it's tagged `source_type='payment', source_id=<invoice id>`,
and the code checks for an existing grant before adding one — so re-recording or
double-approving can't double-grant.

### 4.2 Spending credits (attendance)

When attendance is saved, each student marked **PRESENT** or **LATE** gets a `−1`
`ATTENDANCE` row for the class's `(branch, level)`. This only happens when the class
has been **mapped to a level**. The deduction is tagged
`source_type='attendance', source_id=<attendance row id>`, so:

- Re-saving the same attendance doesn't deduct twice.
- Changing a student from Present → Absent **returns** the credit (the deduction row
  is removed).
- A **makeup** class is normal attendance, so it spends one credit on the day it's
  attended — meaning a missed-then-made-up class costs exactly one credit total.

### 4.3 Reversals

If an admin deletes the payment transaction that paid a package invoice and it drops
below PAID, the auto-granted credits are **clawed back** (the `PURCHASE` row is
removed) so the student doesn't keep unpaid credits.

---

## 5. Admin how-to

### Set up the catalogue
**Packages** in the sidebar → *Manage Programmes* → *Manage Levels* → add **Packages**
per branch. Optionally **One-time Fees** for registration/materials/deposit/HSK.

### Map classes to levels
Edit a class → **Level (for credits)**. Without a level, attendance won't touch
credits for that class.

### Bill a student
- **Billing → Bill Packages**: one package for one student for a month.
- **Billing → New Student Invoice**: the marketing-kit first payment — 1st-month
  package **plus** chosen one-time fees, as separate invoice lines with a grand total.

### See & adjust a student's credits
**Packages → Student Credits** → pick a student. You'll see balances per branch/level
and the full ledger history, with two actions:
- **Grant a Package** — manually grant a package's credits (what payment does
  automatically).
- **Manual Adjustment** — add or remove credits with a reason and note.

---

## 6. Worked example

> Aisha joins PJ and takes **Great Wall Chinese, Level 1, 8 classes/month**
> (`RM40 × 8 = RM320`, 8 credits).

1. Admin: **New Student Invoice** → package = *8 classes/month (Level 1, PJ)* +
   *Registration* + *Materials – Great Wall Chinese (RM124)*. Three invoice lines.
2. Aisha pays the RM320 package line in full → **+8** Level-1 (PJ) credits. Balance **8**.
3. She attends 6 classes that month → **−6**. Balance **2**.
4. She's sick for 2 classes (marked Absent or MC) → no deduction.
5. Next month she attends those 2 as makeups → **−2**. Balance **0**.

She paid for 8, attended 8, balance nets to 0 — absences never cost her.

---

## 7. Data model (developer reference)

| Table | Key columns | Notes |
|-------|-------------|-------|
| `programmes` | `name, audience, materials_fee` | global |
| `levels` | `programme_id, name, sort_order` | global |
| `packages` | `branch_id, level_id, class_count, price_per_class, monthly_price, requires_deposit` | per branch; unique `(branch_id, level_id, class_count)` |
| `credit_ledger` | `student_id, branch_id, level_id, delta, reason, package_id, source_type, source_id, note` | append-only; balance = `SUM(delta)` |
| `student_subscriptions` | `student_id, package_id, branch_id, level_id, period` | unique `(student_id, level_id, period)` |
| `classes.level_id` | nullable | maps a class to its credit bucket |
| `student_class_payments` | `+ package_id, subscription_id, branch_id, level_id, item_label`; `class_id` nullable | one table for class, package, and one-time invoices |
| `fee_catalog` | `name, category, amount, refundable` | one-time fees |

### Helper functions (`includes/functions.php`)

| Function | Purpose |
|----------|---------|
| `ensure_credits_schema($pdo)` | creates `credit_ledger`, `student_subscriptions`, `classes.level_id` |
| `credit_record($pdo, $student, $branch, $level, $delta, $reason, $opts)` | append one ledger movement |
| `credit_grant_from_package($pdo, $student, $packageId, $opts)` | grant a package's `class_count` as a `PURCHASE` |
| `credit_balance($pdo, $student, $branch, $level)` | the running balance |
| `credit_balances_for_student($pdo, $student)` | all balances with branch/level/programme names |
| `ensure_fee_catalog_schema($pdo)` / `fee_category_options()` | one-time fee catalogue |
| `billing_item_label($row)` | "what was billed": class **or** package/level **or** one-time label |

### Where it's wired
- Grant on payment: `modules/admin/billing/record-payment.php`, `proof-review.php`
- Clawback: `modules/admin/billing/delete-transaction.php`
- Spend on attendance: `modules/admin/attendance/take.php`
- Manual: `modules/admin/packages/credit-student.php`
- Invoices: `modules/admin/billing/generate-packages.php`, `first-invoice.php`

---

## 8. FAQ / edge cases

**A class isn't deducting credits.** It probably has no **Level** set — open the class
in edit and map it to a level.

**A student's balance is negative.** That's allowed — they attended more than they
paid for. Bill another package (or a manual adjustment) to top up.

**Two branches, same level, different price?** Yes — packages are per branch, so PJ
and Kajang can price Level 1 differently. Credits are tracked per branch too.

**Does a partial payment grant credits?** No — credits are granted only when the
package invoice is **paid in full**.

**Do credits ever expire?** No. They carry forward until spent.

**Can I move credits between students or cash them out?** No — they're non-transferable
(matching the marketing-kit policy). Use a manual adjustment for genuine corrections.
