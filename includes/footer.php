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
