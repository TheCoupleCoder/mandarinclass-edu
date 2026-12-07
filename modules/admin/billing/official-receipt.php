<?php
/**
 * Official Receipt — the company's printed receipt-book format.
 *
 * Staff fill it in on screen and print it. Every field is editable, including
 * the receipt number, which the office assigns from its own receipt book.
 * Nothing on this page is saved: it only prints.
 *
 *   ?id=<payment transaction id>  pre-fills from that payment (name, amount,
 *                                 what it was for, date, method)
 *   no id                         a blank receipt
 *
 * WHO MAY USE IT: admin roles with Payments access. A branch admin can only
 * pre-fill from payments of students at their own branch.
 */

require_once __DIR__ . '/../../../includes/auth.php';
require_login();

if (!is_admin_role()) {
    redirect('index.php');
}
require_feature('module_billing');
require_permission('view', 'module_billing');

require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../includes/receipt.php';

// Company details printed on the receipt. Change them here.
const OR_COMPANY  = 'Mandarin Discovery Sdn. Bhd.';
const OR_REG_NO   = '1066400-M';
const OR_ADDRESS  = '307C, 3rd Floor, Lorong Perak, Taman Melawati, 53100 Kuala Lumpur, Malaysia';
const OR_TEL      = '6.012.903 6155';
const OR_EMAIL    = 'info@mandarinclass.my';
const OR_WEB      = 'MandarinClass.My';

$pdo = (new Database())->connect();

$fill = [
    'date'    => date('d/m/Y', app_now()),
    'from'    => '',
    'for'     => '',
    'amount'  => '',
    'method'  => '',
];

// ?id=<one payment>, or ?ids=<a,b,c> for several payments taken together in
// one sale (package + one-time fees + deposit) — one receipt for the total.
$txnIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ($_GET['id'] ?? '')))))));
$txnIds = array_slice($txnIds, 0, 10);
$backUrl = BASE_URL . '/modules/admin/billing/index.php?tab=receipts';
if ($txnIds) {
    $rows = [];
    foreach ($txnIds as $tid) {
        $r = receipt_load($pdo, $tid);
        if (!$r || (float)$r['amount'] <= 0 || !student_in_branch_scope($pdo, (int)$r['student_id'])
            || ($rows && (int)$r['student_id'] !== (int)$rows[0]['student_id'])) {
            render_error_page('That payment could not be found.', 404);
        }
        $rows[] = $r;
    }
    $forParts = [];
    $total = 0.0;
    foreach ($rows as $r) {
        $for = billing_item_label($r);
        // Package / level bills cover a month: say which one.
        if (!empty($r['billing_period_start']) && !empty($r['bill_level_name'])) {
            $for .= ' (' . date('F Y', strtotime($r['billing_period_start'])) . ')';
        }
        $forParts[] = $for;
        $total += (float)$r['amount'];
    }
    $first = $rows[0];
    $method = strtoupper((string)$first['payment_method']);
    $fill = [
        'date'   => date('d/m/Y', strtotime($first['payment_date'])),
        'from'   => $first['student_name'] . ' (' . $first['student_code'] . ')',
        'for'    => implode(', ', $forParts),
        'amount' => number_format($total, 2, '.', ''),
        'method' => $method === 'CASH' ? 'cash' : (in_array($method, ['BANK_TRANSFER', 'ONLINE_TRANSFER'], true) ? 'bid' : ''),
    ];
    $backUrl = BASE_URL . '/modules/admin/billing/view.php?id=' . (int)$first['billing_id'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Official Receipt | <?php echo e(APP_NAME); ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        :root { --or-blue: #00a9e0; --or-red: #e0262b; --or-ink: #111; --or-line: #333; }
        * { box-sizing: border-box; }
        body { margin: 0; padding: 20px 12px 40px; background: #efe9e1; font-family: Arial, Helvetica, sans-serif; color: var(--or-ink); }

        .or-bar { max-width: 1000px; margin: 0 auto 14px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
        .or-bar p { flex: 1 1 260px; margin: 0; font-size: 14px; color: #5a4a3e; }
        .or-btn { font: 600 15px Arial, sans-serif; border-radius: 10px; padding: 0 18px; min-height: 44px; border: 1px solid #c9b8a6; background: #fff; color: #7a3a12; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; }
        .or-btn-primary { background: #8b451e; border-color: #8b451e; color: #fff; }

        /* The receipt itself. Sized in container units so it keeps the paper
           proportions on a phone, a laptop and the printed page alike. */
        .or-sheet { max-width: 1000px; margin: 0 auto; background: #fff; box-shadow: 0 4px 18px rgba(60, 30, 10, .15); container-type: inline-size; }
        .or-in { padding: 3.2cqw 5cqw 3cqw; font-size: 1.45cqw; }

        .or-top { display: flex; align-items: flex-end; gap: 1.4cqw; }
        .or-logo { width: 12.2cqw; height: auto; display: block; flex: 0 0 auto; }
        .or-company { font-size: 3.85cqw; font-weight: 700; color: var(--or-blue); letter-spacing: .03em; white-space: nowrap; line-height: 1; margin-bottom: -.3cqw; }
        .or-right { margin-left: auto; align-self: stretch; display: flex; flex-direction: column; justify-content: space-between; align-items: flex-end; }
        .or-no { width: 15cqw; font: 2.3cqw/1 Arial, sans-serif; letter-spacing: .22em; color: var(--or-red); text-align: right; border: 0; background: transparent; padding: 0; }
        .or-no:focus { outline: none; background: #fff7e6; }
        .or-reg { font-size: 1.05cqw; color: #888; align-self: flex-start; }

        .or-titlerow { display: flex; align-items: flex-end; margin-top: 2.6cqw; }
        .or-title { flex: 1; text-align: center; font-size: 2.6cqw; font-weight: 700; letter-spacing: .06em; padding-left: 21cqw; }
        .or-date { width: 21.5cqw; display: flex; align-items: flex-end; border-bottom: 1px solid var(--or-line); }

        .or-line { display: flex; align-items: flex-end; border-bottom: 1px solid var(--or-line); margin-top: 4cqw; }
        .or-line label, .or-date label { white-space: nowrap; padding: 0 1cqw .45cqw 0; }
        .or-field { flex: 1; min-width: 0; border: 0; background: transparent; font: inherit; font-size: 1.6cqw; padding: 0 0 .35cqw; color: var(--or-ink); }
        .or-field:focus { outline: none; background: #fff7e6; }
        textarea.or-for { resize: none; overflow: hidden; line-height: 1.35; display: block; }

        .or-bottom { display: flex; justify-content: space-between; gap: 8cqw; margin-top: 4.5cqw; }
        .or-rm { flex: 0 0 37cqw; }
        .or-rm .or-line { margin-top: 0; }
        .or-rm label { font-size: 2.3cqw; padding-bottom: .2cqw; }
        .or-rm .or-field { font-size: 2.3cqw; padding-bottom: .2cqw; }
        .or-methods { display: flex; gap: 1.6cqw; margin-top: .6cqw; }
        .or-methods label { font-size: 1.45cqw; display: inline-flex; align-items: center; gap: .3cqw; cursor: pointer; }
        .or-methods input { width: 1.2cqw; height: 1.2cqw; margin: 0; accent-color: #111; }
        .or-by { flex: 0 0 37cqw; }
        .or-by .or-line { margin-top: 0; padding-bottom: .4cqw; }
        .or-by .or-company-small { margin-top: .8cqw; }

        .or-foot { margin-top: 2.6cqw; letter-spacing: .03em; }
        .or-foot small { font-size: 1.05cqw; color: #333; margin-right: .5cqw; }
        .or-foot span { margin-right: 2.2cqw; font-size: 1.5cqw; }

        @media print {
            @page { size: A5 landscape; margin: 6mm; }
            body { background: #fff; padding: 0; }
            .or-bar { display: none !important; }
            .or-sheet { max-width: none; box-shadow: none; }
            .or-field:focus, .or-no:focus { background: transparent; }
            * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<div class="or-bar">
    <p>Type straight onto the receipt, then print. Nothing here is saved.</p>
    <button type="button" class="or-btn or-btn-primary" id="or-print">Print receipt</button>
    <button type="button" class="or-btn" id="or-clear">Clear</button>
    <a class="or-btn" href="<?php echo e($backUrl); ?>">Back</a>
</div>

<div class="or-sheet">
    <div class="or-in">
        <div class="or-top">
            <img class="or-logo" src="<?php echo BASE_URL; ?>/assets/images/hanedu-logo.png" alt="hàn EDU">
            <div class="or-company"><?php echo e(OR_COMPANY); ?></div>
            <div class="or-right">
                <input class="or-no" id="or-no" aria-label="Receipt number" placeholder="000000" autocomplete="off">
                <div class="or-reg"><?php echo e(OR_REG_NO); ?></div>
            </div>
        </div>

        <div class="or-titlerow">
            <div class="or-title">Official Receipt</div>
            <div class="or-date">
                <label for="or-date">Date</label>
                <input class="or-field" id="or-date" value="<?php echo e($fill['date']); ?>">
            </div>
        </div>

        <div class="or-line">
            <label for="or-from">Receive from</label>
            <input class="or-field" id="or-from" value="<?php echo e($fill['from']); ?>">
        </div>
        <div class="or-line">
            <label for="or-words">The Sum of Ringgit</label>
            <input class="or-field" id="or-words">
        </div>
        <div class="or-line">
            <label for="or-for">Being Payment of</label>
            <textarea class="or-field or-for" id="or-for" rows="1"><?php echo e($fill['for']); ?></textarea>
        </div>

        <div class="or-bottom">
            <div class="or-rm">
                <div class="or-line">
                    <label for="or-amount">RM</label>
                    <input class="or-field" id="or-amount" inputmode="decimal" value="<?php echo e($fill['amount']); ?>">
                </div>
                <div class="or-methods">
                    <label><input type="checkbox" name="m" value="cash" <?php echo $fill['method'] === 'cash' ? 'checked' : ''; ?>>cash</label>
                    <label><input type="checkbox" name="m" value="cheque">cheque</label>
                    <label><input type="checkbox" name="m" value="bid" <?php echo $fill['method'] === 'bid' ? 'checked' : ''; ?>>BID</label>
                </div>
            </div>
            <div class="or-by">
                <div class="or-line"><label>Received by</label></div>
                <div class="or-company-small"><?php echo e(OR_COMPANY); ?></div>
            </div>
        </div>

        <div class="or-foot">
            <div style="margin-bottom:1cqw;"><span><?php echo e(OR_ADDRESS); ?></span></div>
            <div><small>tel</small><span><?php echo e(OR_TEL); ?></span><small>email</small><span><?php echo e(OR_EMAIL); ?></span><small>webpage</small><span><?php echo e(OR_WEB); ?></span></div>
        </div>
    </div>
</div>

<script>
(function () {
    var ONES = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven',
        'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    var TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    function under1000(n) {
        var out = [];
        if (n >= 100) { out.push(ONES[Math.floor(n / 100)] + ' Hundred'); n %= 100; }
        if (n >= 20) { out.push(TENS[Math.floor(n / 10)] + (n % 10 ? ' ' + ONES[n % 10] : '')); }
        else if (n > 0) { out.push(ONES[n]); }
        return out.join(' ');
    }
    function words(n) {
        if (n === 0) return 'Zero';
        var parts = [], scales = [[1e9, 'Billion'], [1e6, 'Million'], [1e3, 'Thousand']];
        scales.forEach(function (s) {
            if (n >= s[0]) { parts.push(under1000(Math.floor(n / s[0])) + ' ' + s[1]); n %= s[0]; }
        });
        if (n > 0) parts.push(under1000(n));
        return parts.join(' ');
    }
    // 450.50 -> "Four Hundred Fifty and Sen Fifty Only"
    function amountInWords(value) {
        var v = parseFloat(String(value).replace(/[^0-9.]/g, ''));
        if (!isFinite(v) || v <= 0) return '';
        var cents = Math.round(v * 100), rm = Math.floor(cents / 100), sen = cents % 100;
        return words(rm) + (sen ? ' and Sen ' + words(sen) : '') + ' Only';
    }

    var amount = document.getElementById('or-amount');
    var wordsEl = document.getElementById('or-words');
    var no = document.getElementById('or-no');
    var wordsTouched = false;

    function syncWords() { if (!wordsTouched) wordsEl.value = amountInWords(amount.value); }
    amount.addEventListener('input', syncWords);
    wordsEl.addEventListener('input', function () { wordsTouched = wordsEl.value !== ''; });
    syncWords();

    // Suggest the next number from the receipt book, based on the last one
    // printed on this device ("010001" -> "010002"). Always editable.
    var KEY = 'mandarinOfficialReceiptLastNo';
    var last = localStorage.getItem(KEY);
    if (last && /^\d+$/.test(last)) {
        var next = String(parseInt(last, 10) + 1);
        while (next.length < last.length) next = '0' + next;
        no.value = next;
    }

    // Only one payment method box at a time, like the paper form.
    document.querySelectorAll('.or-methods input').forEach(function (box) {
        box.addEventListener('change', function () {
            if (box.checked) document.querySelectorAll('.or-methods input').forEach(function (o) { if (o !== box) o.checked = false; });
        });
    });

    document.getElementById('or-print').addEventListener('click', function () {
        if (!no.value.trim()) { no.focus(); no.placeholder = 'Receipt no.'; return; }
        if (document.activeElement) document.activeElement.blur();
        window.print();
    });
    window.addEventListener('afterprint', function () {
        if (/^\d+$/.test(no.value.trim())) localStorage.setItem(KEY, no.value.trim());
    });
    document.getElementById('or-clear').addEventListener('click', function () {
        document.querySelectorAll('.or-field').forEach(function (f) { f.value = ''; });
        fitFor();
        document.querySelectorAll('.or-methods input').forEach(function (b) { b.checked = false; });
        wordsTouched = false;
    });
})();
</script>
<script>
// "Being Payment of" grows to a second line when the items don't fit on one.
function fitFor() {
    var t = document.getElementById('or-for');
    if (!t) return;
    t.style.height = 'auto';
    t.style.height = t.scrollHeight + 'px';
}
(function () {
    var t = document.getElementById('or-for');
    if (!t) return;
    t.addEventListener('input', fitFor);
    window.addEventListener('resize', fitFor);
    window.addEventListener('beforeprint', fitFor);
    window.addEventListener('afterprint', fitFor);
    fitFor();
})();
</script>
</body>
</html>
