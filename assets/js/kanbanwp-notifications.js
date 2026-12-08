/**
 * KanbanWP — Admin-bar bell polling.
 *
 * Polls GET /kanbanwp/v1/notifications?seen=0&limit=5 every 60 seconds and
 * updates the unread badge in the admin bar.
 */
(function () {
	'use strict';

	var cfg = window.kanbanwpNotifications || {};
	if (!cfg.restUrl || !cfg.nonce) {
		return;
	}

	function updateBadge(unread) {
		var badges = document.querySelectorAll('.kanbanwp-bell-count');
		badges.forEach(function (badge) {
			badge.textContent = String(unread);
			badge.setAttribute('data-count', String(unread));
			badge.style.display = unread > 0 ? '' : 'none';
		});
	}

	// With plain permalinks the REST base is "?rest_route=...", so a path's own "?" must become "&".
	function restJoin(base, path) {
		return base.indexOf('?') === -1 ? base + path : base + path.replace('?', '&');
	}

	function poll() {
		var url = restJoin(cfg.restUrl, '/notifications?seen=0&limit=5');
		fetch(url, {
			method: 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce },
		})
			.then(function (res) {
				if (!res.ok) {
					throw new Error('http ' + res.status);
				}
				return res.json();
			})
			.then(function (data) {
				if (data && typeof data.unread !== 'undefined') {
					updateBadge(parseInt(data.unread, 10) || 0);
				}
			})
			.catch(function () {
				/* Silent: keep the last known badge state. */
			});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () {
			setInterval(poll, 60000);
		});
	} else {
		setInterval(poll, 60000);
	}
})();
