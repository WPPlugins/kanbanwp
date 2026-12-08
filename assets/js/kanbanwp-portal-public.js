/**
 * KanbanWP — Public read-only board snapshot.
 *
 * Renders a simple read-only kanban board from
 * GET /kanbanwp/v1/portal/board/{id}?token=. This is the public-token path;
 * logged-in users get the full board app instead (see class-kanbanwp-portal.php).
 */
(function () {
	'use strict';

	var cfg = window.kanbanwpPortalPublic || {};
	var container = document.getElementById('kanbanwp-public-board');
	if (!container || !cfg.restUrl || !cfg.boardId || !cfg.token) {
		return;
	}

	// Styles are in assets/css/kanbanwp-public.css, enqueued by PHP.

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = s == null ? '' : String(s);
		return d.innerHTML;
	}

	function labelName(id, labels) {
		for (var i = 0; i < labels.length; i++) {
			if (String(labels[i].id) === String(id)) {
				return labels[i];
			}
		}
		return null;
	}

	function render(data) {
		var stages = data.stages || [];
		var tasks = data.tasks || [];
		var labels = data.labels || [];

		stages.sort(function (a, b) { return (a.position || 0) - (b.position || 0); });

		var html = '<h2>' + esc(data.board && data.board.name) + '</h2>';
		if (data.board && data.board.description) {
			html += '<p>' + esc(data.board.description) + '</p>';
		}
		html += '<div class="kwp-pub-board">';
		stages.forEach(function (stage) {
			html += '<div class="kwp-pub-col"><h3>' + esc(stage.name) + '</h3>';
			tasks.forEach(function (task) {
				if (String(task.stage_id) !== String(stage.id)) {
					return;
				}
				html += '<div class="kwp-pub-card"><p class="t">' + esc(task.title) + '</p><div class="m">';
				if (task.priority && task.priority !== 'normal') {
					html += '<span class="kwp-pub-prio ' + esc(task.priority) + '">' + esc(task.priority) + '</span>';
				}
				(task.labels || []).forEach(function (lid) {
					var l = labelName(lid, labels);
					if (l) {
						html += '<span class="kwp-pub-label">' + esc(l.name) + '</span>';
					}
				});
				if (task.due_date) {
					html += '<span>' + esc(task.due_date.substring(0, 10)) + '</span>';
				}
				html += '</div></div>';
			});
			html += '</div>';
		});
		html += '</div>';
		container.innerHTML = html;
	}

	container.innerHTML = '<p>' + esc(cfg.loading || 'Loading…') + '</p>';
	// With plain permalinks the REST base is "?rest_route=...", so the query starts with "&".
	var sep = cfg.restUrl.indexOf('?') === -1 ? '?' : '&';
	fetch(cfg.restUrl + '/portal/board/' + encodeURIComponent(cfg.boardId) + sep + 'token=' + encodeURIComponent(cfg.token), {
		method: 'GET',
		credentials: 'omit',
	})
		.then(function (res) {
			if (!res.ok) {
				throw new Error('http ' + res.status);
			}
			return res.json();
		})
		.then(render)
		.catch(function () {
			container.innerHTML = '<p>' + esc(cfg.error || 'Could not load this board.') + '</p>';
		});
})();
