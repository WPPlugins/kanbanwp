/**
 * KanbanWP Import / Export screen: download the selected board's JSON export.
 *
 * Data comes from wp_localize_script as window.kanbanwpImport.
 */
(function () {
	var data = window.kanbanwpImport || {};
	var btn = document.getElementById('kanbanwp-export-btn');
	if (!btn || !data.exportUrl) {
		return;
	}
	btn.addEventListener('click', function () {
		var id = document.getElementById('kanbanwp-export-board').value;
		var base = data.exportUrl;
		window.location.href = base + encodeURIComponent(id)
			+ (base.indexOf('?') === -1 ? '?' : '&') + '_wpnonce=' + encodeURIComponent(data.nonce || '');
	});
})();
