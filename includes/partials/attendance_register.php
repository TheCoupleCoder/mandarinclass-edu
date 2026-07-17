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
 * Optional (shows a credit balance badge next to each name when the student has
 * an entry — level belongs to the student, not the class, so not every row has one):
 *   $creditByStudent   array  student_id => balance, for that student's own assigned level
 *   $studentLevelId    array  student_id => level id, for pre-selecting the level picker
 *   $studentLevelName  array  student_id => level name, for the badge label
 *   $levelOptions      array  every ACTIVE level (id, level_name, programme_name) — required
 *                              whenever $canTakeAttendance, for the level-assign picker
 *   $canConvertCredits bool   whether the promote-level popup offers converting credits
 *                              to the new level (module_packages 'edit' — admin only)
 *   $levelPricesLow    array  level_id => lowest active price_per_class
 *   $levelPricesHigh   array  level_id => highest active price_per_class
 *                              (same value in both when a level has one price tier;
 *                              the conversion popup lets the admin pick between them
 *                              when they differ)
 * Used by attendance/view.php. Outputs its own CSS + JS.
 */
$canConvertCredits = $canConvertCredits ?? false;
$levelPricesLow     = $levelPricesLow ?? [];
$levelPricesHigh    = $levelPricesHigh ?? [];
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
    .reg-credit-badge {
        display:inline-block; margin-top:3px; font-size:10px; font-weight:800;
        color:#1c7a3d; background:#e3f5e8; padding:1px 7px; border-radius:999px; white-space:nowrap;
    }
    .reg-credit-badge.reg-credit-badge-zero { color:#b00020; background:#ffe4e4; }

    .reg-level-badge {
        display:inline-block; margin-top:3px; margin-left:5px; font-size:10px; font-weight:800;
        color:#5b3aa0; background:#efe8fb; padding:1px 7px; border-radius:999px; white-space:nowrap;
        border:none; cursor:pointer; font-family:inherit;
    }
    .reg-level-badge.reg-level-unset { color:#8a6d00; background:#fff3d6; }
    .reg-level-badge.reg-level-readonly { cursor:default; }
    .reg-level-sel { margin-top:3px; margin-left:5px; font-size:11px; font-weight:700;
                     border-radius:6px; border:1px solid var(--border); padding:2px 4px; max-width:150px; }

    /* Students who have left the class or been deactivated: row is read-only (muted) with
       a small badge next to their name explaining why attendance can't be taken. */
    .reg-lock-badge { display:inline-block; margin-top:3px; font-size:10px; font-weight:800;
                      text-transform:uppercase; letter-spacing:.3px; color:#6b7280;
                      background:#eceff1; border-radius:999px; padding:1px 7px; }
    .register-table tr.reg-row-locked td { opacity:.72; }
    .register-table tr.reg-row-locked .reg-name { opacity:1; }

    .reg-date a { color:var(--text-main); font-weight:700; text-decoration:none; display:block; line-height:1.25; }
    .reg-date a:hover { color:var(--primary); }
    .reg-date .wd { display:block; font-size:10px; color:var(--text-muted); text-transform:uppercase; letter-spacing:.4px; }
    .reg-date .rep { display:block; font-size:9px; color:#7c3aed; font-weight:800; text-transform:uppercase; }

    /* Subtle glow on the column being taken — a translucent brand tint layered over each
       cell (so it reads over status colours too) plus an accent underline on the header. */
    .register-table .reg-col-selected {
        background-image: linear-gradient(rgba(139,69,30,0.12), rgba(139,69,30,0.12));
    }
    .register-table thead th.reg-date.reg-col-selected {
        box-shadow: inset 0 -3px 0 var(--primary), 0 0 0 1px rgba(139,69,30,0.18);
    }

    .reg-cell { font-weight:800; }
    .reg-present { background:#e3f3ea; color:#1b5e3f; }
    .reg-absent  { background:#fbe3e1; color:#a3271b; }
    .reg-late    { background:#fdf0d8; color:#9a6700; }
    .reg-mc      { background:#e1ecfb; color:#1e40af; }
    .reg-holiday { background:#eceae8; color:#555; }
    .reg-gap     { color:#c0392b; font-weight:800; }   /* enrolled + held, but never marked */
    .reg-na      { color:#b0b0b0; background:#f5f5f5; cursor:not-allowed; }  /* unenrolled period — disabled, no selection */
    /* A mark that lands on a date the student wasn't enrolled (attended, then left the
       class the same day). Shown read-only for reference with a muted grey underline. */
    .register-table td.reg-outside { opacity:.82; box-shadow: inset 0 -3px 0 rgba(107,114,128,.45); }
    .reg-notheld { background:repeating-linear-gradient(45deg,#f4f4f4,#f4f4f4 6px,#ececec 6px,#ececec 12px); color:#999; }

    /* Inline taking: each editable cell is a status picker styled to look like the cell. */
    .reg-edit { position:relative; padding:2px; }
    .reg-sel { border:none; background:transparent; font:inherit; font-weight:800; font-size:14px;
               color:var(--text-muted); text-align:center; cursor:pointer; border-radius:6px;
               -webkit-appearance:none; appearance:none; padding:5px 6px; min-width:44px; }
    .reg-sel:focus { outline:2px solid var(--primary); }

    /* Small remove-from-this-date control, tucked in the cell's corner. Hidden until
       hover/focus on desktop to keep the matrix uncluttered; a touch device has no
       hover state so it stays dimly visible there instead. */
    .reg-remove-btn {
        position:absolute; top:1px; right:1px; width:16px; height:16px; line-height:15px;
        border:none; border-radius:50%; background:rgba(122,32,32,0.1); color:#7a2020;
        font-size:12px; font-weight:800; cursor:pointer; padding:0; opacity:0; transition:opacity .15s;
    }
    .reg-edit:hover .reg-remove-btn, .reg-edit:focus-within .reg-remove-btn { opacity:1; }
    .reg-remove-btn:hover { background:rgba(122,32,32,0.22); }
    .reg-present .reg-sel { color:#1b5e3f; }
    .reg-absent  .reg-sel { color:#a3271b; }
    .reg-late    .reg-sel { color:#9a6700; }
    .reg-mc      .reg-sel { color:#1e40af; }
    .reg-holiday .reg-sel { color:#555; }
    .reg-saved { box-shadow:inset 0 0 0 2px #2d6a4f; }

    /* Failed-save feedback: a small auto-dismissing toast instead of alert(),
       which is jarring mid-marking on mobile. Fixed so it never shifts layout. */
    .reg-toast {
        position:fixed; left:50%; bottom:24px; transform:translateX(-50%) translateY(16px);
        background:#7a2020; color:#fff; padding:12px 18px; border-radius:10px;
        font-size:13.5px; font-weight:600; box-shadow:0 6px 20px rgba(0,0,0,.25);
        max-width:90vw; z-index:9999; opacity:0; pointer-events:none;
        transition:opacity .2s ease, transform .2s ease;
    }
    .reg-toast.reg-toast-show { opacity:1; transform:translateX(-50%) translateY(0); }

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
        .reg-remove-btn { opacity:.55; width:18px; height:18px; line-height:17px; font-size:13px; } /* no hover on touch — stay visible */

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

// Default single-column (mobile) view = the selected column when known, else the
// session nearest today.
$regSelectedDate = $regSelectedDate ?? null;
$regCenterCi = 0;
$regBestDiff = null;
$regTodayTs  = strtotime(app_today());
foreach ($regDates as $rci => $rc) {
    if ($regSelectedDate !== null && $rc['date'] === $regSelectedDate) { $regCenterCi = $rci; break; }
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
            Hover (or tap) the corner of a cell for <strong>×</strong> to remove that student from that date only.
            Tap a student's level badge to assign or change their level — this doesn't move their existing credit balance between levels.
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
        <span><span class="reg-chip reg-na" style="background:#fff;">–</span> Not booked</span>
        <span><span class="reg-chip reg-notheld">&nbsp;</span> Not held</span>
    </div>

    <div class="reg-nav" aria-label="Session navigation">
        <button type="button" class="reg-nav-btn" data-dir="-1" aria-label="Previous session">‹</button>
        <span class="reg-nav-label"></span>
        <button type="button" class="reg-nav-btn" data-dir="1" aria-label="Next session">›</button>
    </div>

    <div id="regToast" class="reg-toast" role="alert" aria-live="assertive"></div>

    <div class="register-wrap">
        <table class="register-table" data-session="<?php echo (int)$classSessionId; ?>" data-cols="<?php echo count($regDates); ?>" data-center="<?php echo (int)$regCenterCi; ?>">
            <thead>
            <tr>
                <th class="reg-name">Student</th>
                <?php foreach ($regDates as $ci => $col):
                    $d   = $col['date'];
                    $ts  = strtotime($d);
                    $selCls = ($regSelectedDate !== null && $d === $regSelectedDate) ? ' reg-col-selected' : '';
                    $href  = BASE_URL . '/modules/admin/attendance/view.php?class_session_id='
                           . e($classSessionId) . '&date=' . e($d);
                ?>
                    <th class="reg-date reg-col<?php echo $selCls; ?>" data-ci="<?php echo $ci; ?>">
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
            <?php foreach ($regStudents as $st): $sid = (int)$st['id'];
                // A student who has left the class (unenrolled) or been deactivated can't be
                // marked until they rejoin/reactivate — their row is read-only, matching the
                // server guard in cell-save.php. Existing records still show for reference.
                $stActiveMember = !empty($st['is_active_member']);
                $stLockLabel = '';
                if (!$stActiveMember) {
                    $stLockLabel = (($st['status'] ?? '') !== 'ACTIVE') ? 'Inactive' : 'Unenrolled';
                }
            ?>
                <tr<?php echo $stActiveMember ? '' : ' class="reg-row-locked"'; ?>>
                    <td class="reg-name">
                        <span class="nm"><?php echo e($st['full_name']); ?></span>
                        <span class="cd"><?php echo e($st['student_code']); ?></span>
                        <?php if (isset($creditByStudent[$sid])): $regBal = $creditByStudent[$sid]; ?>
                            <span class="reg-credit-badge<?php echo $regBal <= 0 ? ' reg-credit-badge-zero' : ''; ?>" title="Credit balance for <?php echo e($studentLevelName[$sid] ?? 'this student\'s level'); ?>">
                                <?php echo $regBal; ?> credit<?php echo $regBal === 1 ? '' : 's'; ?>
                            </span>
                        <?php endif; ?>
                        <?php if ($canTakeAttendance): ?>
                            <button type="button" class="reg-level-badge<?php echo isset($studentLevelName[$sid]) ? '' : ' reg-level-unset'; ?>"
                                    data-student="<?php echo $sid; ?>" title="Tap to assign or change this student's level">
                                <?php echo isset($studentLevelName[$sid]) ? e($studentLevelName[$sid]) : 'No level'; ?>
                            </button>
                            <select class="reg-level-sel" data-student="<?php echo $sid; ?>"
                                    data-old-level-id="<?php echo $studentLevelId[$sid] ?? ''; ?>"
                                    data-old-level-label="<?php echo isset($studentLevelId[$sid]) ? e($studentLevelName[$sid] ?? '') : ''; ?>"
                                    data-old-balance="<?php echo (int)($creditByStudent[$sid] ?? 0); ?>"
                                    data-old-price-low="<?php echo (isset($studentLevelId[$sid]) && isset($levelPricesLow[$studentLevelId[$sid]])) ? e($levelPricesLow[$studentLevelId[$sid]]) : ''; ?>"
                                    data-old-price-high="<?php echo (isset($studentLevelId[$sid]) && isset($levelPricesHigh[$studentLevelId[$sid]])) ? e($levelPricesHigh[$studentLevelId[$sid]]) : ''; ?>"
                                    hidden>
                                <option value="">— Choose level —</option>
                                <?php $regCurProg = null; foreach ($levelOptions as $lo):
                                    if ($lo['programme_name'] !== $regCurProg):
                                        if ($regCurProg !== null) echo '</optgroup>';
                                        $regCurProg = $lo['programme_name'];
                                        echo '<optgroup label="' . e($regCurProg) . '">';
                                    endif;
                                ?>
                                    <option value="<?php echo (int)$lo['id']; ?>"
                                            data-price-low="<?php echo isset($levelPricesLow[(int)$lo['id']]) ? e($levelPricesLow[(int)$lo['id']]) : ''; ?>"
                                            data-price-high="<?php echo isset($levelPricesHigh[(int)$lo['id']]) ? e($levelPricesHigh[(int)$lo['id']]) : ''; ?>"
                                            data-label="<?php echo e($lo['programme_name'] . ' · ' . $lo['level_name']); ?>"
                                            <?php echo (isset($studentLevelId[$sid]) && $studentLevelId[$sid] === (int)$lo['id']) ? 'selected' : ''; ?>>
                                        <?php echo e($lo['level_name']); ?>
                                    </option>
                                <?php endforeach; if ($regCurProg !== null) echo '</optgroup>'; ?>
                            </select>
                        <?php elseif (isset($studentLevelName[$sid])): ?>
                            <span class="reg-level-badge reg-level-readonly"><?php echo e($studentLevelName[$sid]); ?></span>
                        <?php endif; ?>
                        <?php if ($stLockLabel !== ''): ?>
                            <span class="reg-lock-badge" title="This student has left or been deactivated, so attendance can't be taken until they rejoin."><?php echo e($stLockLabel); ?></span>
                        <?php endif; ?>
                    </td>
                    <?php foreach ($regDates as $ci => $col):
                        $d = $col['date'];
                        $selCls = ($regSelectedDate !== null && $d === $regSelectedDate) ? ' reg-col-selected' : '';

                        // Not held / not enrolled cells are never editable — but a date that
                        // also has a makeup scheduled on it (same-day replacement) stays takeable,
                        // so the replacement flag wins over "not held" for cell rendering.
                        if ($col['is_cancelled'] && !$col['is_replacement']) {
                            echo '<td class="reg-cell reg-col reg-notheld' . $selCls . '" data-ci="' . $ci . '" title="Not held — '
                                . e(session_cancellation_label($col['cancel_reason'])) . '">—</td>';
                            continue;
                        }
                        $enrolledOnDate = !empty($register['enrolled'][$sid][$d]);
                        $cell    = $register['cells'][$sid][$d] ?? null;
                        $hasMark = $cell !== null;

                        // Outside this student's enrollment on this date:
                        //   • no mark  → disabled cell (they simply weren't in the class then)
                        //   • has mark → show the recorded status read-only. Covers a student who
                        //     attended and then left the class the same day: the attendance they
                        //     earned stays visible even though they're no longer enrolled.
                        if (!$enrolledOnDate && !$hasMark) {
                            echo '<td class="reg-cell reg-col reg-na' . $selCls . '" data-ci="' . $ci . '" title="No booking for this date">–</td>';
                            continue;
                        }

                        $cur      = $cell['status']  ?? 'UNMARKED';
                        $remark   = $cell['remarks'] ?? '';
                        $colorCls = $cur === 'UNMARKED' ? '' : ($regCell[$cur][1] ?? '');

                        // Read-only when: no permission, inactive class, the student isn't a current
                        // active member, OR the mark lies outside their enrollment on this date
                        // (a historical record shown for reference, never editable).
                        if (!$canTakeAttendance || !$classActive || !$stActiveMember || !$enrolledOnDate) {
                            if ($cur === 'UNMARKED') {
                                $gapTitle = $stActiveMember ? 'Booked but not marked' : 'Cannot mark — student is deactivated';
                                echo '<td class="reg-cell reg-col reg-gap' . $selCls . '" data-ci="' . $ci . '" title="' . e($gapTitle) . '">·</td>';
                            } else {
                                $t = $cur . ($remark !== '' ? ' — ' . $remark : '')
                                   . ($enrolledOnDate ? '' : ' — recorded without a booking on record');
                                $outCls = $enrolledOnDate ? '' : ' reg-outside';
                                echo '<td class="reg-cell reg-col ' . $colorCls . $selCls . $outCls . '" data-ci="' . $ci . '" title="' . e($t) . '">' . e($regCell[$cur][0]) . '</td>';
                            }
                            continue;
                        }

                        $titleAttr = $st['full_name'] . ' · ' . $d . ($remark !== '' ? ' — ' . $remark : '');
                        ?>
                        <td class="reg-cell reg-col reg-edit <?php echo $colorCls . $selCls; ?>" data-ci="<?php echo $ci; ?>">
                            <select class="reg-sel" data-student="<?php echo $sid; ?>"
                                    data-date="<?php echo e($d); ?>" data-prev="<?php echo e($cur); ?>"
                                    aria-label="<?php echo e($titleAttr); ?>" title="<?php echo e($titleAttr); ?>">
                                <?php foreach ($regOptions as $val => $lab): ?>
                                    <option value="<?php echo $val; ?>" <?php echo $cur === $val ? 'selected' : ''; ?>><?php echo e($lab); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" class="reg-remove-btn" data-student="<?php echo $sid; ?>"
                                    data-date="<?php echo e($d); ?>"
                                    title="Remove <?php echo e($st['full_name']); ?> from <?php echo e($d); ?> only">&times;</button>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <script>window.LEVEL_PROMOTE_CAN_CONVERT = <?php echo $canConvertCredits ? 'true' : 'false'; ?>;</script>
    <script src="<?php echo BASE_URL; ?>/assets/js/level-promote.js"></script>
    <script>
    (function () {
        if (window.__regInit) { return; }   // bind once even if the partial is included twice
        window.__regInit = true;

        var SAVE_URL   = '<?php echo BASE_URL; ?>/modules/admin/attendance/cell-save.php';
        var REMOVE_URL = '<?php echo BASE_URL; ?>/modules/admin/attendance/cancel-booking.php';
        var CSRF       = '<?php echo e(csrf_token()); ?>';
        var COLOR    = { PRESENT:'reg-present', ABSENT:'reg-absent', LATE:'reg-late', MC:'reg-mc', HOLIDAY:'reg-holiday' };
        var ALL      = ['reg-present', 'reg-absent', 'reg-late', 'reg-mc', 'reg-holiday'];

        function recolor(td, status) {
            ALL.forEach(function (c) { td.classList.remove(c); });
            if (COLOR[status]) { td.classList.add(COLOR[status]); }
        }

        var regToastEl = document.getElementById('regToast');
        var regToastTimer = null;
        function showToast(msg) {
            if (!regToastEl) { return; }
            regToastEl.textContent = msg;
            regToastEl.classList.add('reg-toast-show');
            clearTimeout(regToastTimer);
            regToastTimer = setTimeout(function () {
                regToastEl.classList.remove('reg-toast-show');
            }, 3500);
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

                        if (typeof d.credit_balance === 'number') {
                            var row = td.closest('tr');
                            var badge = row ? row.querySelector('.reg-credit-badge') : null;
                            if (badge) {
                                badge.textContent = d.credit_balance + ' credit' + (d.credit_balance === 1 ? '' : 's');
                                badge.classList.toggle('reg-credit-badge-zero', d.credit_balance <= 0);
                            }
                        }
                    } else {
                        sel.value = prev;
                        showToast((d && d.error) ? d.error : 'Could not save attendance.');
                    }
                })
                .catch(function () {
                    sel.disabled = false;
                    sel.value = prev;
                    showToast('Network error — attendance not saved.');
                });
        });

        document.addEventListener('click', function (e) {
            var btn = e.target.closest('.reg-remove-btn');
            if (!btn) { return; }

            var student = btn.getAttribute('data-student');
            var date    = btn.getAttribute('data-date');
            var table   = btn.closest('table');

            if (!window.confirm('Remove this student from ' + date + '? This only affects this date — they can still be booked for others.')) {
                return;
            }

            var body = new FormData();
            body.append('csrf_token', CSRF);
            body.append('class_session_id', table.getAttribute('data-session'));
            body.append('student_id', student);
            body.append('date', date);

            btn.disabled = true;
            fetch(REMOVE_URL, { method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unexpected server response.' }; }); })
                .then(function (d) {
                    if (d && d.ok) {
                        window.location.reload();
                    } else {
                        btn.disabled = false;
                        showToast((d && d.error) ? d.error : 'Could not remove student.');
                    }
                })
                .catch(function () {
                    btn.disabled = false;
                    showToast('Network error — could not remove student.');
                });
        });

        // Level badge: tap to swap in the picker; picking a level saves immediately.
        document.addEventListener('click', function (e) {
            var badge = e.target.closest('.reg-level-badge:not(.reg-level-readonly)');
            if (!badge) { return; }
            var sel = badge.parentElement.querySelector('.reg-level-sel[data-student="' + badge.getAttribute('data-student') + '"]');
            if (!sel) { return; }
            badge.hidden = true;
            sel.hidden = false;
            sel.focus();
        });

        document.addEventListener('change', function (e) {
            var sel = e.target;
            if (!sel.classList || !sel.classList.contains('reg-level-sel')) { return; }
            if (!sel.value) { return; }

            var badge   = sel.parentElement.querySelector('.reg-level-badge[data-student="' + sel.getAttribute('data-student') + '"]');
            var levelId = sel.value;

            window.levelPromoteConfirm(sel).then(function (choice) {
                if (!choice) {
                    sel.value = sel.getAttribute('data-old-level-id') || '';
                    sel.hidden = true;
                    if (badge) { badge.hidden = false; }
                    return;
                }

                var body = new FormData();
                body.append('csrf_token', CSRF);
                body.append('class_session_id', sel.closest('table').getAttribute('data-session'));
                body.append('student_id', sel.getAttribute('data-student'));
                body.append('level_id', levelId);
                if (choice.convert) {
                    body.append('convert', '1');
                    body.append('price_basis', choice.priceBasis || 'low');
                }

                sel.disabled = true;
                fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/promote-level.php', {
                    method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                })
                    .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                    .then(function (d) {
                        sel.disabled = false;
                        sel.hidden = true;
                        if (badge) { badge.hidden = false; }
                        if (d && d.ok) {
                            if (badge) {
                                badge.textContent = d.level_name;
                                badge.classList.remove('reg-level-unset');
                            }
                            var row   = sel.closest('tr');
                            var cbadge = row ? row.querySelector('.reg-credit-badge') : null;
                            if (cbadge && typeof d.credit_balance === 'number') {
                                cbadge.textContent = d.credit_balance + ' credit' + (d.credit_balance === 1 ? '' : 's');
                                cbadge.classList.toggle('reg-credit-badge-zero', d.credit_balance <= 0);
                            }
                            if (d.owed > 0) {
                                showToast('Level saved — invoice created for RM' + d.owed.toFixed(2) + '.');
                            }
                        } else {
                            showToast((d && d.error) ? d.error : 'Could not save level.');
                        }
                    })
                    .catch(function () {
                        sel.disabled = false;
                        sel.hidden = true;
                        if (badge) { badge.hidden = false; }
                        showToast('Network error — level not saved.');
                    });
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
