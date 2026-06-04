<?php /* Loads Tom Select and upgrades any <select class="js-searchable"> into a searchable dropdown. */ ?>
<link href="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/css/tom-select.min.css" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/tom-select@2.3.1/dist/js/tom-select.complete.min.js"></script>
<script>
(function () {
    function initSearchableSelects() {
        if (typeof TomSelect === 'undefined') return;
        document.querySelectorAll('select.js-searchable:not(.tomselected)').forEach(function (el) {
            new TomSelect(el, {
                create: false,
                allowEmptyOption: true,
                maxOptions: null,
                sortField: { field: 'text', direction: 'asc' }
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSearchableSelects);
    } else {
        initSearchableSelects();
    }
})();
</script>
