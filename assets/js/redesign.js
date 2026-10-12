/*
 * Shared helpers for the redesigned teacher/admin screens.
 *   rdPost(url, data)        -> Promise<json>   POST with CSRF + X-Requested-With
 *   rdToast(text, undoFn?)   -> shows the bottom toast, optional Undo button
 *   rdReloadSoon(ms)         -> reloads the page after a short pause
 */
(function () {
    function csrf() { return window.CSRF_TOKEN || ''; }

    window.rdPost = function (url, data) {
        var body = new FormData();
        body.append('csrf_token', csrf());
        Object.keys(data || {}).forEach(function (k) {
            var v = data[k];
            if (Array.isArray(v)) { v.forEach(function (x) { body.append(k + '[]', x); }); }
            else if (v !== undefined && v !== null) { body.append(k, v); }
        });
        return fetch(url, {
            method: 'POST', body: body, credentials: 'same-origin',
            headers: { 'X-Requested-With': 'fetch' }
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false, error: 'Unexpected response (' + r.status + ').' }; });
        }).catch(function () { return { ok: false, error: 'Network error — nothing was saved.' }; });
    };

    var toastEl = null, toastTimer = null;
    function ensureToast() {
        if (toastEl) { return toastEl; }
        toastEl = document.createElement('div');
        toastEl.className = 'rd-toast';
        toastEl.setAttribute('role', 'status');
        toastEl.hidden = true;
        toastEl.innerHTML = '<span class="rd-toast-text"></span><span class="rd-toast-btns"></span>';
        document.body.appendChild(toastEl);
        return toastEl;
    }

    window.rdToast = function (text, undoFn, keep) {
        var el = ensureToast();
        el.querySelector('.rd-toast-text').textContent = text;
        var btns = el.querySelector('.rd-toast-btns');
        btns.innerHTML = '';
        if (typeof undoFn === 'function') {
            var u = document.createElement('button');
            u.type = 'button'; u.textContent = 'Undo';
            u.addEventListener('click', function () { el.hidden = true; undoFn(); });
            btns.appendChild(u);
        }
        var c = document.createElement('button');
        c.type = 'button'; c.textContent = 'Close';
        c.addEventListener('click', function () { el.hidden = true; });
        btns.appendChild(c);
        el.hidden = false;
        clearTimeout(toastTimer);
        if (!keep) { toastTimer = setTimeout(function () { el.hidden = true; }, typeof undoFn === 'function' ? 9000 : 5000); }
    };

    window.rdReloadSoon = function (ms) { setTimeout(function () { window.location.reload(); }, ms || 700); };

    // Show a toast passed through the URL (?rd_msg=...) after a redirect, then tidy the URL.
    document.addEventListener('DOMContentLoaded', function () {
        var p = new URLSearchParams(window.location.search);
        var m = p.get('rd_msg');
        if (m) {
            window.rdToast(m);
            p.delete('rd_msg');
            var q = p.toString();
            history.replaceState(null, '', window.location.pathname + (q ? '?' + q : '') + window.location.hash);
        }
    });
})();
