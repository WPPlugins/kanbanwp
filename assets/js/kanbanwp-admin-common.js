/**
 * KanbanWP admin screens: small behaviours set by data attributes, so the
 * PHP output needs no inline event handlers.
 *
 *  - data-kanbanwp-confirm="Question?" on a link or button asks first.
 *  - data-kanbanwp-select on a text input selects its text on click.
 *  - data-kanbanwp-autosubmit on a select submits its form on change.
 */
(function () {
	'use strict';

	document.addEventListener('click', function (e) {
		var target = e.target;
		if (!target || !target.closest) {
			return;
		}
		var ask = target.closest('[data-kanbanwp-confirm]');
		if (ask && !window.confirm(ask.getAttribute('data-kanbanwp-confirm') || '')) {
			e.preventDefault();
			return;
		}
		var field = target.closest('[data-kanbanwp-select]');
		if (field && typeof field.select === 'function') {
			field.select();
		}
	});

	document.addEventListener('change', function (e) {
		var el = e.target;
		if (el && el.hasAttribute && el.hasAttribute('data-kanbanwp-autosubmit') && el.form) {
			el.form.submit();
		}
	});
})();
