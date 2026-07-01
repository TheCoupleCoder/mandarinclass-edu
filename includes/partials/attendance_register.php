<?php
/**
 * Shared editable attendance register (students × session dates) matrix.
 * Expects in scope:
 *   $register          (from get_class_session_register)
 *   $regCell           status => [letter, css-class]
 *   $regOptions        value  => compact picker label
 *   $classSessionId    int
 *   $canTakeAttendance bool    (whether inline editing is offered)
 *   $classActive       bool
 * Used by attendance/take.php and attendance/view.php. Outputs its own CSS + JS.
 */
?>
<style>
    .reg-legend { display:flex; gap:16px; flex-wrap:wrap; font-size:12px; color:var(--text-body); margin:6px 0 12px; }
    .reg-legend span { display:inline-flex; align-items:center; gap:6px; }
    .reg-chip { width:20px; height:20px; border-radius:5px; font-weight:800; font-size:11px; line-height:20px; text-align:center; }

    .register-wrap { overflow-x:auto; border:1px solid var(--border-light); border-radius:12px; margin:0 0 26px; }
    .register-table { border-collapse:separate; border-spacing:0; width:100%; font-size:14px; }
    .register-table th, .register-table td { padding:8px 10px; text-align:center; white-space:nowrap; border-bottom:1px solid var(--border-light); }
    .register-table tbody tr:last-child td { border-bottom:none; }
    .register-table thead th { background:var(--page-bg); position:sticky; top:0; z-index:2; font-size:12px; }

    .register-table .reg-name { position:sticky; left:0; z-index:3; background:var(--card-bg);
                                text-align:left; min-width:172px; box-shadow:2px 0 0 var(--border-light); }
    .register-table thead .reg-name { z-index:4; background:var(--page-bg); }
    .reg-name .nm { font-weight:700; color:var(--text-main); }
    .reg-name .cd { display:block; font-size:11px; color:var(--text-muted); }

    .reg-date a { color:var(--text-main); font-weight:700; text-decoration:none; display:block; line-height:1.25; }
    .reg-date a:hover { color:var(--primary); }
    .reg-date .wd { display:block; font-size:10px; color:var(--text-muted); text-transform:uppercase; letter-spacing:.4px; }
    .reg-date .rep { display:block; font-size:9px; color:#7c3aed; font-weight:800; text-transform:uppercase; }

    .reg-cell { font-weight:800; }
    .reg-present { background:#e3f3ea; color:#1b5e3f; }
    .reg-absent  { background:#fbe3e1; color:#a3271b; }
    .reg-late    { background:#fdf0d8; color:#9a6700; }
    .reg-mc      { background:#e1ecfb; color:#1e40af; }
    .reg-holiday { background:#eceae8; color:#555; }
    .reg-gap     { color:#c0392b; font-weight:800; }   /* enrolled + held, but never marked */
    .reg-na      { color:var(--border); }              /* not enrolled on that date */
    .reg-notheld { background:repeating-linear-gradient(45deg,#f4f4f4,#f4f4f4 6px,#ececec 6px,#ececec 12px); color:#999; }

    /* Inline taking: each editable cell is a status picker styled to look like the cell. */
    .reg-edit { padding:2px; }
    .reg-sel { border:none; background:transparent; font:inherit; font-weight:800; font-size:14px;
               color:var(--text-muted); text-align:center; cursor:pointer; border-radius:6px;
               -webkit-appearance:none; appearance:none; padding:5px 6px; min-width:44px; }
    .reg-sel:focus { outline:2px solid var(--primary); }
    .reg-present .reg-sel { color:#1b5e3f; }
    .reg-absent  .reg-sel { color:#a3271b; }
    .reg-late    .reg-sel { color:#9a6700; }
    .reg-mc      .reg-sel { color:#1e40af; }
    .reg-holiday .reg-sel { color:#555; }
    .reg-saved { box-shadow:inset 0 0 0 2px #2d6a4f; }

    /* Mobile-only session navigation (one column at a time). Hidden on desktop. */
    .reg-nav { display:none; }

    /* A matrix must NOT card-flip on mobile — keep it a horizontally scrollable grid. */
    @media (max-width:768px) {
        .register-table thead { display:table-header-group; }
        .register-table tbody tr { display:table-row; background:transparent; border:none !important; box-shadow:none; margin:0; border-radius:0; }
        .register-table td { display:table-cell; }
        .register-table td::before { display:none; }

        /* Tighten for phones: narrower sticky name column + denser cells so more date
           columns fit before horizontal scrolling, and bigger tap targets for the picker. */
        .register-table th, .register-table td { padding:7px 6px; font-size:13px; }
        /* Narrow, wrapping name column so long names don't force the grid wide. */
        .register-table .reg-name { min-width:84px; max-width:112px; white-space:normal; word-break:break-word; padding-left:8px; }
        .reg-name .nm { font-size:12.5px; line-height:1.2; }
        .reg-name .cd { font-size:10px; }
        .register-table thead th { font-size:11px; }
        .reg-date .wd { font-size:9px; }
        .reg-sel { min-width:42px; font-size:16px; padding:8px 4px; } /* ~44px tap height */

        /* One session column shown at a time, stepped with the ‹ / › buttons. */
        .reg-nav { display:flex; align-items:center; justify-content:space-between; gap:10px; margin:2px 0 12px; }
        .reg-nav-btn { border:1px solid var(--border); background:var(--card-bg); color:var(--text-main);
                       font-weight:800; font-size:20px; line-height:1; width:46px; height:46px; border-radius:10px; cursor:pointer; }
        .reg-nav-btn:disabled { opacity:.35; cursor:default; }
        .reg-nav-label { flex:1; text-align:center; font-weight:700; font-size:15px; color:var(--text-main); }
    }
</style>

<?php
$regDates    = $register['dates'];
$regStudents = $register['students'];

// Default single-column (mobile) view = the session nearest today.
$regCenterCi = 0;
$regBestDiff = null;
$regTodayTs  = strtotime(app_today());
foreach ($regDates as $rci => $rc) {
    $diff = abs(strtotime($rc['date']) - $regTodayTs);
    if ($regBestDiff === null || $diff < $regBestDiff) { $regBestDiff = $diff; $regCenterCi = $rci; }
}
?>
<?php if (empty($regDates) || empty($regStudents)): ?>
    <p class="muted-text" style="margin-bottom:22px;">
        No sessions to show for this range yet — pick a wider date range, or this class hasn't met in the selected window.
    </p>
<?php else: ?>
    <?php if ($canTakeAttendance && $classActive): ?>
        <p class="muted-text" style="margin:0 0 10px;">
            Tap any cell to mark a student — it saves automatically. Choose <strong>·</strong> to clear a mark.
        </p>
    <?php elseif (!$classActive): ?>
        <p class="muted-text" style="margin:0 0 10px;">This class is inactive, so attendance is read-only.</p>
    <?php endif; ?>
    <div class="reg-legend">
        <span><span class="reg-chip reg-present">P</span> Present</span>
        <span><span class="reg-chip reg-absent">A</span> Absent</span>
        <span><span class="reg-chip reg-late">L</span> Late</span>
        <span><span class="reg-chip reg-mc">MC</span> MC</span>
        <span><span class="reg-chip reg-holiday">H</span> Holiday</span>
        <span><span class="reg-chip reg-gap" style="background:#fff;">·</span> Unmarked</span>
        <span><span class="reg-chip reg-na" style="background:#fff;">–</span> Not enrolled</span>
        <span><span class="reg-chip reg-notheld">&nbsp;</span> Not held</span>
    </div>

    <div class="reg-nav" aria-label="Session navigation">
        <button type="button" class="reg-nav-btn" data-dir="-1" aria-label="Previous session">‹</button>
        <span class="reg-nav-label"></span>
        <button type="button" class="reg-nav-btn" data-dir="1" aria-label="Next session">›</button>
    </div>

    <div class="register-wrap">
        <table class="register-table" data-session="<?php echo (int)$classSessionId; ?>" data-cols="<?php echo count($regDates); ?>" data-center="<?php echo (int)$regCenterCi; ?>">
            <thead>
            <tr>
                <th class="reg-name">Student</th>
                <?php foreach ($regDates as $ci => $col):
                    $d   = $col['date'];
                    $ts  = strtotime($d);
                    $href  = BASE_URL . '/modules/admin/attendance/view.php?class_session_id='
                           . e($classSessionId) . '&date=' . e($d);
                ?>
                    <th class="reg-date reg-col" data-ci="<?php echo $ci; ?>">
                        <a href="<?php echo $href; ?>" title="Centre the view on this date">
                            <?php echo e(date('j', $ts)); ?> <?php echo e(date('M', $ts)); ?>
                            <span class="wd"><?php echo e(date('D', $ts)); ?></span>
                            <?php if ($col['is_replacement']): ?><span class="rep">Repl</span><?php endif; ?>
                        </a>
                    </th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($regStudents as $st): $sid = (int)$st['id']; ?>
                <tr>
                    <td class="reg-name">
                        <span class="nm"><?php echo e($st['full_name']); ?></span>
                        <span class="cd"><?php echo e($st['student_code']); ?></span>
                    </td>
                    <?php foreach ($regDates as $ci => $col):
                        $d = $col['date'];

                        // Not held / not enrolled cells are never editable.
                        if ($col['is_cancelled']) {
                            echo '<td class="reg-cell reg-col reg-notheld" data-ci="' . $ci . '" title="Not held — '
                                . e(session_cancellation_label($col['cancel_reason'])) . '">—</td>';
                            continue;
                        }
                        if (empty($register['enrolled'][$sid][$d])) {
                            echo '<td class="reg-cell reg-col reg-na" data-ci="' . $ci . '" title="Not enrolled on this date">–</td>';
                            continue;
                        }

                        $cur      = $register['cells'][$sid][$d]['status']  ?? 'UNMARKED';
                        $remark   = $register['cells'][$sid][$d]['remarks'] ?? '';
                        $colorCls = $cur === 'UNMARKED' ? '' : ($regCell[$cur][1] ?? '');

                        if (!$canTakeAttendance || !$classActive) {
                            // Read-only fallback (no permission, or inactive class).
                            if ($cur === 'UNMARKED') {
                                echo '<td class="reg-cell reg-col reg-gap" data-ci="' . $ci . '" title="Enrolled but not marked">·</td>';
                            } else {
                                $t = $cur . ($remark !== '' ? ' — ' . $remark : '');
                                echo '<td class="reg-cell reg-col ' . $colorCls . '" data-ci="' . $ci . '" title="' . e($t) . '">' . e($regCell[$cur][0]) . '</td>';
                            }
                            continue;
                        }

                        $titleAttr = $st['full_name'] . ' · ' . $d . ($remark !== '' ? ' — ' . $remark : '');
                        ?>
                        <td class="reg-cell reg-col reg-edit <?php echo $colorCls; ?>" data-ci="<?php echo $ci; ?>">
                            <select class="reg-sel" data-student="<?php echo $sid; ?>"
                                    data-date="<?php echo e($d); ?>" data-prev="<?php echo e($cur); ?>"
                                    aria-label="<?php echo e($titleAttr); ?>" title="<?php echo e($titleAttr); ?>">
                                <?php foreach ($regOptions as $val => $lab): ?>
                                    <option value="<?php echo $val; ?>" <?php echo $cur === $val ? 'selected' : ''; ?>><?php echo e($lab); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <script>
    (function () {
        if (window.__regInit) { return; }   // bind once even if the partial is included twice
        window.__regInit = true;

        var SAVE_URL = '<?php echo BASE_URL; ?>/modules/admin/attendance/cell-save.php';
        var CSRF     = '<?php echo e(csrf_token()); ?>';
        var COLOR    = { PRESENT:'reg-present', ABSENT:'reg-absent', LATE:'reg-late', MC:'reg-mc', HOLIDAY:'reg-holiday' };
        var ALL      = ['reg-present', 'reg-absent', 'reg-late', 'reg-mc', 'reg-holiday'];

        function recolor(td, status) {
            ALL.forEach(function (c) { td.classList.remove(c); });
            if (COLOR[status]) { td.classList.add(COLOR[status]); }
        }

        document.addEventListener('change', function (e) {
            var sel = e.target;
            if (!sel.classList || !sel.classList.contains('reg-sel')) { return; }

            var td   = sel.closest('td');
            var prev = sel.getAttribute('data-prev') || 'UNMARKED';
            var val  = sel.value;

            var body = new FormData();
            body.append('csrf_token', CSRF);
            body.append('class_session_id', sel.closest('table').getAttribute('data-session'));
            body.append('student_id', sel.getAttribute('data-student'));
            body.append('date', sel.getAttribute('data-date'));
            body.append('status', val);

            sel.disabled = true;
            fetch(SAVE_URL, { method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }); })
                .then(function (d) {
                    sel.disabled = false;
                    if (d && d.ok) {
                        recolor(td, val);
                        sel.setAttribute('data-prev', val);
                        td.classList.add('reg-saved');
                        setTimeout(function () { td.classList.remove('reg-saved'); }, 700);
                    } else {
                        sel.value = prev;
                        alert((d && d.error) ? d.error : 'Could not save attendance.');
                    }
                })
                .catch(function () {
                    sel.disabled = false;
                    sel.value = prev;
                    alert('Network error — attendance not saved.');
                });
        });

        // Mobile: show one session column at a time, stepped with the ‹ / › buttons.
        var regTable = document.querySelector('.register-table');
        var regNav   = document.querySelector('.reg-nav');
        if (regTable && regNav) {
            var regCols   = parseInt(regTable.getAttribute('data-cols') || '0', 10);
            var regActive = parseInt(regTable.getAttribute('data-center') || '0', 10);
            var regLabel  = regNav.querySelector('.reg-nav-label');
            var regPrev   = regNav.querySelector('[data-dir="-1"]');
            var regNext   = regNav.querySelector('[data-dir="1"]');
            var regMq     = window.matchMedia('(max-width: 768px)');

            var regColEls = function (ci) { return regTable.querySelectorAll('.reg-col[data-ci="' + ci + '"]'); };
            var regLabelFor = function (ci) {
                var th = regTable.querySelector('th.reg-col[data-ci="' + ci + '"]');
                return th ? th.textContent.replace(/\s+/g, ' ').trim() : '';
            };
            var regApply = function () {
                if (regMq.matches) {
                    for (var i = 0; i < regCols; i++) {
                        var show = (i === regActive);
                        regColEls(i).forEach(function (el) { el.style.display = show ? '' : 'none'; });
                    }
                    regLabel.textContent = regLabelFor(regActive);
                    regPrev.disabled = (regActive <= 0);
                    regNext.disabled = (regActive >= regCols - 1);
                } else {
                    regTable.querySelectorAll('.reg-col').forEach(function (el) { el.style.display = ''; });
                }
            };
            regPrev.addEventListener('click', function () { if (regActive > 0) { regActive--; regApply(); } });
            regNext.addEventListener('click', function () { if (regActive < regCols - 1) { regActive++; regApply(); } });
            if (regMq.addEventListener) { regMq.addEventListener('change', regApply); }
            else if (regMq.addListener) { regMq.addListener(regApply); }
            window.addEventListener('resize', regApply);
            regApply();
        }
    })();
    </script>
<?php endif; ?>
