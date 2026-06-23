/*
 * Shared behaviour for the class create/edit forms (admin & teacher).
 * Used by modules/{admin,teacher}/classes/create.php and edit.php.
 *
 * - toggleOnlineFields(): show/hide the online-only fields based on Class Type.
 *   No-ops on the edit forms (no #class_mode element there).
 * - addSessionRow()/removeSessionRow(): clone/remove a weekly-session row.
 *   Wired via inline onchange/onclick in the markup, so these stay global.
 */
function toggleOnlineFields() {
    var modeEl = document.getElementById('class_mode');
    if (!modeEl) {
        return; // edit forms don't expose the type selector
    }
    var isOnline = modeEl.value === 'ONLINE';
    var fields = document.getElementById('online-fields');
    var hint   = document.getElementById('sessions-hint');
    if (fields) fields.style.display = isOnline ? '' : 'none';
    if (hint)   hint.style.display   = isOnline ? '' : 'none';
    var cap = document.querySelector('#online-fields input[name="capacity"]');
    if (cap) cap.required = isOnline;
}

function addSessionRow() {
    var wrapper = document.getElementById('session-wrapper');
    if (!wrapper) return;
    var newRow = wrapper.querySelector('.session-row').cloneNode(true);
    newRow.querySelectorAll('select, input').forEach(function (field) {
        field.value = '';
    });
    wrapper.appendChild(newRow);
}

function removeSessionRow(button) {
    var wrapper = document.getElementById('session-wrapper');
    if (!wrapper) return;
    if (wrapper.querySelectorAll('.session-row').length <= 1) {
        alert('At least one session is required.');
        return;
    }
    button.closest('.session-row').remove();
}

document.addEventListener('DOMContentLoaded', toggleOnlineFields);
