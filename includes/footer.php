<?php
// Mini topbar avatar for the logged-in user. Computed here — the only shared
// include that runs after each page's (duplicated) topbar — and injected into
// every "Welcome, …" block via JS, so all pages show it without per-page markup.
$topbarAvatarHtml = '';
if (!empty($_SESSION['user_id'])) {
    try {
        require_once __DIR__ . '/../config/database.php';
        $avPdo  = (new Database())->connect();
        $avFile = get_user_avatar($avPdo, (int)$_SESSION['user_id']); // null if none/table missing
        $topbarAvatarHtml = render_avatar($avFile, $_SESSION['full_name'] ?? 'User', 'avatar-xs');
    } catch (Throwable $e) {
        $topbarAvatarHtml = '';
    }
}
?>
    <footer class="footer">
        &copy; <?php echo date('Y'); ?> Mandarin EDU Portal. All rights reserved.
    </footer>
</main>

</div>

<?php
// Tom Select is a CDN stylesheet + script, so it used to cost every page in the
// portal a third-party round trip — and it visibly re-skinned the dropdown a
// beat after the page had already painted. Opt in instead: a page that wants a
// searchable <select> sets $needsSearchableSelect = true before including this
// footer, and marks the select with class="js-searchable".
if (!empty($needsSearchableSelect)) {
    require_once __DIR__ . '/select-search.php';
}
?>

<script>
// Phones: tables turn into one card per row (style.css, max-width 768px) and
// each cell shows its column name from data-label. Most tables only name their
// columns in <thead>, so copy those names onto the cells here, and mark empty
// cells so a phone can hide them (e.g. days with no class in a timetable).
(function () {
    document.querySelectorAll('table').forEach(function (table) {
        var head = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (!head) return;
        var labels = [];
        Array.prototype.forEach.call(head.cells, function (th) {
            var text = th.textContent.replace(/\s+/g, ' ').trim();
            for (var i = 0; i < (th.colSpan || 1); i++) labels.push(text);
        });
        Array.prototype.forEach.call(table.tBodies, function (body) {
            Array.prototype.forEach.call(body.rows, function (row) {
                var col = 0;
                Array.prototype.forEach.call(row.cells, function (cell) {
                    var span = cell.colSpan || 1;
                    if (cell.tagName === 'TD' && span === 1 && !cell.hasAttribute('data-label') && labels[col] !== undefined) {
                        cell.setAttribute('data-label', labels[col]);
                    }
                    if (cell.tagName === 'TD' && cell.textContent.trim() === '' && !cell.querySelector('input, select, button, a, img, svg, form')) {
                        cell.classList.add('is-blank');
                    }
                    col += span;
                });
            });
        });
    });
})();
</script>

<?php if ($topbarAvatarHtml !== ''): ?>
<script>
(function () {
    var avatar = <?php echo json_encode($topbarAvatarHtml); ?>;
    document.querySelectorAll('.user-info').forEach(function (el) {
        if (el.textContent.indexOf('Welcome') === -1) return; // only the "Welcome, …" topbars
        if (el.querySelector('.avatar')) return;              // idempotent
        var tmp = document.createElement('span');
        tmp.innerHTML = avatar;
        if (tmp.firstChild) el.insertBefore(tmp.firstChild, el.firstChild);
    });
})();
</script>
<?php endif; ?>

</body>
</html>
