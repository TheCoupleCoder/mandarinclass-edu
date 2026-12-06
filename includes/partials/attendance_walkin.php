<?php
/**
 * Walk-in / replacement search: book any active student into this occurrence
 * ($classSessionId on $regSelectedDate) via book-student.php, then reload.
 * Used by the one-day attendance section and the register below it.
 */
?>
                <div class="att-walkin">
                    <label style="font-weight:700;font-size:14.5px;">Add a student for <?php echo e(date('D, j M Y', strtotime($regSelectedDate))); ?></label>
                    <p class="muted-text" style="margin:2px 0 8px;">
                        Students aren't locked into a fixed weekly roster — click the box to pick from this branch's students, or type a name or code, then tap a student to book them into this class session.
                    </p>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                        <div style="position:relative;min-width:240px;flex:1 1 320px;max-width:420px;">
                            <input type="text" id="walkInSearch" class="filter-input" style="width:100%;"
                                   placeholder="Click to choose, or search by name or code..." autocomplete="off">
                            <div id="walkInResults" style="display:none;position:absolute;z-index:20;top:100%;left:0;right:0;
                                 background:var(--card-bg);border:1px solid var(--border);border-radius:8px;margin-top:4px;
                                 max-height:260px;overflow-y:auto;box-shadow:0 6px 18px rgba(0,0,0,.12);"></div>
                        </div>
                        <span id="walkInStatus" class="muted-text"></span>
                    </div>
                </div>
                <script>
                (function () {
                    var searchInput = document.getElementById('walkInSearch');
                    var results     = document.getElementById('walkInResults');
                    var status      = document.getElementById('walkInStatus');
                    if (!searchInput || !results) { return; }

                    var debounceTimer = null;
                    var currentQuery  = 0;
                    var currentItems  = [];
                    var activeIndex   = -1;
                    var busy          = false;

                    function hideResults() {
                        results.style.display = 'none';
                        results.innerHTML = '';
                        currentItems = [];
                        activeIndex = -1;
                    }

                    function highlight() {
                        Array.prototype.forEach.call(results.querySelectorAll('[data-pick]'), function (row, i) {
                            row.style.background = (i === activeIndex) ? 'var(--page-bg)' : '';
                        });
                    }

                    function addStudent(s) {
                        if (busy) { return; }
                        busy = true;
                        searchInput.disabled = true;
                        status.textContent = 'Adding ' + s.full_name + '...';
                        hideResults();

                        var body = new FormData();
                        body.append('csrf_token', '<?php echo e(csrf_token()); ?>');
                        body.append('class_session_id', '<?php echo e($classSessionId); ?>');
                        body.append('date', '<?php echo e($regSelectedDate); ?>');
                        body.append('student_code', s.student_code);

                        fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/book-student.php', {
                            method: 'POST', body: body, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
                            .then(function (d) {
                                if (d && d.ok) {
                                    status.textContent = 'Added ' + d.student_name + ' — reloading...';
                                    setTimeout(function () { window.location.reload(); }, 500);
                                } else {
                                    busy = false;
                                    searchInput.disabled = false;
                                    searchInput.value = '';
                                    searchInput.focus();
                                    status.textContent = (d && d.error) || 'Could not add student.';
                                }
                            })
                            .catch(function () {
                                busy = false;
                                searchInput.disabled = false;
                                status.textContent = 'Network error — student not added.';
                            });
                    }

                    function renderResults(items, heading) {
                        currentItems = items;
                        activeIndex = -1;
                        results.innerHTML = '';
                        if (!items.length) {
                            results.style.display = 'none';
                            return;
                        }
                        if (heading) {
                            var head = document.createElement('div');
                            head.textContent = heading;
                            head.style.cssText = 'padding:8px 12px;font-size:12px;color:var(--text-muted);border-bottom:1px solid var(--border);';
                            results.appendChild(head);
                        }
                        items.forEach(function (s, i) {
                            var row  = document.createElement('div');
                            row.style.cssText = 'padding:10px 12px;cursor:pointer;';
                            row.setAttribute('data-pick', '1');
                            var name = document.createElement('span');
                            name.textContent = s.full_name;
                            name.style.fontWeight = '700';
                            var code = document.createElement('span');
                            code.textContent = ' ' + s.student_code;
                            code.style.cssText = 'color:var(--text-muted);font-size:12px;';
                            row.appendChild(name);
                            row.appendChild(code);
                            row.addEventListener('mouseenter', function () { activeIndex = i; highlight(); });
                            row.addEventListener('click', function () { addStudent(s); });
                            results.appendChild(row);
                        });
                        results.style.display = 'block';
                    }

                    // Empty box clicked: list this branch's students to choose from,
                    // so a class with nobody booked can still be recorded.
                    var browseItems = null;
                    function showBrowse() {
                        if (busy || searchInput.value.trim().length >= 2) { return; }
                        if (browseItems) { renderResults(browseItems, 'Students at this branch — or type to search'); return; }
                        var myQuery = ++currentQuery;
                        fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/search-students.php?class_session_id=<?php echo (int)$classSessionId; ?>', {
                            headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json().catch(function () { return []; }); })
                            .then(function (items) {
                                if (myQuery !== currentQuery) { return; }
                                browseItems = items;
                                if (!items.length) { status.textContent = 'No active students at this branch — type a name or code to search.'; }
                                renderResults(items, 'Students at this branch — or type to search');
                            })
                            .catch(function () { hideResults(); });
                    }
                    searchInput.addEventListener('focus', showBrowse);
                    searchInput.addEventListener('click', showBrowse);

                    searchInput.addEventListener('input', function () {
                        status.textContent = '';
                        var q = searchInput.value.trim();
                        clearTimeout(debounceTimer);
                        if (q.length < 2) { ++currentQuery; hideResults(); showBrowse(); return; }
                        debounceTimer = setTimeout(function () {
                            var myQuery = ++currentQuery;
                            fetch('<?php echo BASE_URL; ?>/modules/admin/attendance/search-students.php?q=' + encodeURIComponent(q), {
                                headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin'
                            })
                                .then(function (r) { return r.json().catch(function () { return []; }); })
                                .then(function (items) {
                                    if (myQuery !== currentQuery) { return; } // a newer keystroke already superseded this
                                    renderResults(items);
                                })
                                .catch(function () { hideResults(); });
                        }, 250);
                    });

                    // Arrow keys move through results, Enter books the highlighted one (or the
                    // only match) — lets a teacher add a student without touching the mouse.
                    searchInput.addEventListener('keydown', function (e) {
                        if (!currentItems.length) { return; }
                        if (e.key === 'ArrowDown') {
                            e.preventDefault();
                            activeIndex = Math.min(activeIndex + 1, currentItems.length - 1);
                            highlight();
                        } else if (e.key === 'ArrowUp') {
                            e.preventDefault();
                            activeIndex = Math.max(activeIndex - 1, 0);
                            highlight();
                        } else if (e.key === 'Enter') {
                            e.preventDefault();
                            var pick = activeIndex >= 0 ? currentItems[activeIndex]
                                     : (currentItems.length === 1 ? currentItems[0] : null);
                            if (pick) { addStudent(pick); }
                        } else if (e.key === 'Escape') {
                            hideResults();
                        }
                    });

                    document.addEventListener('click', function (e) {
                        if (e.target !== searchInput && !results.contains(e.target)) { hideResults(); }
                    });
                })();
                </script>
            