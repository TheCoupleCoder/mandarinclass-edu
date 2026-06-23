# Class & Enrollment Flow (with Packages & Credits)

The full operational lifecycle: from creating a class, through a student buying a
package and being enrolled, taking attendance, to the class ending and closing.
Pairs with [credit-system.md](credit-system.md), which explains credits in depth.

---

## 0. The one thing to understand first

There are **two separate things** that must both be true for a package student to
attend and spend credits:

1. **Credits** — the student bought a package → they have a credit balance for a
   `(branch, level)`. *(money/credits side)*
2. **Enrollment** — the student is on a class's **roster** (`student_classes`), and
   that class is **mapped to the same level**. *(scheduling/attendance side)*

These two are **decoupled** in the system. Buying a package does **not** auto-enrol a
student into a class, and enrolling into a class does **not** charge for a package.
The thing that links them is the **Level**:

```
   Package (Level 1, PJ)  ──grants──►  Credits (student, PJ, Level 1)
                                              ▲
                                              │ spent by attendance
                                              │
   Class (mapped to Level 1, PJ)  ──roster──► Student attends ──► −1 credit
```

So the admin does two jobs for a new student: **bill the package** *and* **enrol them
into a class at that level**.

---

## 1. Who can do what

| Role | Create/edit classes | Enrol students | Take attendance | Bill packages / credits |
|------|--------------------|----------------|-----------------|-------------------------|
| **Super Admin** | ✅ | ✅ | ✅ | ✅ |
| **Admin** | ✅ | ✅ | ✅ | ✅ |
| **Teacher** | ✅ *(their own classes)* | ❌ | ✅ *(their classes)* | ❌ |
| **Student** | ❌ | self-book online classes only | ❌ | ❌ (pays / uploads proof) |

> The **Level (for credits)** field is on **both** the admin class form
> (`modules/admin/classes/create.php` / `edit.php`) **and** the teacher's form
> (`modules/teacher/classes/create.php` / `edit.php`), so teachers can create
> package-ready classes directly.

---

## 2. Step 1 — Create the class

**Admin → Classes → + Add Class** (or Teacher → My Classes → create).

A class captures:

- **Class code & name**, **branch**, optional **teacher**.
- **Level (for credits)** — Pick the programme/level this class
  teaches. This is what makes the class "handle packages": attendance on it spends
  credits from that level's bucket. Leave blank for a class that doesn't use credits.
- **Type** — in-person or **online** (online adds a capacity/seat count).
- **Weekly sessions** — one or more day + start/end time rows (each session is the
  1.5h slot from the marketing kit). These generate the `class_sessions` you take
  attendance against.
- **Period** — start date and an optional end date (blank = ongoing).
- *(Legacy)* a flat **fee type / amount** still exists from the old per-class billing;
  with packages it is being retired and can be left at 0.

**To make a class "package-ready": set its Level.** If it was created by a teacher (no
level field), an admin opens **Edit Class** and chooses the level.

---

## 3. Step 2 — The student buys a package (credits)

Covered fully in [credit-system.md](credit-system.md). In short:

1. Admin sets up **Packages** (per branch, per level) under **Packages**.
2. Admin bills the student: **Billing → Bill Packages** (one package) or
   **Billing → New Student Invoice** (1st-month package + registration/materials/
   deposit as separate lines).
3. The student pays in full (admin records it, or approves their uploaded proof).
4. On full payment, the package's **credits are granted** to `(student, branch, level)`.

At this point the student **has credits** but is **not yet attending any class**.

---

## 4. Step 3 — Enrol the student into a class

This is a **separate, admin-driven** step. **Admin → Classes → Students** (the
"Students" link on a class row) → `modules/admin/classes/students.php`.

- Pick an active student → **Enroll Student**.
- The system inserts a `student_classes` roster row and **opens an enrollment period**
  (`student_enrollment_history`, stamped with today's date).
- It runs a **schedule-conflict check** — it refuses if the class's weekly sessions
  overlap another class the student is already in.
- **Remove** closes the enrollment period (stamps an end date) and drops them from the
  roster; history is preserved.

For the credits to be spendable, **enrol the student into a class whose Level matches
the package they bought** (same branch + level). Nothing enforces this match
automatically — it's the admin's responsibility.

### Online classes are the exception (self-enrolment)
For **online** classes, a student can self-book a seat via
**Student → Online Classes** (`modules/student/online-classes/book.php`), which adds
them to `student_classes` directly (up to the class capacity). In-person classes are
always admin-enrolled.

> **There is no "enrol after purchase" automation.** Purchase and enrolment are done
> independently; pair them on the same level.

---

## 5. Step 4 — Take attendance (and spend credits)

**Attendance → Take Attendance** (`modules/admin/attendance/take.php`), available to
admins and to the class's teacher.

1. Choose the class **session** and the **date** (the date snaps to the session's
   weekday for that week).
2. Each enrolled student starts **Unmarked**; mark them
   **Present / Absent / Late / MC / Holiday** (or "Mark all Present").
3. On save, attendance rows are written (one per marked student for that date).

### How credits are spent — the same attendance system, no separate one
There is **no separate "package attendance"** — package students use this exact
screen. When the class is **mapped to a level**:

- **Present or Late → −1 credit** for `(student, class.branch, class.level)`.
- Any other status (Absent / MC / Holiday / Unmarked) → **no deduction**.
- Change a student's status later and it **self-corrects**: Present→Absent **returns**
  the credit; back to Present **spends** it again.
- The deduction is tied to the attendance row, so re-saving never double-charges.

If the class has **no level**, attendance is still recorded normally — it just doesn't
touch credits.

### Missed classes & makeups
This is the whole point of credits: **a missed class costs nothing.**

- Mark the student **Absent** (or MC) for the original date → no credit spent.
- Schedule a **replacement / makeup** (from the "not held" / replacement tools on the
  attendance screen) and take attendance on the makeup date → that attendance spends
  **one** credit.
- Net result: one attended class = one credit, regardless of which date it happened.

If a whole session **didn't run** (cancelled / public holiday), mark the session
**not held** — attendance (and credit spend) is disabled for that date for everyone.

---

## 6. Step 5 — The class ends / closes

A class doesn't "complete" per student — completion is by the **class period**:

- **Ongoing**: blank end date; runs until closed.
- **Reaches its end date**: attendance can only be taken within the start–end window.
- **Close** (`close.php`): sets the class **INACTIVE** and stamps the **end date**.
  History (attendance, enrollment periods) is preserved. A closed class can be
  **re-activated** later (Activate / toggle-status).
- **Delete** (`delete.php`): a hard delete, **blocked** if the class has enrolled
  students, billing records, or attendance — so a class with history can't be wiped by
  accident; deactivate/close it instead.

### What happens to credits when a class ends?
**Nothing is lost.** Credits belong to `(student, branch, level)`, **not** to a
specific class. When a class closes, any remaining balance **carries forward** and can
be spent in another class at the same level (e.g. the next term's class), or refunded/
adjusted by an admin. A negative balance (attended more than paid) likewise persists
until topped up.

There is no automatic "graduate to next level" — moving a student to Level 2 means
billing a Level-2 package and enrolling them in a Level-2 class.

---

## 7. The full timeline at a glance

```
ADMIN/TEACHER                ADMIN                         ADMIN/TEACHER          ADMIN
─────────────                ─────                         ─────────────          ─────
Create class                 Bill package ─► student pays  Take attendance        Close class
  set Level ◄── (admin)         │                            (Present/Late)         status=INACTIVE
  add sessions                  ▼                              │                    end_date stamped
  set period               +credits granted                  ▼                     history kept
      │                         │                          −1 credit / attend      credits carry
      ▼                         │                             │                     forward
Enrol student ◄────────────────┘ (same level!)               │
  student_classes                                       missed? mark Absent
  open enrollment period                                schedule makeup ─► −1 on makeup day
```

---

## 8. Known gaps & FAQ

**Q. How does a teacher create a class that handles packages?**
On **My Classes → Create** (or Edit), pick a **Level (for credits)** — the same field
admins have. A class with a level set will spend credits on attendance. Leaving it
blank creates a normal class that doesn't touch credits.

**Q. Do students enrol themselves after buying a package?**
No (except self-booking **online** classes). For in-person classes the admin enrols
them via **Classes → Students**. Buying a package and enrolling are separate steps;
make sure both are on the **same branch + level**.

**Q. Is there a separate attendance system for package students?**
No — it's the same **Take Attendance** screen. The only difference is that a class
mapped to a level deducts a credit on Present/Late.

**Q. What marks a student as having "completed" a class?**
Nothing per-student — completion is implicit when the class reaches its end date / is
closed, or when the student is removed from the roster. Credits are independent and
carry forward.

**Q. A package student attended but no credit was deducted.**
The class almost certainly has **no Level** set. Edit the class → set **Level (for
credits)**. (Also check they were marked Present/Late, not Absent/MC.)

**Q. Can credits be spent across classes?**
Yes. Credits are per `(student, branch, level)`, so any class at that level/branch the
student is enrolled in will spend from the same balance.
