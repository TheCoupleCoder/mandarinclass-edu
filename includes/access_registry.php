<?php
/**
 * Page registry: every page and endpoint, and what the new permission model
 * needs to open it. One source of truth for the page check (phase 3), the
 * role editor's "Pages this role can open" preview (phase 2) and the per-role
 * page test. A page missing from this list is DENIED.
 *
 * 'any' = the page opens if ANY one requirement is met:
 *   'open'           signed-in pages with no page-level check (own logic inside)
 *   'portal:office'  holds any office / teacher / student role
 *   'area:level'     area at that level or higher (view < edit < full)
 *   '@action'        that sensitive tick (with enough area level for it)
 *
 * 'old_deny_to' (shadow mode only): extra redirect targets that mean "turned
 *   away" for this page's OLD check, besides index.php / dashboard / login.
 *
 * Feature switches are NOT listed here: pages keep checking them first.
 * Record-level rules (branch of this student, a teacher's own class date)
 * stay in the page.
 */

$p = fn(string $label, string ...$any) => ['label' => $label, 'any' => $any];

return [
    // ---------- Web root ----------
    'index.php'  => $p('Home (sends you to your dashboard)', 'open'),
    'login.php'  => $p('Sign in', 'open'),
    'logout.php' => $p('Sign out', 'open'),

    // ---------- Public website (feature switches only) ----------
    'modules/public/schedule.php'      => $p('Public timetable', 'open'),
    'modules/public/teachers.php'      => $p('Public teacher list', 'open'),
    'modules/public/teacher.php'       => $p('Public teacher profile', 'open'),
    'modules/public/enroll.php'        => $p('Online registration', 'open'),
    'modules/public/enrol-payment.php' => $p('Online registration payment', 'open'),
    'modules/public/teach-with-us.php' => $p('Teach with us form', 'open'),

    // ---------- My account (everyone) ----------
    'modules/account/profile.php'         => $p('My profile', 'open'),
    'modules/account/change-password.php' => $p('Change password', 'open'),
    'modules/account/upload-avatar.php'   => $p('Upload my photo', 'open'),
    'modules/account/feedback.php'        => $p('Send feedback', 'open'),
    'modules/account/receipt.php'         => $p('Download a receipt', 'open'),
    'modules/account/switch-portal.php'   => $p('Switch portal (people with several roles)', 'open'),
    // Today this page turns non-teachers away by sending them to their profile.
    'modules/account/edit-profile.php'    => $p('Edit my public teacher profile', 'my_teaching:view') + ['old_deny_to' => ['modules/account/profile.php']],
    'modules/account/feedback-file.php'   => $p('Open a feedback attachment', 'portal:office'),

    // ---------- Dashboards & menus ----------
    'modules/admin/dashboard.php'      => $p('Office dashboard', 'portal:office'),
    'modules/admin/more.php'           => $p('More menu (mobile)', 'portal:office'),
    'modules/admin/settings/index.php' => $p('Settings menu', 'portal:office'),
    'modules/teacher/dashboard.php'    => $p('Teacher dashboard', 'my_teaching:view'),
    'modules/student/dashboard.php'    => $p('Student dashboard', 'my_learning:view'),

    // ---------- 1. Students ----------
    'modules/admin/students/index.php'          => $p('Student list', 'students:view', '@my_teaching.students'),
    'modules/admin/students/view.php'           => $p('Student record', 'students:view'),
    'modules/admin/students/new.php'            => $p('Add a student', 'students:edit'),
    'modules/admin/students/classes.php'        => $p("Change a student's classes", 'students:edit'),
    'modules/admin/students/toggle-status.php'  => $p('Activate / deactivate a student', 'students:edit'),
    'modules/admin/students/delete-confirm.php' => $p('Delete a student (confirm)', 'students:full'),
    'modules/admin/students/delete.php'         => $p('Delete a student', 'students:full'),
    'modules/admin/students/edit.php'           => $p('Old link to the user editor', 'open'),

    // ---------- 2. Registrations ----------
    'modules/admin/enrolments/index.php' => $p('Registrations queue', 'registrations:view'),
    'modules/admin/enrolments/view.php'  => $p('Registration detail (approve inside)', 'registrations:view'),

    // ---------- 3. Teachers ----------
    'modules/admin/teachers/index.php'         => $p('Teacher list', 'teachers:view'),
    'modules/admin/teachers/clock-history.php' => $p('Check-in history & locations', '@teachers.clock_history'),
    'modules/admin/teachers/hours-export.php'  => $p('Export teacher hours', '@teachers.hours_export'),
    'modules/admin/teachers/toggle-status.php' => $p('Activate / deactivate a teacher', 'teachers:edit'),
    'modules/admin/teachers/delete.php'        => $p('Delete a teacher', 'teachers:full'),
    'modules/admin/teachers/edit.php'          => $p('Old link to the user editor', 'open'),

    // ---------- 4. Teacher hiring ----------
    'modules/admin/teachers/applications.php' => $p('Job applications', 'hiring:view'),
    'modules/admin/teachers/application.php'  => $p('Job application (approve inside)', 'hiring:view'),

    // ---------- 5. User accounts ----------
    'modules/admin/users/index.php'          => $p('All user accounts', 'users:view'),
    'modules/admin/users/view.php'           => $p('One user account', 'users:view'),
    'modules/admin/users/create.php'         => $p('Create a login', 'users:edit'),
    'modules/admin/users/edit.php'           => $p('Edit a login', 'users:edit'),
    'modules/admin/users/toggle-status.php'  => $p('Lock / unlock a login', 'users:edit'),
    'modules/admin/users/reset-password.php' => $p("Reset someone's password", '@users.reset_password'),
    'modules/admin/users/delete.php'         => $p('Delete a login', 'users:full'),
    'modules/admin/users/roles.php'          => $p("Add or remove someone's extra role", 'users:edit'),
    'modules/admin/impersonate.php'          => $p('Log in as another user', '@users.impersonate'),
    'modules/admin/roles/index.php'          => $p('Roles & permissions', '@users.manage_roles'),
    'modules/admin/roles/edit.php'           => $p('Edit a role', '@users.manage_roles'),

    // ---------- 6. Classes ----------
    'modules/admin/classes/index.php'         => $p('All classes', 'classes:view'),
    'modules/admin/classes/students.php'      => $p('Students in a class', 'classes:view'),
    'modules/admin/classes/create.php'        => $p('Set up a class', 'classes:edit', 'my_teaching:edit'),
    'modules/admin/classes/edit.php'          => $p('Edit a class', 'classes:edit'),
    'modules/admin/classes/toggle-status.php' => $p('Pause / resume a class', 'classes:edit'),
    'modules/admin/classes/close.php'         => $p('Close a class', 'classes:edit'),
    'modules/admin/classes/delete.php'        => $p('Delete a class', 'classes:full'),
    'modules/admin/online-classes/index.php'  => $p('All online classes', 'classes:view'),
    'modules/admin/online-classes/view.php'   => $p('One online class', 'classes:view'),
    'modules/admin/online-classes/cancel.php' => $p('Deactivate an online class', 'classes:edit'),

    // ---------- 7. Attendance (office and teachers) ----------
    'modules/admin/attendance/index.php'           => $p('Classes on a day', 'attendance:view', 'my_teaching:view'),
    'modules/admin/attendance/view.php'            => $p('One class date', 'attendance:view', 'my_teaching:view'),
    'modules/admin/attendance/take.php'            => $p('Old link to a class date', 'open'),
    'modules/admin/attendance/report.php'          => $p('Empty file (unused)', 'open'),
    'modules/admin/attendance/cell-save.php'       => $p('Mark a student', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/detail-save.php'     => $p('Times and remark for a student', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/book-student.php'    => $p('Add a walk-in to a class date', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/search-students.php' => $p('Find a student to add', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/cancel-booking.php'  => $p('Remove a student from a class date', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/set-teacher.php'     => $p('Add a teacher to a class date', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/release-teacher.php' => $p('Remove a teacher from a class date', 'attendance:edit', 'my_teaching:edit'),
    'modules/admin/attendance/cancel-session.php'  => $p('Mark class not held', '@attendance.not_held', 'my_teaching:edit'),
    'modules/admin/attendance/replacement.php'     => $p('Schedule a replacement class', '@attendance.not_held', 'my_teaching:edit'),
    'modules/admin/attendance/promote-level.php'   => $p('Promote a student to the next level', '@attendance.promote', 'my_teaching:edit'),
    'modules/admin/attendance/delete.php'          => $p('Clear attendance', 'attendance:full'),
    'modules/teacher/clock.php'                    => $p('Check in / out and times', 'my_teaching:edit', 'attendance:edit'),

    // ---------- 8. Billing ----------
    'modules/admin/billing/index.php'              => $p('All bills', 'billing:view'),
    'modules/admin/billing/view.php'               => $p('One bill', 'billing:view'),
    'modules/admin/billing/transactions.php'       => $p('Payments received', 'billing:view'),
    'modules/admin/billing/official-receipt.php'   => $p('Official receipt', 'billing:view'),
    'modules/admin/billing/proofs.php'             => $p('Payment proofs', 'billing:view'),
    'modules/admin/billing/proof-review.php'       => $p('Review a payment proof', 'billing:view'),
    'modules/admin/billing/sell-package.php'       => $p('Take payment / sell a package', 'billing:edit'),
    'modules/admin/billing/first-invoice.php'      => $p('First bill for a student', 'billing:edit'),
    'modules/admin/billing/generate.php'           => $p('Create monthly bills', 'billing:edit'),
    'modules/admin/billing/generate-packages.php'  => $p('Create package bills', 'billing:edit'),
    'modules/admin/billing/record-payment.php'     => $p('Record a payment', 'billing:edit'),
    'modules/admin/billing/return-deposit.php'     => $p('Refund a deposit', '@billing.refund_deposit'),
    'modules/admin/billing/edit.php'               => $p('Edit a bill', '@billing.edit_bill'),
    'modules/admin/billing/waive.php'              => $p('Waive a bill', '@billing.waive'),
    'modules/admin/billing/delete.php'             => $p('Delete a bill', '@billing.delete'),
    'modules/admin/billing/delete-transaction.php' => $p('Delete a payment', '@billing.delete'),

    // ---------- 9. Prices & credits ----------
    'modules/admin/packages/index.php'          => $p('Packages & prices', 'prices:view'),
    'modules/admin/packages/programmes.php'     => $p('Programmes', 'prices:view'),
    'modules/admin/packages/levels.php'         => $p('Levels', 'prices:view'),
    'modules/admin/packages/fees.php'           => $p('One-time fees', 'prices:view'),
    'modules/admin/packages/credits.php'        => $p('Student credit balances', 'prices:view'),
    'modules/admin/packages/create.php'         => $p('Add a package', 'prices:edit'),
    'modules/admin/packages/edit.php'           => $p('Edit a package', 'prices:edit'),
    'modules/admin/packages/toggle-status.php'  => $p('Turn a package on / off', 'prices:edit'),
    'modules/admin/packages/delete.php'         => $p('Delete a package', 'prices:full'),
    'modules/admin/packages/credit-student.php' => $p("Adjust a student's credits", '@prices.adjust_credits'),
    'modules/admin/settings/registration.php'   => $p('Online registration fee', 'prices:edit'),

    // ---------- 10. Reports ----------
    'modules/admin/reports/index.php'              => $p('Reports menu', 'reports:view'),
    'modules/admin/reports/attendance-report.php'  => $p('Attendance report', 'reports:view'),
    'modules/admin/reports/student-report.php'     => $p('Student report', 'reports:view'),
    'modules/admin/reports/transaction-report.php' => $p('Money received report', '@reports.money'),
    'modules/admin/reports/deposit-report.php'     => $p('Deposits held report', '@reports.money'),
    'modules/admin/reports/teacher-hours.php'      => $p('Teacher hours (pay) report', '@reports.pay'),

    // ---------- 11. Centre setup ----------
    'modules/admin/branches/index.php'         => $p('Branches', 'setup:view'),
    'modules/admin/branches/create.php'        => $p('Add a branch', 'setup:edit'),
    'modules/admin/branches/edit.php'          => $p('Edit a branch', 'setup:edit'),
    'modules/admin/branches/toggle-status.php' => $p('Open / close a branch', 'setup:edit'),
    'modules/admin/branches/delete.php'        => $p('Delete a branch', 'setup:full'),
    'modules/admin/settings/teaching.php'      => $p('Teaching rules', 'setup:edit'),

    // ---------- 12. Activity log ----------
    'modules/admin/audit/index.php' => $p('Activity log', 'audit:view'),

    // ---------- 13. System ----------
    'modules/admin/features/index.php' => $p('Feature switches', '@system.switches'),
    'modules/admin/backup/index.php'   => $p('Backup', '@system.backup'),
    'modules/admin/staging/index.php'  => $p('Load production copy', '@system.backup'),
    'modules/admin/email-test.php'     => $p('Email setup & test', '@system.email'),
    'modules/admin/security/index.php' => $p('Website security', '@system.security'),
    'modules/admin/time-travel.php'    => $p('Time travel', '@system.time_travel'),

    // ---------- 14. My teaching ----------
    'modules/teacher/hours.php'                 => $p('My hours', 'my_teaching:view'),
    'modules/teacher/classes/index.php'         => $p('My classes', 'my_teaching:view'),
    'modules/teacher/classes/view.php'          => $p('One of my classes', 'my_teaching:view'),
    'modules/teacher/classes/edit.php'          => $p('Old link (my classes)', 'my_teaching:view'),
    'modules/teacher/classes/online-form.php'   => $p('Create / edit my online class', 'my_teaching:edit'),
    'modules/teacher/classes/close.php'         => $p('Close my online class', 'my_teaching:edit'),
    'modules/teacher/classes/delete.php'        => $p('Delete my online class', 'my_teaching:full'),
    'modules/teacher/availability/index.php'    => $p('Old link to my online classes', 'open'),
    'modules/teacher/availability/students.php' => $p('Students in my online slot', 'my_teaching:view'),
    'modules/teacher/availability/cancel.php'   => $p('Cancel my online slot', 'my_teaching:edit'),

    // ---------- 15. My learning ----------
    'modules/student/classes/index.php'         => $p('My classes', 'my_learning:view'),
    'modules/student/classes/view.php'          => $p('One of my classes', 'my_learning:view'),
    'modules/student/classes/book.php'          => $p('Book a class date', 'my_learning:edit'),
    'modules/student/classes/book-session.php'  => $p('Book a class date (save)', 'my_learning:edit'),
    'modules/student/online-classes/index.php'  => $p('My online classes', 'my_learning:view'),
    'modules/student/online-classes/browse.php' => $p('Browse online classes', 'my_learning:edit'),
    'modules/student/online-classes/book.php'   => $p('Book an online class', 'my_learning:edit'),
    'modules/student/online-classes/cancel.php' => $p('Cancel an online booking', 'my_learning:edit'),
    'modules/student/payments/index.php'        => $p('My bills', 'my_learning:view'),
    'modules/student/payments/view.php'         => $p('One of my bills', 'my_learning:view'),
    'modules/student/payments/upload-proof.php' => $p('Upload a payment proof', 'my_learning:edit'),
];
