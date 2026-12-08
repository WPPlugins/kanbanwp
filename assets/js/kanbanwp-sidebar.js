/**
 * KanbanWP — Block editor sidebar.
 *
 * Shows the KanbanWP task linked to the current post (via
 * GET /kanbanwp/v1/post/{id}/task), with "Create task from post" and
 * "Open board" actions.
 */
(function (wp) {
	'use strict';

	if (!wp || !wp.plugins || !wp.data || !wp.element || !wp.components || !wp.apiFetch || !wp.i18n) {
		return;
	}

	// wp.editor has the panel since WP 6.6; wp.editPost's copy is deprecated there.
	var PluginDocumentSettingPanel = (wp.editor && wp.editor.PluginDocumentSettingPanel) ||
		(wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!PluginDocumentSettingPanel) {
		return;
	}

	var registerPlugin = wp.plugins.registerPlugin;
	var useSelect = wp.data.useSelect;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var createElement = wp.element.createElement;
	var Button = wp.components.Button;
	var SelectControl = wp.components.SelectControl;
	var Spinner = wp.components.Spinner;
	var Notice = wp.components.Notice;
	var __ = wp.i18n.__;

	function api(path, options) {
		options = options || {};
		var cfg = window.kanbanwpSidebar || {};
		var headers = { 'X-WP-Nonce': cfg.nonce || '' };
		if (options.method && options.method !== 'GET') {
			headers['Content-Type'] = 'application/json';
		}
		return wp.apiFetch({
			path: '/kanbanwp/v1' + path,
			method: options.method || 'GET',
			headers: headers,
			data: options.data || undefined,
		});
	}

	function KanbanPanel() {
		var postId = useSelect(function (select) {
			return select('core/editor').getCurrentPostId();
		}, []);
		var cfg = window.kanbanwpSidebar || {};
		var boards = cfg.boards || [];

		var state = useState({ loading: true, linked: false, task: null, error: '' });
		var s = state[0], setState = state[1];
		var boardState = useState(boards.length ? String(boards[0].id) : '');
		var boardId = boardState[0], setBoardId = boardState[1];
		var busyState = useState(false);
		var busy = busyState[0], setBusy = busyState[1];

		useEffect(function () {
			if (!postId) {
				return;
			}
			setState({ loading: true, linked: false, task: null, error: '' });
			api('/post/' + postId + '/task')
				.then(function (res) {
					setState({ loading: false, linked: !!res.linked, task: res, error: '' });
				})
				.catch(function () {
					setState({ loading: false, linked: false, task: null, error: __('Could not load KanbanWP data.', 'kanbanwp') });
				});
		}, [postId]);

		function createTask() {
			if (!boardId || busy) {
				return;
			}
			setBusy(true);
			api('/post/' + postId + '/create-task', { method: 'POST', data: { board_id: parseInt(boardId, 10) } })
				.then(function (res) {
					setBusy(false);
					setState({
						loading: false,
						linked: true,
						task: { linked: true, task_id: res.task_id, board_id: res.board_id, board_url: res.board_url },
						error: '',
					});
				})
				.catch(function (err) {
					setBusy(false);
					var msg = (err && err.message) || __('Could not create the task.', 'kanbanwp');
					setState({ loading: false, linked: false, task: null, error: msg });
				});
		}

		var children = [];
		if (s.loading) {
			children.push(createElement(Spinner, { key: 'spinner' }));
		} else if (s.error) {
			children.push(createElement(Notice, { key: 'err', status: 'warning', isDismissible: false }, s.error));
		} else if (s.linked && s.task) {
			children.push(
				createElement('p', { key: 't' },
					createElement('strong', null, __('Linked task:', 'kanbanwp') + ' '),
					s.task.title || ('#' + s.task.task_id)
				)
			);
			if (s.task.board_url) {
				children.push(
					createElement('p', { key: 'b' },
						createElement(Button, { variant: 'secondary', href: s.task.board_url, target: '_blank', rel: 'noreferrer' },
							__('Open board', 'kanbanwp')
						)
					)
				);
			}
		} else if (boards.length) {
			children.push(
				createElement(SelectControl, {
					key: 'board',
					label: __('Board', 'kanbanwp'),
					value: boardId,
					options: boards.map(function (b) { return { label: b.title, value: String(b.id) }; }),
					onChange: setBoardId,
				})
			);
			children.push(
				createElement(Button, { key: 'create', variant: 'primary', onClick: createTask, disabled: busy },
					busy ? __('Creating…', 'kanbanwp') : __('Create task from post', 'kanbanwp')
				)
			);
		} else {
			children.push(createElement('p', { key: 'none' }, __('No editable boards available.', 'kanbanwp')));
		}

		return createElement(
			PluginDocumentSettingPanel,
			{ name: 'kanbanwp-task', title: __('KanbanWP', 'kanbanwp'), className: 'kanbanwp-sidebar-panel' },
			children
		);
	}

	registerPlugin('kanbanwp-task-sidebar', { render: KanbanPanel });
})(window.wp);
