/**
 * KanbanWP Settings screen: show the base URL field for the custom AI
 * provider, and run the "Test connection" check.
 *
 * Data comes from wp_localize_script as window.kanbanwpSettings.
 */
(function () {
	var data = window.kanbanwpSettings || {};
	var sel = document.getElementById('ai_provider');
	var row = document.getElementById('kwp-ai-base-url-row');
	if (sel && row) {
		sel.addEventListener('change', function () {
			row.style.display = sel.value === 'custom' ? '' : 'none';
		});
	}
	var btn = document.getElementById('kwp-ai-test');
	var out = document.getElementById('kwp-ai-test-result');
	if (!sel || !btn || !out) {
		return;
	}
	btn.addEventListener('click', function () {
		var fd = new FormData();
		fd.append('action', 'kanbanwp_ai_test');
		fd.append('nonce', data.nonce || '');
		fd.append('provider', sel.value);
		fd.append('api_key', document.getElementById('ai_api_key').value);
		fd.append('model', document.getElementById('ai_model').value);
		fd.append('base_url', document.getElementById('ai_base_url').value);
		btn.disabled = true;
		out.style.color = '';
		out.textContent = data.testing || '';
		fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd })
			.then(function (r) { return r.json(); })
			.then(function (j) {
				var ok = j && j.success;
				out.style.color = ok ? '#00a32a' : '#d63638';
				out.textContent = (ok ? '✓ ' : '✗ ') + ((j && j.data && j.data.message) || '');
			})
			.catch(function () {
				out.style.color = '#d63638';
				out.textContent = '✗ ' + (data.requestFailed || '');
			})
			.then(function () { btn.disabled = false; });
	});
})();
