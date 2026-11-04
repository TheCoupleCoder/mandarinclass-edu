/*
 * Location-checked clock in / out for teachers.
 *
 *   rdClock(action, classSessionId, date) -> Promise<json|null>
 *     action is 'in' or 'out'. Resolves with the server's reply on success,
 *     or null if the teacher closed the sheet.
 *
 * Flow, shown as three animated steps in a bottom sheet:
 *   1. Map      — the map opens straight away on the branch and its radius.
 *   2. Location — a radar pulse runs while the device location is read; the
 *                 map then glides to fit teacher + branch, the teacher's pin
 *                 drops in and a dashed line draws to the branch with the
 *                 distance counting up.
 *   3. Check in — only enabled inside the radius. On success an animated tick
 *                 confirms the recorded time before the sheet closes.
 *
 * An online class (or an admin) needs no location and is posted straight away.
 * The distance shown here is a courtesy: the server repeats the check and is
 * the only one that decides. Needs redesign.js (rdPost) loaded first.
 * Respects prefers-reduced-motion (see redesign.css).
 */
(function () {
    var CLOCK = (window.RD_BASE_URL || '') + '/modules/teacher/clock.php';
    var LEAFLET_CSS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
    var LEAFLET_JS = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
    var FALLBACK_CENTER = [3.139, 101.6869]; // Kuala Lumpur, until a position is known
    var leafletPromise = null;

    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    function loadLeaflet() {
        if (window.L) { return Promise.resolve(window.L); }
        if (leafletPromise) { return leafletPromise; }
        leafletPromise = new Promise(function (resolve, reject) {
            var css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = LEAFLET_CSS;
            css.integrity = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
            css.crossOrigin = '';
            document.head.appendChild(css);
            var js = document.createElement('script');
            js.src = LEAFLET_JS;
            js.integrity = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
            js.crossOrigin = '';
            js.onload = function () { resolve(window.L); };
            js.onerror = function () { leafletPromise = null; reject(new Error('map')); };
            document.head.appendChild(js);
        });
        return leafletPromise;
    }

    function distanceM(lat1, lng1, lat2, lng2) {
        var r = 6371000, toRad = Math.PI / 180;
        var dLat = (lat2 - lat1) * toRad, dLng = (lng2 - lng1) * toRad;
        var a = Math.pow(Math.sin(dLat / 2), 2) + Math.cos(lat1 * toRad) * Math.cos(lat2 * toRad) * Math.pow(Math.sin(dLng / 2), 2);
        return 2 * r * Math.asin(Math.min(1, Math.sqrt(a)));
    }
    function fmtDist(m) { return m < 1000 ? Math.round(m) + ' m' : (m / 1000).toFixed(1) + ' km'; }
    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
    }
    function wait(ms) { return new Promise(function (r) { setTimeout(r, reduceMotion ? 0 : ms); }); }
    /** "19:55" -> "7:55 pm". */
    function to12h(hhmm) {
        var m = /^(\d{1,2}):(\d{2})/.exec(hhmm || '');
        if (!m) { return ''; }
        var h = +m[1];
        return (h % 12 || 12) + ':' + m[2] + (h < 12 ? ' am' : ' pm');
    }
    /** 125 -> "2 h 5 min", 40 -> "40 min". */
    function fmtMins(m) {
        var h = Math.floor(m / 60), r = m % 60;
        return h ? h + ' h' + (r ? ' ' + r + ' min' : '') : r + ' min';
    }

    function locate() {
        return new Promise(function (resolve, reject) {
            if (!navigator.geolocation) { reject({ code: 'UNSUPPORTED' }); return; }
            navigator.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 });
        });
    }

    function geoErrorText(err) {
        if (err && err.code === 1) {
            return 'Location access is blocked. Allow location for this site in your browser settings (tap the lock icon by the address), then press Try again.';
        }
        if (err && err.code === 3) { return 'Finding your location took too long. Move near a window or outside and press Try again.'; }
        if (err && err.code === 'UNSUPPORTED') { return 'This browser cannot share its location. Use the phone\'s normal browser (Chrome or Safari).'; }
        return 'Could not read your location. Check that location / GPS is on, then press Try again.';
    }

    /** Counts el's text from 0 to metres over ~700 ms. */
    function countUp(el, metres) {
        if (reduceMotion) { el.textContent = fmtDist(metres); return; }
        var start = null, dur = 700;
        function frame(ts) {
            if (start === null) { start = ts; }
            var p = Math.min(1, (ts - start) / dur);
            var eased = 1 - Math.pow(1 - p, 3);
            el.textContent = fmtDist(metres * eased);
            if (p < 1) { requestAnimationFrame(frame); }
        }
        requestAnimationFrame(frame);
    }

    window.rdClock = function (action, sessionId, date, extra) {
        // action 'set' = a teacher editing their times: same sheet, but the
        // location is recorded, not enforced (allowed from anywhere).
        var isEdit = action === 'set';
        var verb = isEdit ? 'Save change' : action === 'out' ? 'Check out' : 'Check in';
        var past = isEdit ? 'Change saved' : action === 'out' ? 'Checked out' : 'Checked in';
        var base = { class_session_id: sessionId, date: date };
        var fields = extra || {}; // check_in / check_out (HH:MM) for an edit

        return rdPost(CLOCK, Object.assign({ action: 'context' }, base)).then(function (ctx) {
            if (!ctx.ok) { rdToast(ctx.error || 'Could not start.'); return null; }
            if (!(isEdit ? ctx.needs_location_edit : ctx.needs_location)) {
                return rdPost(CLOCK, Object.assign({ action: action }, base, fields)).then(function (r) {
                    if (!r.ok) { rdToast(r.error || 'Could not save.'); return null; }
                    return r;
                });
            }
            return openSheet(ctx);
        });

        function openSheet(ctx) {
            return new Promise(function (resolve) {
                var b = ctx.branch;
                var wrap = document.createElement('div');
                wrap.className = 'rd-geo-backdrop';
                wrap.innerHTML =
                    '<div class="rd-geo-sheet" role="dialog" aria-modal="true" aria-labelledby="rdGeoTitle">' +
                        '<div class="rd-geo-head"><div>' +
                            '<div class="rd-h2" id="rdGeoTitle">' + esc(verb) + '</div>' +
                            '<div class="rd-muted">' + esc(ctx.class_name) + (b.name ? ' · ' + esc(b.name) : '') + '</div>' +
                        '</div><button type="button" class="rd-geo-close" aria-label="Close">×</button></div>' +
                        '<ol class="rd-geo-steps" aria-label="Progress">' +
                            '<li data-step="1"><span class="n">1</span>Map</li>' +
                            '<li data-step="2"><span class="n">2</span>Your location</li>' +
                            '<li data-step="3"><span class="n">3</span>' + esc(verb) + '</li>' +
                        '</ol>' +
                        (isEdit
                            ? '<div class="rd-geo-shift"><span class="rd-geo-shift-dot" aria-hidden="true"></span>New times: <strong>' +
                              esc(to12h(fields.check_in) || '—') + ' – ' + esc(to12h(fields.check_out) || '—') + '</strong></div>'
                            : action === 'out' && ctx.checked_in_at
                            ? '<div class="rd-geo-shift"><span class="rd-geo-shift-dot" aria-hidden="true"></span>Checked in ' + esc(ctx.checked_in_at) +
                              (ctx.minutes_so_far > 0 ? ' · <strong>' + esc(fmtMins(ctx.minutes_so_far)) + ' so far</strong>' : '') + '</div>'
                            : '') +
                        '<div class="rd-geo-mapwrap">' +
                            '<div class="rd-geo-map"></div>' +
                            '<div class="rd-geo-radar" hidden aria-hidden="true"><span></span><span></span><span></span><i></i></div>' +
                            '<div class="rd-geo-distance" hidden><span class="js-dist">0 m</span><small>from ' + esc(b.name || 'the branch') + '</small></div>' +
                            '<div class="rd-geo-done" hidden aria-live="polite">' +
                                '<svg viewBox="0 0 52 52" aria-hidden="true"><circle cx="26" cy="26" r="24"/><path d="M14 27 l8 8 l16 -17"/></svg>' +
                                '<div class="rd-geo-done-title"></div><div class="rd-geo-done-sub"></div>' +
                            '</div>' +
                        '</div>' +
                        '<div class="rd-geo-legend">' +
                            '<span><span class="rd-geo-dot" style="background:#2563eb"></span>You</span>' +
                            (b.has_geo ? '<span><span class="rd-geo-dot" style="background:#8b451e"></span>' + esc(b.name) + ' (within ' + b.radius + ' m)</span>' : '') +
                        '</div>' +
                        '<div class="rd-geo-status is-wait" aria-live="polite">Opening the map…</div>' +
                        '<div class="rd-geo-actions">' +
                            '<button type="button" class="rd-btn rd-btn-green js-geo-go" disabled>' + esc(verb) + '</button>' +
                            '<button type="button" class="rd-btn rd-btn-ghost js-geo-retry" hidden>Try again</button>' +
                        '</div>' +
                        '<div class="rd-muted rd-small" style="margin-top:10px;">' + (isEdit
                            ? 'Your current location is saved with this change for the office. You can save it from anywhere.'
                            : 'Your location is checked only when you check in or out, and saved with that record for the office.') + '</div>' +
                    '</div>';
                document.body.appendChild(wrap);
                requestAnimationFrame(function () { wrap.classList.add('is-open'); });

                var sheet = wrap.querySelector('.rd-geo-sheet');
                var mapEl = wrap.querySelector('.rd-geo-map');
                var radar = wrap.querySelector('.rd-geo-radar');
                var distBox = wrap.querySelector('.rd-geo-distance');
                var distEl = wrap.querySelector('.js-dist');
                var doneEl = wrap.querySelector('.rd-geo-done');
                var statusEl = wrap.querySelector('.rd-geo-status');
                var goBtn = wrap.querySelector('.js-geo-go');
                var retryBtn = wrap.querySelector('.js-geo-retry');
                var L = null, map = null, youLayer = null, fix = null, done = false, runId = 0;

                function close(result) {
                    if (done) { return; }
                    done = true;
                    document.removeEventListener('keydown', onKey);
                    wrap.classList.remove('is-open');
                    setTimeout(function () {
                        if (map) { map.remove(); }
                        wrap.remove();
                        resolve(result);
                    }, reduceMotion ? 0 : 220);
                }
                function onKey(e) { if (e.key === 'Escape') { close(null); } }
                document.addEventListener('keydown', onKey);
                wrap.querySelector('.rd-geo-close').addEventListener('click', function () { close(null); });
                wrap.addEventListener('click', function (e) { if (e.target === wrap) { close(null); } });

                function setStep(n) {
                    wrap.querySelectorAll('.rd-geo-steps li').forEach(function (li) {
                        var s = +li.getAttribute('data-step');
                        li.classList.toggle('is-done', s < n);
                        li.classList.toggle('is-active', s === n);
                    });
                }
                function setStatus(kind, text) {
                    statusEl.className = 'rd-geo-status is-' + kind;
                    statusEl.textContent = text;
                    if (kind === 'bad' && !reduceMotion) {
                        statusEl.classList.remove('is-shake');
                        void statusEl.offsetWidth; // restart the animation
                        statusEl.classList.add('is-shake');
                    }
                }

                /* ── Step 1: the map, centred on the branch ────────────────── */
                function openMap() {
                    setStep(1);
                    return loadLeaflet().then(function (lib) {
                        L = lib;
                        map = L.map(mapEl, { zoomControl: true, attributionControl: true, zoomAnimation: !reduceMotion, fadeAnimation: !reduceMotion });
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19, attribution: '&copy; OpenStreetMap contributors'
                        }).addTo(map);
                        if (b.has_geo) {
                            L.circle([b.lat, b.lng], { radius: b.radius, color: '#8b451e', weight: 2, fillOpacity: 0.12, className: 'rd-geo-zone' }).addTo(map);
                            L.marker([b.lat, b.lng], {
                                icon: L.divIcon({ className: 'rd-geo-pin rd-geo-pin-branch', html: '<span></span>', iconSize: [22, 22], iconAnchor: [11, 11] }),
                                keyboard: false
                            }).addTo(map).bindTooltip(b.name);
                            map.setView([b.lat, b.lng], 17);
                        } else {
                            map.setView(FALLBACK_CENTER, 11);
                        }
                        setTimeout(function () { if (map) { map.invalidateSize(); } }, 60);
                    }).catch(function () {
                        mapEl.classList.add('is-loading');
                        mapEl.textContent = 'The map could not load — your location can still be checked.';
                    });
                }

                /* ── Step 2: read the location (radar), then show it ───────── */
                function run() {
                    var id = ++runId;
                    goBtn.disabled = true;
                    goBtn.classList.remove('is-ready');
                    retryBtn.hidden = true;
                    distBox.hidden = true;
                    fix = null;
                    setStep(2);
                    setStatus('wait', 'Finding your location…');
                    radar.hidden = false;

                    // A short minimum keeps the radar readable when the fix is instant.
                    Promise.all([locate(), wait(1400)]).then(function (res) {
                        if (id !== runId || done) { return; }
                        var pos = res[0];
                        var lat = pos.coords.latitude, lng = pos.coords.longitude, acc = pos.coords.accuracy || 0;
                        fix = { latitude: lat, longitude: lng, accuracy: acc };
                        radar.hidden = true;
                        setStatus('wait', 'Location found — measuring the distance…');
                        showYou(lat, lng, acc).then(function () {
                            if (id !== runId || done) { return; }
                            retryBtn.hidden = false;
                            judge(lat, lng, acc);
                        });
                    }).catch(function (err) {
                        if (id !== runId || done) { return; }
                        radar.hidden = true;
                        retryBtn.hidden = false;
                        setStatus('bad', geoErrorText(err));
                    });
                }

                function showYou(lat, lng, acc) {
                    if (!map || !L) { return Promise.resolve(); }
                    if (youLayer) { youLayer.remove(); }
                    var layers = [
                        L.circle([lat, lng], { radius: Math.max(acc, 5), color: '#2563eb', weight: 1, fillOpacity: 0.08 }),
                        L.marker([lat, lng], {
                            icon: L.divIcon({ className: 'rd-geo-pin rd-geo-pin-you', html: '<span></span>', iconSize: [22, 22], iconAnchor: [11, 11] }),
                            keyboard: false
                        }).bindTooltip('You')
                    ];
                    if (b.has_geo) {
                        layers.push(L.polyline([[lat, lng], [b.lat, b.lng]], { color: '#5a4334', weight: 2, dashArray: '6 6', className: 'rd-geo-line' }));
                    }
                    youLayer = L.layerGroup(layers).addTo(map);

                    var bounds = b.has_geo ? L.latLngBounds([[lat, lng], [b.lat, b.lng]]) : L.latLngBounds([[lat, lng], [lat, lng]]);
                    if (reduceMotion) {
                        if (b.has_geo) { map.fitBounds(bounds, { padding: [48, 48], maxZoom: 18 }); } else { map.setView([lat, lng], 17); }
                        return Promise.resolve();
                    }
                    return new Promise(function (r) {
                        map.once('moveend', function () { r(); });
                        if (b.has_geo) { map.flyToBounds(bounds, { padding: [48, 48], maxZoom: 18, duration: 1.1 }); }
                        else { map.flyTo([lat, lng], 17, { duration: 1.1 }); }
                        setTimeout(r, 1600); // in case moveend never fires (no movement needed)
                    });
                }

                /* ── Step 3: decide, then allow the check in ───────────────── */
                function judge(lat, lng, acc) {
                    if (isEdit) {
                        // Record only: show where they are, never block.
                        setStep(3);
                        if (b.has_geo) {
                            var de = distanceM(lat, lng, b.lat, b.lng);
                            distBox.hidden = false;
                            distBox.classList.toggle('is-far', de > b.radius);
                            countUp(distEl, de);
                            setStatus(de <= b.radius ? 'ok' : 'warn', (de <= b.radius ? '✓ You are at ' + b.name + '. ' : 'You are ' + fmtDist(de) + ' from ' + b.name + '. ')
                                + 'This location will be saved with your change.');
                        } else {
                            setStatus('warn', 'Location found (±' + Math.round(acc) + ' m). It will be saved with your change.');
                        }
                        ready();
                        return;
                    }
                    if (acc > ctx.max_accuracy) {
                        setStatus('warn', 'Your location is only accurate to ±' + Math.round(acc) + ' m. Turn on precise location / GPS, move near a window, and press Try again.');
                        return;
                    }
                    if (!b.has_geo) {
                        setStep(3);
                        setStatus('warn', 'This branch\'s location has not been set yet, so the distance can\'t be checked. Your location will still be saved.');
                        ready();
                        return;
                    }
                    var d = distanceM(lat, lng, b.lat, b.lng);
                    distBox.hidden = false;
                    distBox.classList.toggle('is-far', d > b.radius);
                    countUp(distEl, d);
                    if (d <= b.radius) {
                        setStep(3);
                        setStatus('ok', '✓ You are at ' + b.name + ' (' + fmtDist(d) + ' away). You can ' + verb.toLowerCase() + ' now.');
                        ready();
                    } else {
                        setStatus('bad', 'You are ' + fmtDist(d) + ' from ' + b.name + '. You need to be within ' + b.radius + ' m to ' + verb.toLowerCase() + '.');
                    }
                }
                function ready() {
                    goBtn.disabled = false;
                    goBtn.classList.add('is-ready');
                    goBtn.focus({ preventScroll: true });
                }

                function celebrate(r) {
                    var at = isEdit ? '' : to12h(action === 'out' ? r.check_out : r.check_in);
                    doneEl.querySelector('.rd-geo-done-title').textContent = past + (at ? ' at ' + at : '');
                    doneEl.querySelector('.rd-geo-done-sub').textContent = (action === 'out' || isEdit) && r.hours ? r.hours + ' recorded' : ctx.class_name;
                    doneEl.hidden = false;
                    wrap.querySelectorAll('.rd-geo-steps li').forEach(function (li) { li.classList.add('is-done'); li.classList.remove('is-active'); });
                    setStatus('ok', r.message);
                    goBtn.hidden = true;
                    retryBtn.hidden = true;
                    setTimeout(function () { close(r); }, reduceMotion ? 900 : 1700);
                }

                retryBtn.addEventListener('click', run);
                goBtn.addEventListener('click', function () {
                    if (!fix) { return; }
                    goBtn.disabled = true;
                    goBtn.classList.remove('is-ready');
                    goBtn.textContent = 'Saving…';
                    rdPost(CLOCK, Object.assign({ action: action }, base, fields, fix)).then(function (r) {
                        if (r.ok) { celebrate(r); return; }
                        goBtn.textContent = verb;
                        setStatus('bad', r.error || 'Could not save.');
                        retryBtn.hidden = false;
                    });
                });

                // Map first, then the location check.
                openMap().then(function () { return wait(500); }).then(function () { if (!done) { run(); } });
                sheet.setAttribute('tabindex', '-1');
                sheet.focus({ preventScroll: true });
            });
        }
    };
})();
