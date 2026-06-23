/*
 * Shared behaviour for the package create/edit forms.
 * Used by modules/admin/packages/create.php and edit.php.
 *
 * recalcMonthly(): live monthly price = class count × price per class.
 * Wired via inline oninput on the two number fields, so it stays global.
 */
function recalcMonthly() {
    var ccEl  = document.getElementById('class_count');
    var ppcEl = document.getElementById('price_per_class');
    var out   = document.getElementById('monthly_preview');
    if (!ccEl || !ppcEl || !out) {
        return; // form not rendered (e.g. the "no levels yet" empty state)
    }
    var cc  = parseFloat(ccEl.value) || 0;
    var ppc = parseFloat(ppcEl.value) || 0;
    out.textContent = (cc * ppc).toFixed(2);
}

document.addEventListener('DOMContentLoaded', recalcMonthly);
