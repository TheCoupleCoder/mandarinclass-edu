<?php
/**
 * Public enrolment — the admin review side: approve, reject, and the emails
 * that tell the family which of the two happened.
 *
 * Split from includes/enrolment.php on a clean line: that file is everything
 * the PUBLIC pages need and runs for anonymous visitors; this one only ever
 * runs behind a login, and is the only place that writes to users, students,
 * student_branches or student_classes. Nothing in modules/public/ includes it.
 *
 * THE REVIEW LOOP
 *   PENDING  --visitor uploads receipt-->  PAID
 *   PAID     --approve-->                  COMPLETED  (account created, enrolled)
 *   PAID     --reject-->                   REJECTED   (asked for better proof)
 *   REJECTED --visitor uploads again-->    AMEND
 *   AMEND    --approve/reject-->           COMPLETED / REJECTED
 */

require_once __DIR__ . '/enrolment.php';

/* =========================================================================
   Queue vocabulary
   ========================================================================= */

/** Statuses that sit in the admin review queue, most urgent first. */
function enrolment_review_statuses(): array
{
    // AMEND before PAID deliberately: an AMEND row is someone who already
    // waited for a review, was bounced, and resubmitted. They have been kept
    // waiting once already, so they go to the front of the queue.
    return ['AMEND', 'PAID'];
}

/** True when the submission is waiting for an admin decision. */
function enrolment_awaiting_review(string $status): bool
{
    return in_array($status, enrolment_review_statuses(), true);
}

/** How many registrations are waiting for a decision right now. */
function enrolment_review_queue_count(PDO $pdo): int
{
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM enrolment_submissions WHERE status IN ('AMEND','PAID')"
    )->fetchColumn();
}

/* =========================================================================
   Account identity
   ========================================================================= */

/**
 * Turns an IC / passport number into a login username.
 *
 * Strips everything that is not a letter or digit, so "010203-14-5678" becomes
 * "010203145678" — a Malaysian IC is written with dashes about half the time,
 * and a username that depended on which half would lock people out of their own
 * account. Uppercased so passport letters are stable.
 */
function enrolment_username_from_id_number(string $idNumber): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $idNumber));
}

/**
 * A readable one-time password for a newly created student account.
 *
 * The alphabet omits O/0 and I/l/1 on purpose: this password gets read off a
 * phone screen and typed by a parent, and "was that an oh or a zero" is the
 * commonest reason a first login fails.
 */
function enrolment_temp_password(int $length = 10): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $max      = strlen($alphabet) - 1;
    $out      = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }
    return $out;
}

/* =========================================================================
   Class picking (admin only — the read-only class lookups the public status
   page also needs live in enrolment.php)
   ========================================================================= */

/**
 * Active classes an admin can pick from, grouped for a <select>.
 * A branch admin is offered their own branch's classes only.
 */
function enrolment_selectable_classes(PDO $pdo): array
{
    $params = [];
    $stmt = $pdo->prepare("
        SELECT c.id, c.class_name, c.class_code, c.is_online, b.id AS branch_id, b.branch_name,
               (SELECT COUNT(*) FROM student_classes sc WHERE sc.class_id = c.id) AS enrolled_count,
               c.capacity
        FROM classes c
        INNER JOIN branches b ON c.branch_id = b.id
        WHERE c.status = 'ACTIVE' AND b.status = 'ACTIVE'
        " . branch_scope_sql('c.branch_id', $params) . "
        ORDER BY b.branch_name, c.class_name
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/* =========================================================================
   Billing — making the money the visitor already paid visible to reporting
   ========================================================================= */

/**
 * The fee_catalog row that defines the REGISTRATION category, or null.
 *
 * Only the CATEGORY matters here, not the catalog's amount: what gets booked is
 * what the visitor actually paid (frozen onto the submission at submit time),
 * and the catalog link exists so transaction-report.php can bucket it under
 * "Registration" instead of dropping it into the generic fee column.
 */
function enrolment_registration_fee_catalog(PDO $pdo): ?array
{
    $row = $pdo->query("
        SELECT id, name, amount FROM fee_catalog
        WHERE category = 'REGISTRATION' AND status = 'ACTIVE'
        ORDER BY id LIMIT 1
    ")->fetch();
    return $row ?: null;
}

/**
 * Books the registration fee into billing so the reports can see it.
 *
 * Called from INSIDE enrolment_approve()'s transaction, deliberately not after
 * it. An account that exists while the money that paid for it does not is the
 * kind of split only discovered at month-end, by which point nobody can say
 * whether the payment was missed or never made.
 *
 * Writes the pair the rest of the billing system expects:
 *   student_class_payments  the invoice line, created already PAID
 *   payment_transactions    the receipt, dated PAID_AT — the day the visitor
 *                           actually transferred, not the day an admin got
 *                           round to approving it. The backdating is the whole
 *                           point: a Friday payment approved on Monday belongs
 *                           in Friday's numbers.
 *
 * Returns the student_class_payments id, or null when there is nothing to book
 * (an approval against a registration with no recorded payment).
 */
function enrolment_record_registration_payment(PDO $pdo, array $sub, int $studentId, ?int &$receiptTxnId = null): ?int
{
    $amount = (float)($sub['amount_paid'] ?? 0);
    if ($amount <= 0) {
        return null;
    }

    // paid_at is already a precise moment, and payment_date is a DATETIME, so
    // the full timestamp is carried through rather than truncated to the day.
    // Falls back to the submission time only if paid_at is somehow unset; the
    // row is never booked on "now" merely because now is convenient.
    $paidAt = !empty($sub['paid_at'])
        ? date('Y-m-d H:i:s', strtotime((string)$sub['paid_at']))
        : date('Y-m-d H:i:s', strtotime((string)$sub['created_at']));
    // The billing PERIOD is a boundary, not a moment, so it stays at midnight.
    $paidDate = date('Y-m-d', strtotime($paidAt));

    $catalog = enrolment_registration_fee_catalog($pdo);

    $pdo->prepare("
        INSERT INTO student_class_payments (
            student_id, class_id, package_id, level_id, item_label, fee_catalog_id,
            billing_period_start, billing_period_end,
            fee_type, amount_due, amount_paid, payment_status, due_date, remarks
        ) VALUES (
            :student_id, NULL, NULL, NULL, :label, :fee_id,
            :start, :end,
            'ONE_TIME', :amount_due, :amount_paid, 'PAID', NULL, :remarks
        )
    ")->execute([
        'student_id'  => $studentId,
        // billing_item_label() falls back to item_label for one-time fees, so
        // this is the text that appears in every billing list.
        'label'       => 'Registration fee (' . $sub['reference_code'] . ')',
        'fee_id'      => $catalog['id'] ?? null,
        // A one-time fee has no real period; both ends are the payment date,
        // which is what sell-package.php does for its deposit line too.
        'start'       => $paidDate,
        'end'         => $paidDate,
        'amount_due'  => $amount,
        'amount_paid' => $amount,
        'remarks'     => 'Paid online through the public registration form.',
    ]);
    $paymentId = (int)$pdo->lastInsertId();

    $pdo->prepare("
        INSERT INTO payment_transactions (
            student_class_payment_id, payment_date, amount,
            payment_method, reference_no, remarks
        ) VALUES (
            :payment_id, :payment_date, :amount,
            'ONLINE_TRANSFER', :reference_no, :remarks
        )
    ")->execute([
        'payment_id'   => $paymentId,
        'payment_date' => $paidAt,
        'amount'       => $amount,
        // Whatever the payer typed on the payment page (a transaction id, or
        // the name the transfer came from), else the registration reference, so
        // the line is never anonymous in the transaction report.
        'reference_no' => mb_substr(trim((string)($sub['payer_note'] ?? '')) ?: (string)$sub['reference_code'], 0, 100),
        'remarks'      => 'DuitNow / online transfer against registration ' . $sub['reference_code']
            . '. The receipt image is attached to that registration.',
    ]);

    // Handed back through $receiptTxnId (by reference) rather than changing the
    // return type: the caller wants the billing id, and the receipt is a second,
    // optional concern that no existing caller should have to unpack.
    $receiptTxnId = (int)$pdo->lastInsertId();

    return $paymentId;
}

/* =========================================================================
   Approve / reject
   ========================================================================= */

/**
 * APPROVE: create the student's account, enrol them, and close the submission.
 *
 * Everything runs in ONE transaction. A half-approved registration — a users
 * row with no students row, or a student enrolled in nothing — is worse than a
 * failed approval the admin can simply retry, because nobody finds out until
 * the student turns up to a class the system has no record of. The core tables
 * have been InnoDB since the 2026-06-15 migration, so the rollback is real.
 * (users/create.php still carries a "these tables are MyISAM" comment; it
 * predates that migration and no longer applies.)
 *
 * $opts comes from the approval FORM, not from the submission, so the admin can
 * correct a mistyped IC or choose a class for someone who left it blank:
 *   id_number, username, email, class_id, branch_id, enrollment_date,
 *   admin_notes, reviewed_by
 *
 * Returns the created account, including the plaintext temporary password —
 * which exists only in this return value and the email, and is never stored.
 * Throws RuntimeException with a message safe to show the admin.
 */
function enrolment_approve(PDO $pdo, array $sub, array $opts): array
{
    $submissionId = (int)$sub['id'];

    // Re-checked here and not only in the page: two admins with the queue open
    // in two tabs is the normal case, not the exotic one, and the second click
    // must not create a second account for the same person.
    if (!enrolment_awaiting_review((string)$sub['status'])) {
        throw new RuntimeException('This registration is not awaiting review — it may have been actioned in another tab.');
    }

    $idNumber = trim((string)($opts['id_number'] ?? ''));
    if ($idNumber === '') {
        throw new RuntimeException('An IC / passport number is required to create the account. The visitor left it blank, so please enter it above.');
    }

    $username = trim((string)($opts['username'] ?? ''));
    if ($username === '') {
        $username = enrolment_username_from_id_number($idNumber);
    }
    if ($username === '') {
        throw new RuntimeException('That IC / passport number contains no letters or digits, so it cannot become a username.');
    }

    $email    = trim((string)($opts['email'] ?? '')) ?: trim((string)$sub['email']);
    $classId  = (int)($opts['class_id'] ?? 0);
    $branchId = (int)($opts['branch_id'] ?? 0);

    if ($branchId <= 0) {
        throw new RuntimeException('Please choose which branch this student belongs to.');
    }
    // The class, if any, must be active and at that branch (or online), the
    // same rule as adding a student by hand.
    if ($classId > 0) {
        $cl = $pdo->prepare("SELECT branch_id, COALESCE(is_online, 0) AS is_online, status FROM classes WHERE id = :id LIMIT 1");
        $cl->execute(['id' => $classId]);
        $c = $cl->fetch();
        if (!$c || $c['status'] !== 'ACTIVE' || ((int)$c['branch_id'] !== $branchId && (int)$c['is_online'] !== 1)) {
            throw new RuntimeException('That class is not at the chosen branch.');
        }
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('That email address is not valid, and it is where the login details are sent.');
    }

    // Checked BEFORE the insert rather than caught as a duplicate-key error:
    // the admin needs to know WHICH of the two collided, and a returning family
    // sharing one email address is a normal situation needing a human decision,
    // not a failed query.
    $dupe = $pdo->prepare("SELECT id, username, email, full_name FROM users WHERE username = :u OR email = :e LIMIT 1");
    $dupe->execute(['u' => $username, 'e' => $email]);
    if ($clash = $dupe->fetch()) {
        $which = strcasecmp((string)$clash['username'], $username) === 0
            ? 'username “' . $username . '”'
            : 'email “' . $email . '”';
        throw new RuntimeException(
            'An account using that ' . $which . ' already exists (' . $clash['full_name'] . '). '
            . 'Change the username or email above, or link this registration to that account by hand.'
        );
    }

    $tempPassword = enrolment_temp_password();

    // DDL before the transaction: an ALTER TABLE inside it would implicitly
    // commit the half-created account.
    ensure_student_learner_type_column($pdo);
    ensure_branch_short_codes($pdo);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO users (
                username, email, password_hash, full_name, " . (users_role_column_exists($pdo) ? "role, " : "") . "status,
                gender, date_of_birth, id_number, mobile_number,
                address1, address2, city, state, postcode, country
            ) VALUES (
                :username, :email, :password_hash, :full_name, " . (users_role_column_exists($pdo) ? "'STUDENT', " : "") . "'ACTIVE',
                :gender, :date_of_birth, :id_number, :mobile_number,
                :address1, :address2, :city, :state, :postcode, 'Malaysia'
            )
        ")->execute([
            'username'      => $username,
            'email'         => $email,
            'password_hash' => password_hash($tempPassword, PASSWORD_DEFAULT),
            'full_name'     => $sub['full_name'],
            'gender'        => $sub['gender'] ?: null,
            'date_of_birth' => $sub['date_of_birth'] ?: null,
            'id_number'     => $idNumber,
            'mobile_number' => $sub['mobile_number'] ?: null,
            'address1'      => $sub['address1'] ?: null,
            'address2'      => $sub['address2'] ?: null,
            'city'          => $sub['city'] ?: null,
            'state'         => $sub['state'] ?: null,
            'postcode'      => $sub['postcode'] ?: null,
        ]);
        $userId = (int)$pdo->lastInsertId();
        access_set_home_role($pdo, $userId, ROLE_STUDENT);

        // Student code starts with the branch short form, matching
        // users/create.php: Kajang -> KJG001. Same helper, so the entry points
        // cannot drift into producing differently shaped codes.
        $studentCode = generate_sequential_code(
            $pdo, 'students', 'student_code', student_code_prefix_for_branch_id($pdo, (int)$branchId)
        );

        // enrollment_date is a DATETIME moment now, so today's approval lands with
        // its real time and a backdated one keeps midnight.
        $enrollmentDate = datetime_from_date_input($opts['enrollment_date'] ?? null);

        // remarks is where a human looks first, so it carries the trail back to
        // the registration this student came from — plus anything the family
        // told us on the form, which would otherwise be lost to the admin.
        $remarks = 'Created from public registration ' . $sub['reference_code'] . '.';
        if (!empty($sub['notes'])) {
            $remarks .= "\n\nFrom the registration form:\n" . $sub['notes'];
        }

        // Learner type starts from what the form said ("myself" vs "my child");
        // it is the admin's category from here on and editable on the student.
        $pdo->prepare("
            INSERT INTO students (user_id, student_code, learner_type, enrollment_date, remarks, status)
            VALUES (:user_id, :student_code, :learner_type, :enrollment_date, :remarks, 'ACTIVE')
        ")->execute([
            'user_id'         => $userId,
            'student_code'    => $studentCode,
            'learner_type'    => ($sub['enrol_for'] ?? '') === 'CHILD' ? 'KID' : 'ADULT',
            'enrollment_date' => $enrollmentDate,
            'remarks'         => $remarks,
        ]);
        $studentId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO student_branches (student_id, branch_id) VALUES (:s, :b)")
            ->execute(['s' => $studentId, 'b' => $branchId]);

        if ($classId > 0) {
            $pdo->prepare("INSERT INTO student_classes (student_id, class_id) VALUES (:s, :c)")
                ->execute(['s' => $studentId, 'c' => $classId]);
            // Opens the enrolment period the attendance and credit engines read.
            // Without it the student is linked to the class but invisible to the
            // register, which looks exactly like a bug to whoever takes the roll.
            open_enrollment_period($pdo, $studentId, $classId, app_today('Y-m-d H:i:s'));
        }

        // The money the visitor already paid, booked into billing so that
        // reporting can see it. Same transaction as the account, on purpose.
        $receiptTxnId = null;
        $paymentId = enrolment_record_registration_payment($pdo, $sub, $studentId, $receiptTxnId);

        $pdo->prepare("
            UPDATE enrolment_submissions
            SET status = 'COMPLETED',
                created_user_id = :uid, created_student_id = :sid,
                created_payment_id = :pay, converted_at = NOW(),
                reviewed_by = :by, reviewed_at = NOW(),
                admin_notes = :notes, rejection_reason = NULL
            WHERE id = :id
        ")->execute([
            'uid'   => $userId,
            'sid'   => $studentId,
            'pay'   => $paymentId,
            'by'    => $opts['reviewed_by'] ?? null,
            'notes' => trim((string)($opts['admin_notes'] ?? '')) ?: null,
            'id'    => $submissionId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // The admin gets a plain message; the detail goes to the error log.
        error_log('Enrolment approval failed for ' . $sub['reference_code'] . ': ' . $e->getMessage());
        throw new RuntimeException(
            'Could not create the account — nothing was saved, so it is safe to try again. '
            . 'If it keeps failing, check whether that username or email is already in use.'
        );
    }

    return [
        'user_id'       => $userId,
        'student_id'    => $studentId,
        'username'      => $username,
        'email'         => $email,
        'student_code'  => $studentCode,
        'temp_password' => $tempPassword,
        'class_id'      => $classId,
        'payment_id'    => $paymentId,
        // For send_payment_receipt(), which the caller fires after the commit.
        'receipt_txn_id' => $receiptTxnId,
    ];
}

/**
 * REJECT: bounce the submission back to the visitor asking for better proof.
 *
 * Does not touch the uploaded files. The old receipt stays attached, because
 * "what did they send us the first time" is exactly the question that comes up
 * when the second attempt is wrong too.
 */
function enrolment_reject(PDO $pdo, array $sub, string $reason, array $opts = []): void
{
    if (!enrolment_awaiting_review((string)$sub['status'])) {
        throw new RuntimeException('This registration is not awaiting review — it may have been actioned in another tab.');
    }

    $reason = trim($reason);
    if ($reason === '') {
        throw new RuntimeException('Please say what is wrong with the proof. The visitor is shown this message, and cannot fix what they are not told.');
    }

    $pdo->prepare("
        UPDATE enrolment_submissions
        SET status = 'REJECTED',
            rejection_reason = :reason,
            rejection_count = rejection_count + 1,
            admin_notes = :notes,
            reviewed_by = :by, reviewed_at = NOW()
        WHERE id = :id
    ")->execute([
        'reason' => mb_substr($reason, 0, 500),
        'notes'  => trim((string)($opts['admin_notes'] ?? '')) ?: null,
        'by'     => $opts['reviewed_by'] ?? null,
        'id'     => (int)$sub['id'],
    ]);
}

/* =========================================================================
   Review emails
   ========================================================================= */

/**
 * Sent on approval: the account details and the class they are now in.
 *
 * Carries the temporary password in plain text. That is a real trade-off, taken
 * deliberately: the portal has no password-reset flow for an account that has
 * never been logged into, so the alternative is an account the family cannot
 * open. The password is random per account, single-purpose, and the email asks
 * them to change it. If a reset flow is ever added, send a set-password link
 * from here instead and stop sending the password itself.
 */
function send_enrolment_approved_email(array $sub, array $account, array $sessions = []): bool
{
    $name  = enrolment_contact_name($sub);
    $ref   = e((string)$sub['reference_code']);
    $url   = enrolment_status_url((string)$sub['access_token']);
    $login = rtrim(BASE_URL, '/') . '/login.php';

    $classHtml = '';
    $classText = '';
    if ($sessions) {
        $rows = '';
        foreach ($sessions as $session) {
            $label = enrolment_session_label($session);
            $rows      .= '<li style="margin:4px 0;">' . e($label) . '</li>';
            $classText .= '  - ' . $label . "\n";
        }
        $classHtml = '<p style="margin:16px 0 6px;"><strong>Your class</strong></p>'
            . '<ul style="margin:0 0 16px;padding-left:20px;">' . $rows . '</ul>';
    }

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Good news — registration <strong>' . $ref . '</strong> is complete, and '
        . e((string)$sub['full_name']) . ' is enrolled.</p>'
        . $classHtml
        . '<p style="margin:16px 0 6px;"><strong>Student portal login</strong></p>'
        . '<table cellpadding="6" style="border-collapse:collapse;margin:0 0 16px;font-size:15px;">'
        . '<tr><td style="color:#6d584a;">Username</td><td><strong>' . e((string)$account['username']) . '</strong></td></tr>'
        . '<tr><td style="color:#6d584a;">Temporary password</td><td><strong>' . e((string)$account['temp_password']) . '</strong></td></tr>'
        . '<tr><td style="color:#6d584a;">Student code</td><td>' . e((string)$account['student_code']) . '</td></tr>'
        . '</table>'
        . '<p style="margin:22px 0;"><a href="' . e($login) . '" '
        . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
        . 'padding:13px 24px;border-radius:9px;display:inline-block;">Log in to the student portal</a></p>'
        . '<p style="font-size:13px;color:#6d584a;"><strong>Please change the password</strong> after the first login. '
        . 'You can view this registration at any time on <a href="' . e($url) . '">your registration page</a>.</p>'
        . '<p>See you in class!</p>';

    $text = "Hi {$name},\n\nRegistration {$sub['reference_code']} is complete, and "
        . "{$sub['full_name']} is enrolled.\n\n"
        . ($classText ? "Your class:\n{$classText}\n" : '')
        . "Student portal login\n"
        . "  Username: {$account['username']}\n"
        . "  Temporary password: {$account['temp_password']}\n"
        . "  Student code: {$account['student_code']}\n\n"
        . "Log in at: {$login}\nPlease change the password after the first login.\n\n"
        . "Your registration page: {$url}\n";

    return enrolment_send_to_contacts(
        $sub,
        'Registration ' . $sub['reference_code'] . ' complete — welcome!',
        email_layout('Registration complete', $body),
        $text
    );
}

/** Sent on rejection: what was wrong, and the link to upload better proof. */
function send_enrolment_rejected_email(array $sub, string $reason): bool
{
    $name = enrolment_contact_name($sub);
    $ref  = e((string)$sub['reference_code']);
    $url  = enrolment_status_url((string)$sub['access_token']);

    $body = '<p>Hi ' . e($name) . ',</p>'
        . '<p>Thank you for sending your payment receipt for registration <strong>' . $ref . '</strong>. '
        . 'We are not able to confirm it yet and need a little more from you.</p>'
        . '<p style="background:#fef2f2;border-left:4px solid #dc2626;padding:12px 16px;margin:16px 0;">'
        . '<strong>What we need:</strong><br>' . nl2br(e($reason)) . '</p>'
        . '<p>Please upload a new receipt here. Your details are already saved, so there is '
        . 'no need to fill the form in again:</p>'
        . '<p style="margin:22px 0;"><a href="' . e($url) . '" '
        . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
        . 'padding:13px 24px;border-radius:9px;display:inline-block;">Upload a new receipt</a></p>'
        . '<p style="font-size:13px;color:#6d584a;word-break:break-all;">'
        . 'If the button does not work, copy this address into your browser:<br>' . e($url) . '</p>'
        . '<p>If anything is unclear, message us and we will sort it out with you.</p>';

    $text = "Hi {$name},\n\nThank you for sending your payment receipt for registration "
        . "{$sub['reference_code']}. We are not able to confirm it yet.\n\n"
        . "What we need:\n{$reason}\n\n"
        . "Please upload a new receipt here (your details are already saved):\n{$url}\n";

    return enrolment_send_to_contacts(
        $sub,
        'Action needed for registration ' . $sub['reference_code'],
        email_layout('We need a clearer receipt', $body),
        $text
    );
}
