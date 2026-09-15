<?php
/**
 * Payment receipts — one per payment_transactions row.
 *
 * A receipt is issued for money RECEIVED. Every place that records a payment
 * calls send_payment_receipt(), which is deliberately the only way a receipt is
 * produced, so the email and the printable page can never describe the same
 * payment differently: both render receipt_body_html() from the same row.
 *
 * RECEIPT NUMBERS ARE DERIVED, NOT STORED.
 * "RCPT-010556" is just the transaction's own id, zero-padded. That makes it
 * unique by construction, immune to the race a MAX()+1 counter would have, and
 * reversible — staff can read a number off an email and go straight to the row.
 * A stored sequential column would look tidier and buy nothing.
 *
 * NEGATIVE AMOUNTS GET NO RECEIPT. deposit_return() writes a negative
 * transaction for money going back OUT to the student; calling that a payment
 * receipt would tell a family they had paid when they had been refunded. Those
 * are filtered out here rather than at each call site, so a future caller
 * cannot reintroduce the mistake.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';

/** "RCPT-010556" for transaction 10556. */
function receipt_number(int $transactionId): string
{
    return 'RCPT-' . str_pad((string)$transactionId, 6, '0', STR_PAD_LEFT);
}

/** Absolute URL of the printable receipt page. */
function receipt_url(int $transactionId): string
{
    return rtrim(BASE_URL, '/') . '/modules/account/receipt.php?id=' . $transactionId;
}

/**
 * Everything a receipt needs, or null when the transaction does not exist.
 * Reuses billing_item_joins()/columns() so the "what was this for" line matches
 * what Billing and the reports call the same item.
 */
function receipt_load(PDO $pdo, int $transactionId): ?array
{
    $stmt = $pdo->prepare("
        SELECT
            pt.id AS transaction_id,
            pt.payment_date,
            pt.amount,
            pt.payment_method,
            pt.reference_no,
            pt.remarks,
            scp.id AS billing_id,
            scp.item_label,
            scp.amount_due,
            scp.amount_paid,
            scp.payment_status,
            scp.billing_period_start,
            scp.billing_period_end,
            s.id AS student_id,
            s.student_code,
            u.id AS user_id,
            u.full_name AS student_name,
            u.email AS student_email,
            " . billing_item_columns() . "
        FROM payment_transactions pt
        INNER JOIN student_class_payments scp ON pt.student_class_payment_id = scp.id
        INNER JOIN students s ON scp.student_id = s.id
        INNER JOIN users u ON s.user_id = u.id
        " . billing_item_joins() . "
        WHERE pt.id = :id
        LIMIT 1
    ");
    $stmt->execute(['id' => $transactionId]);
    return $stmt->fetch() ?: null;
}

/** Human label for a payment method enum value. */
function receipt_method_label(?string $method): string
{
    return $method ? ucwords(strtolower(str_replace('_', ' ', $method))) : '—';
}

/**
 * The receipt itself, as an HTML fragment.
 *
 * Shared verbatim by the email and the printable page. Table-based and
 * inline-styled because that is the only layout email clients agree on — the
 * page carries the same markup rather than a prettier parallel version, since
 * two renderings of one receipt is exactly how they drift apart.
 */
function receipt_body_html(array $r): string
{
    $no       = receipt_number((int)$r['transaction_id']);
    $paidWhen = format_datetime_smart((string)$r['payment_date']);
    $item     = billing_item_label($r);
    $balance  = (float)$r['amount_due'] - (float)$r['amount_paid'];

    $row = static function (string $label, string $value, bool $strong = false) {
        return '<tr>'
            . '<td style="padding:7px 12px 7px 0;color:#6d584a;font-size:14px;white-space:nowrap;vertical-align:top;">' . $label . '</td>'
            . '<td style="padding:7px 0;font-size:15px;' . ($strong ? 'font-weight:bold;' : '') . '">' . $value . '</td>'
            . '</tr>';
    };

    $html = '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;max-width:520px;">'
        . $row('Receipt No.', '<span style="font-family:ui-monospace,Menlo,Consolas,monospace;">' . e($no) . '</span>', true)
        . $row('Date', e($paidWhen))
        . $row('Received from', e((string)$r['student_name']) . ' (' . e((string)$r['student_code']) . ')')
        . $row('For', e($item !== '' && $item !== '—' ? $item : (string)($r['item_label'] ?? 'Course fee')))
        . $row('Payment method', e(receipt_method_label($r['payment_method'])));

    if (trim((string)$r['reference_no']) !== '') {
        $html .= $row('Your reference', e((string)$r['reference_no']));
    }

    $html .= $row('Amount received',
        '<span style="font-size:20px;color:#8b451e;font-weight:bold;">RM '
        . e(number_format((float)$r['amount'], 2)) . '</span>', true);

    // Only shown when something is still owed. A receipt that says "Balance
    // RM0.00" invites a phone call asking what the zero means.
    if ($balance > 0.004) {
        $html .= $row('Balance still due', 'RM ' . e(number_format($balance, 2)));
    } elseif ($r['payment_status'] === 'PAID') {
        $html .= $row('Status', 'Paid in full');
    }

    $html .= '</table>';

    if (trim((string)$r['remarks']) !== '') {
        $html .= '<p style="margin:14px 0 0;font-size:13px;color:#6d584a;">'
            . nl2br(e((string)$r['remarks'])) . '</p>';
    }

    return $html;
}

/**
 * Emails the receipt for one transaction. Returns true if it was sent.
 *
 * Best-effort and never throws: send_email() already swallows failures and is a
 * no-op until the Email Notifications flag is on. Call it AFTER the transaction
 * that created the payment has committed — a mail timeout must never roll back
 * money that was correctly recorded.
 */
function send_payment_receipt(PDO $pdo, int $transactionId): bool
{
    try {
        $r = receipt_load($pdo, $transactionId);
        if (!$r) {
            return false;
        }

        // Refunds and adjustments are not receipts. See the file header.
        if ((float)$r['amount'] <= 0) {
            return false;
        }

        $email = trim((string)$r['student_email']);
        if ($email === '') {
            return false;
        }

        $no   = receipt_number($transactionId);
        $url  = receipt_url($transactionId);
        $name = (string)$r['student_name'];

        $body = '<p>Hi ' . e($name) . ',</p>'
            . '<p>Thank you — we have received your payment. This email is your receipt.</p>'
            . receipt_body_html($r)
            . '<p style="margin:22px 0;"><a href="' . e($url) . '" '
            . 'style="background:#8b451e;color:#fff;text-decoration:none;font-weight:bold;'
            . 'padding:12px 22px;border-radius:9px;display:inline-block;">View / print this receipt</a></p>'
            . '<p style="font-size:13px;color:#6d584a;">Keep this for your records. '
            . 'If anything above looks wrong, reply to us with the receipt number and we will check it.</p>';

        $text = "Hi {$name},\n\nThank you — we have received your payment. This is your receipt.\n\n"
            . "Receipt No.:     {$no}\n"
            . "Date:            " . format_datetime_smart((string)$r['payment_date']) . "\n"
            . "Received from:   {$r['student_name']} ({$r['student_code']})\n"
            . "For:             " . billing_item_label($r) . "\n"
            . "Payment method:  " . receipt_method_label($r['payment_method']) . "\n"
            . "Amount received: RM " . number_format((float)$r['amount'], 2) . "\n\n"
            . "View or print this receipt: {$url}\n";

        return send_email(
            $email,
            $name,
            'Receipt ' . $no . ' — RM ' . number_format((float)$r['amount'], 2) . ' received',
            email_layout('Payment receipt', $body),
            [
                'text'         => $text,
                'related_type' => 'RECEIPT',
                'related_id'   => $transactionId,
            ]
        );
    } catch (Throwable $e) {
        // A receipt is a courtesy; failing to build one must never break the
        // page that just recorded a payment.
        error_log('Receipt send failed for transaction ' . $transactionId . ': ' . $e->getMessage());
        return false;
    }
}
