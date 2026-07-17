/*
 * Shared "promote student level" confirmation popup with optional credit
 * conversion. Used by modules/account/profile.php (.level-assign-sel) and
 * includes/partials/attendance_register.php (.reg-level-sel).
 *
 * Call window.levelPromoteConfirm(selectEl) right after a level <select>
 * changes, before saving. Resolves to:
 *   null                                    - user cancelled; caller should revert the select, nothing saved
 *   { convert: false }                      - promote only, credits stay at the old level
 *   { convert: true, priceBasis: 'low'|'high' } - promote AND carry the old balance over 1:1 to
 *                                                  the new level (the server independently
 *                                                  recomputes any owed amount from the chosen
 *                                                  price tier and creates the invoice — this
 *                                                  only signals "yes, proceed, using this basis")
 *
 * The credit COUNT never changes on conversion — only which level it sits at.
 * A level can have several active packages at different price_per_class; when
 * either side has more than one tier, the popup lets the admin choose whether
 * the calculation uses each level's lowest or highest active price (applied
 * to both sides together, so the comparison stays consistent) and shows the
 * arithmetic live as that choice changes.
 *
 * If the new level costs more per class (at the chosen basis), the price gap
 * is billed as an invoice and there is NO "promote without converting" escape
 * hatch once that's on the table (Cancel is the only alternative) — otherwise
 * a student could dodge the price gap just by declining. A cheaper new level,
 * or an unknown price on either side, blocks conversion outright (but
 * promoting without converting is still offered in those two cases).
 *
 * Reads these data-* attributes (set server-side by the pages above):
 *   select: data-old-level-id, data-old-level-label, data-old-balance,
 *           data-old-price-low, data-old-price-high
 *   option: data-price-low, data-price-high, data-label
 * and window.LEVEL_PROMOTE_CAN_CONVERT (bool), declared before this script.
 *
 * If there's nothing to decide (no permission, no prior level, same level,
 * zero/negative balance), resolves immediately without showing the popup —
 * same as the direct-promote behaviour from before this feature existed.
 */
(function () {
    var STYLE_ID   = 'level-promote-style';
    var OVERLAY_ID = 'level-promote-overlay';

    function ensureStyle() {
        if (document.getElementById(STYLE_ID)) { return; }
        var style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent =
            '.level-promote-overlay { position: fixed; inset: 0; background: rgba(20,12,6,.5);' +
            ' display: flex; align-items: center; justify-content: center; z-index: 1100; padding: 16px; }' +
            '.level-promote-overlay[hidden] { display: none; }' +
            '.level-promote-modal { background: var(--bg-card, #fff); border-radius: 14px; width: 100%; max-width: 460px;' +
            ' max-height: 85vh; display: flex; flex-direction: column; box-shadow: 0 12px 40px rgba(0,0,0,.25); }' +
            '.level-promote-header { display: flex; align-items: center; justify-content: space-between;' +
            ' padding: 16px 18px; border-bottom: 1px solid var(--border-light, #eee); }' +
            '.level-promote-header h3 { margin: 0; font-size: 16px; }' +
            '.level-promote-close { background: none; border: none; font-size: 22px; line-height: 1; cursor: pointer;' +
            ' color: var(--text-muted, #888); padding: 0 4px; }' +
            '.level-promote-body { padding: 16px 18px; overflow-y: auto; font-size: 14px; }' +
            '.level-promote-summary { margin: 0 0 4px; line-height: 1.5; }' +
            '.level-promote-basis { margin: 12px 0; display: flex; flex-direction: column; gap: 6px; }' +
            '.level-promote-basis-label { font-size: 12px; font-weight: 700; text-transform: uppercase;' +
            ' letter-spacing: .3px; color: var(--text-muted, #888); }' +
            '.level-promote-basis-opts { display: flex; gap: 14px; flex-wrap: wrap; }' +
            '.level-promote-basis-opts label { display: flex; align-items: center; gap: 6px; font-weight: 600; cursor: pointer; }' +
            '.level-promote-calc { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px;' +
            ' background: var(--page-bg, #f7f3ee); border-radius: 8px; padding: 8px 10px; margin: 8px 0 0; }' +
            '.level-promote-warning { font-size: 12.5px; color: #b00020; background: #ffe4e4; border-radius: 8px;' +
            ' padding: 8px 10px; margin: 10px 0 0; }' +
            '.level-promote-footer { display: flex; justify-content: flex-end; gap: 10px; flex-wrap: wrap;' +
            ' padding: 14px 18px; border-top: 1px solid var(--border-light, #eee); }' +
            '.level-promote-cancel, .level-promote-secondary { background: none; border: none;' +
            ' color: var(--text-muted, #888); cursor: pointer; font: inherit; }' +
            '.level-promote-secondary { text-decoration: underline; }';
        document.head.appendChild(style);
    }

    function buildOverlay() {
        var overlay = document.getElementById(OVERLAY_ID);
        if (overlay) { return overlay; }

        ensureStyle();
        overlay = document.createElement('div');
        overlay.id = OVERLAY_ID;
        overlay.className = 'level-promote-overlay';
        overlay.hidden = true;
        overlay.innerHTML =
            '<div class="level-promote-modal" role="dialog" aria-modal="true" aria-labelledby="level-promote-title">' +
                '<div class="level-promote-header">' +
                    '<h3 id="level-promote-title">Promote level</h3>' +
                    '<button type="button" class="level-promote-close" aria-label="Close">&times;</button>' +
                '</div>' +
                '<div class="level-promote-body">' +
                    '<p class="level-promote-summary"></p>' +
                    '<div class="level-promote-basis" hidden>' +
                        '<span class="level-promote-basis-label">Price tier to use</span>' +
                        '<div class="level-promote-basis-opts">' +
                            '<label><input type="radio" name="level-promote-basis" value="low"> Lowest active price</label>' +
                            '<label><input type="radio" name="level-promote-basis" value="high"> Highest active price</label>' +
                        '</div>' +
                    '</div>' +
                    '<p class="level-promote-calc" hidden></p>' +
                    '<p class="level-promote-warning" hidden></p>' +
                '</div>' +
                '<div class="level-promote-footer"></div>' +
            '</div>';
        document.body.appendChild(overlay);
        return overlay;
    }

    /** oldPrice/newPrice already resolved to the chosen basis. */
    function classify(oldBalance, oldPrice, newPrice) {
        if (oldPrice === null || newPrice === null) {
            return { case: 'unknown' };
        }
        if (newPrice < oldPrice) {
            return { case: 'cheaper' };
        }
        if (newPrice === oldPrice) {
            return { case: 'free' };
        }
        var owed = Math.round(oldBalance * (newPrice - oldPrice) * 100) / 100;
        return { case: 'owed', owed: owed };
    }

    function fmt(n) { return (n < 0 ? '-RM' : 'RM') + Math.abs(n).toFixed(2); }

    function openModal(ctx) {
        var overlay     = buildOverlay();
        var summary     = overlay.querySelector('.level-promote-summary');
        var basisBox    = overlay.querySelector('.level-promote-basis');
        var basisRadios = overlay.querySelectorAll('input[name="level-promote-basis"]');
        var calcEl      = overlay.querySelector('.level-promote-calc');
        var warnEl      = overlay.querySelector('.level-promote-warning');
        var footer      = overlay.querySelector('.level-promote-footer');
        var closeBtn    = overlay.querySelector('.level-promote-close');

        var plural = ctx.oldBalance === 1 ? '' : 's';
        var hasBasisChoice = (ctx.oldLow !== ctx.oldHigh) || (ctx.newLow !== ctx.newHigh);
        basisBox.hidden = !hasBasisChoice;

        return new Promise(function (resolve) {
            function close(value) {
                overlay.hidden = true;
                closeBtn.onclick = null;
                resolve(value);
            }

            function addButton(label, className, value) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = className;
                btn.textContent = label;
                btn.onclick = function () { close(value); };
                footer.appendChild(btn);
                return btn;
            }

            function render(basis) {
                var oldPrice = basis === 'high' ? ctx.oldHigh : ctx.oldLow;
                var newPrice = basis === 'high' ? ctx.newHigh : ctx.newLow;
                var result = classify(ctx.oldBalance, oldPrice, newPrice);

                summary.textContent = ctx.oldLabel + ' has ' + ctx.oldBalance + ' credit' + plural + '. Promoting to ' + ctx.newLabel + '.';
                footer.innerHTML = '';
                warnEl.hidden = true;
                calcEl.hidden = true;

                if (result.case === 'unknown') {
                    warnEl.hidden = false;
                    warnEl.textContent = 'No active package price found for ' + (oldPrice === null ? ctx.oldLabel : ctx.newLabel) +
                        ' — credits can’t be converted without knowing both prices.';
                    addButton('Cancel', 'level-promote-cancel', null);
                    addButton('Promote without converting', 'primary-btn', { convert: false });
                    return;
                }

                var diff = Math.round((newPrice - oldPrice) * ctx.oldBalance * 100) / 100;
                calcEl.hidden = false;
                calcEl.textContent = ctx.oldBalance + ' credit' + plural + ' × (' + fmt(newPrice) + ' − ' + fmt(oldPrice) + ') = ' + fmt(diff);

                if (result.case === 'cheaper') {
                    warnEl.hidden = false;
                    warnEl.textContent = ctx.newLabel + ' is cheaper than ' + ctx.oldLabel + ' at this price tier — credits can’t be converted to a lower-priced level.';
                    addButton('Cancel', 'level-promote-cancel', null);
                    addButton('Promote without converting', 'primary-btn', { convert: false });
                } else if (result.case === 'free') {
                    summary.textContent += ' Same price at this tier — all ' + ctx.oldBalance + ' credit' + plural + ' move over at no extra cost.';
                    addButton('Cancel', 'level-promote-cancel', null);
                    addButton('Promote without converting', 'level-promote-secondary', { convert: false });
                    addButton('Convert credits', 'primary-btn', { convert: true, priceBasis: basis });
                } else {
                    summary.textContent += ' ' + ctx.newLabel + ' costs more per class at this tier — converting will create an invoice.';
                    warnEl.hidden = false;
                    warnEl.textContent = 'This level can only be promoted to by paying the price difference on the existing credits.';
                    addButton('Cancel', 'level-promote-cancel', null);
                    addButton('Convert & create invoice for ' + fmt(result.owed), 'primary-btn', { convert: true, priceBasis: basis });
                }
            }

            var defaultBasis = 'low';
            basisRadios.forEach(function (r) {
                r.checked = (r.value === defaultBasis);
                r.onchange = function () { if (r.checked) { render(r.value); } };
            });

            render(defaultBasis);
            overlay.hidden = false;
            closeBtn.onclick = function () { close(null); };
        });
    }

    window.levelPromoteConfirm = function (sel) {
        var opt = sel.options[sel.selectedIndex];
        if (!opt || !sel.value) {
            return Promise.resolve({ convert: false });
        }

        var newLevelId = sel.value;
        var newLow  = opt.getAttribute('data-price-low');
        var newHigh = opt.getAttribute('data-price-high');
        newLow  = newLow  ? parseFloat(newLow)  : null;
        newHigh = newHigh ? parseFloat(newHigh) : null;
        var newLabel = opt.getAttribute('data-label') || opt.textContent.trim();

        var oldLevelId = sel.getAttribute('data-old-level-id') || '';
        var oldBalance = parseInt(sel.getAttribute('data-old-balance') || '0', 10) || 0;
        var oldLow  = sel.getAttribute('data-old-price-low');
        var oldHigh = sel.getAttribute('data-old-price-high');
        oldLow  = oldLow  ? parseFloat(oldLow)  : null;
        oldHigh = oldHigh ? parseFloat(oldHigh) : null;
        var oldLabel = sel.getAttribute('data-old-level-label') || 'the current level';

        var canConvert = !!window.LEVEL_PROMOTE_CAN_CONVERT;

        // Nothing to decide - promote straight away, same as before this feature existed.
        if (!canConvert || !oldLevelId || oldLevelId === String(newLevelId) || oldBalance <= 0) {
            return Promise.resolve({ convert: false });
        }

        return openModal({
            oldLabel: oldLabel, oldBalance: oldBalance, oldLow: oldLow, oldHigh: oldHigh,
            newLabel: newLabel, newLow: newLow, newHigh: newHigh
        });
    };
})();
