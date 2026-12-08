/**
 * KanbanWP Board App — vanilla JS single-page board.
 *
 * Boot: window.KanbanWPApp.init(el, config)
 * config: { boardId, currentUserId, currentUserName, canManage, readOnly,
 *           canUpload, gmtOffset, aiEnabled, view? }
 * restUrl, ajaxUrl, adminUrl and nonce always come from window.kanbanwpTrusted
 * (printed by PHP before this file), never from config.
 * Builders that inject the board HTML later can call window.KanbanWP.boot().
 */
(function () {
	'use strict';

	/* ------------------------------------------------------------------ */
	/* i18n                                                                */
	/* ------------------------------------------------------------------ */

	// Strings go through wp.i18n, so WordPress loads their translations
	// (wp_set_script_translations). Without wp.i18n they stay English.
	var wpI18n = (window.wp && window.wp.i18n) ? window.wp.i18n : {};
	var __ = wpI18n.__ ? wpI18n.__ : function (s) { return s; };
	var _n = wpI18n._n ? wpI18n._n : function (single, plural, n) { return n === 1 ? single : plural; };
	var sprintf = wpI18n.sprintf ? wpI18n.sprintf : function (format) {
		var args = arguments;
		var next = 1;
		return String(format).replace(/%(?:(\d+)\$)?[sd]/g, function (m, pos) {
			return String(args[pos ? parseInt(pos, 10) : next++]);
		});
	};
	var STRINGS = {
		loading: __('Loading board…', 'kanbanwp'),
		loadError: __('Could not load the board. Please refresh and try again.', 'kanbanwp'),
		kanban: __('Kanban', 'kanbanwp'),
		list: __('List', 'kanbanwp'),
		table: __('Table', 'kanbanwp'),
		calendar: __('Calendar', 'kanbanwp'),
		timeline: __('Timeline', 'kanbanwp'),
		myTasks: __('My Tasks', 'kanbanwp'),
		myTasksNote: __('Tasks assigned to you on this board.', 'kanbanwp'),
		search: __('Search tasks…', 'kanbanwp'),
		assignee: __('Assignee', 'kanbanwp'),
		allAssignees: __('All assignees', 'kanbanwp'),
		unassigned: __('Unassigned', 'kanbanwp'),
		label: __('Label', 'kanbanwp'),
		allLabels: __('All labels', 'kanbanwp'),
		priority: __('Priority', 'kanbanwp'),
		allPriorities: __('All priorities', 'kanbanwp'),
		due: __('Due', 'kanbanwp'),
		anyTime: __('Any time', 'kanbanwp'),
		overdue: __('Overdue', 'kanbanwp'),
		dueToday: __('Due today', 'kanbanwp'),
		dueWeek: __('Due this week', 'kanbanwp'),
		savedViews: __('Saved views', 'kanbanwp'),
		saveView: __('Save current view', 'kanbanwp'),
		viewName: __('View name', 'kanbanwp'),
		save: __('Save', 'kanbanwp'),
		cancel: __('Cancel', 'kanbanwp'),
		delete: __('Delete', 'kanbanwp'),
		shared: __('Shared', 'kanbanwp'),
		applyView: __('Apply', 'kanbanwp'),
		noViews: __('No saved views yet.', 'kanbanwp'),
		addTask: __('Add task', 'kanbanwp'),
		taskTitle: __('Task title…', 'kanbanwp'),
		add: __('Add', 'kanbanwp'),
		renameBoard: __('Rename board', 'kanbanwp'),
		boardRenamed: __('Board renamed.', 'kanbanwp'),
		archiveBoard: __('Archive board', 'kanbanwp'),
		unarchiveBoard: __('Unarchive board', 'kanbanwp'),
		archiveBoardConfirm: __('Archive this board? It will be hidden from the board list.', 'kanbanwp'),
		boardArchived: __('Board archived.', 'kanbanwp'),
		members: __('Members', 'kanbanwp'),
		manageMembers: __('Manage members', 'kanbanwp'),
		addMember: __('Add member', 'kanbanwp'),
		userIdOrEmail: __('User ID or email', 'kanbanwp'),
		role: __('Role', 'kanbanwp'),
		roleAdmin: __('Admin', 'kanbanwp'),
		roleMember: __('Member', 'kanbanwp'),
		roleClient: __('Client (comments, no internal items)', 'kanbanwp'),
		roleViewer: __('Viewer', 'kanbanwp'),
		remove: __('Remove', 'kanbanwp'),
		removeMemberConfirm: __('Remove this member from the board?', 'kanbanwp'),
		labels: __('Labels', 'kanbanwp'),
		manageLabels: __('Manage labels', 'kanbanwp'),
		newLabel: __('New label', 'kanbanwp'),
		labelName: __('Label name', 'kanbanwp'),
		color: __('Color', 'kanbanwp'),
		create: __('Create', 'kanbanwp'),
		noLabels: __('No labels yet.', 'kanbanwp'),
		favorite: __('Favorite', 'kanbanwp'),
		unfavorite: __('Unfavorite', 'kanbanwp'),
		task: __('task', 'kanbanwp'),
		taskDetails: __('Task details', 'kanbanwp'),
		taskTitleLabel: __('Task title', 'kanbanwp'),
		boardView: __('Board view', 'kanbanwp'),
		cardHelp: __('Press Enter to open the task. Press Space to pick it up, use the arrow keys to move it, then press Enter to drop it.', 'kanbanwp'),
		openTaskHelp: __('Press Enter to open the task.', 'kanbanwp'),
		noTasks: __('No tasks here yet.', 'kanbanwp'),
		noTasksMatch: __('No tasks match your filters.', 'kanbanwp'),
		overLimit: __('over WIP limit', 'kanbanwp'),
		wipLimit: __('WIP limit', 'kanbanwp'),
		stage: __('Stage', 'kanbanwp'),
		stageOptions: __('Stage options', 'kanbanwp'),
		addStage: __('Add stage', 'kanbanwp'),
		stageName: __('Stage name', 'kanbanwp'),
		wipLimitHint: __('0 = no limit. Over the limit, the column turns red; moves are not blocked.', 'kanbanwp'),
		moveLeft: __('← Move left', 'kanbanwp'),
		moveRight: __('Move right →', 'kanbanwp'),
		deleteStage: __('Delete stage', 'kanbanwp'),
		deleteStageConfirm: __('Delete this stage? Its tasks move to the first remaining stage.', 'kanbanwp'),
		swimlane: __('Swimlane', 'kanbanwp'),
		noSwimlane: __('No swimlane', 'kanbanwp'),
		dueDate: __('Due date', 'kanbanwp'),
		startDate: __('Start date', 'kanbanwp'),
		assignees: __('Assignees', 'kanbanwp'),
		noMembers: __('No board members yet. Add people with the Manage members button in the board header.', 'kanbanwp'),
		description: __('Description', 'kanbanwp'),
		editDescription: __('Click to edit description…', 'kanbanwp'),
		checklist: __('Checklist', 'kanbanwp'),
		addChecklistItem: __('Add an item…', 'kanbanwp'),
		newChecklistItem: __('New checklist item', 'kanbanwp'),
		attachments: __('Attachments', 'kanbanwp'),
		addAttachment: __('Add attachment', 'kanbanwp'),
		noMediaLibrary: __('Media library is not available here.', 'kanbanwp'),
		noUploadPermission: __('Your account cannot upload files. Ask a site admin to give you the upload_files capability.', 'kanbanwp'),
		stageColor: __('Stage color', 'kanbanwp'),
		subtasks: __('Subtasks', 'kanbanwp'),
		addSubtask: __('Add subtask…', 'kanbanwp'),
		newSubtask: __('New subtask title', 'kanbanwp'),
		customFields: __('Custom fields', 'kanbanwp'),
		fieldName: __('Field name', 'kanbanwp'),
		fieldValue: __('Value', 'kanbanwp'),
		fieldValueLabel: __('Field value', 'kanbanwp'),
		dependencies: __('Blocked by', 'kanbanwp'),
		addDependency: __('Add task ID…', 'kanbanwp'),
		blockingTaskId: __('ID of the task that blocks this one', 'kanbanwp'),
		coverImage: __('Cover image', 'kanbanwp'),
		setCover: __('Set cover', 'kanbanwp'),
		removeCover: __('Remove cover', 'kanbanwp'),
		watch: __('Watch', 'kanbanwp'),
		unwatch: __('Unwatch', 'kanbanwp'),
		watchers: __('Watchers', 'kanbanwp'),
		internalOnly: __('Internal only', 'kanbanwp'),
		internalBadge: __('Internal', 'kanbanwp'),
		linkedPost: __('Linked post', 'kanbanwp'),
		linkPost: __('Link post', 'kanbanwp'),
		postId: __('Post ID', 'kanbanwp'),
		editPost: __('Edit post', 'kanbanwp'),
		recurring: __('Recurring', 'kanbanwp'),
		recurrence: __('Repeats', 'kanbanwp'),
		never: __('Never', 'kanbanwp'),
		daily: __('Daily', 'kanbanwp'),
		weekly: __('Weekly', 'kanbanwp'),
		monthly: __('Monthly', 'kanbanwp'),
		nextRun: __('Next run', 'kanbanwp'),
		clear: __('Clear', 'kanbanwp'),
		comments: __('Comments', 'kanbanwp'),
		noComments: __('No comments yet.', 'kanbanwp'),
		addComment: __('Write a comment… (type @ to mention)', 'kanbanwp'),
		postComment: __('Comment', 'kanbanwp'),
		edit: __('Edit', 'kanbanwp'),
		editComment: __('Edit comment', 'kanbanwp'),
		deleteCommentConfirm: __('Delete this comment?', 'kanbanwp'),
		deleteLabelConfirm: __('Delete this label?', 'kanbanwp'),
		deleteViewConfirm: __('Delete this saved view?', 'kanbanwp'),
		update: __('Update', 'kanbanwp'),
		internalComment: __('Internal', 'kanbanwp'),
		mentionPlaceholder: __('@ to mention a member', 'kanbanwp'),
		react: __('React', 'kanbanwp'),
		activity: __('Activity', 'kanbanwp'),
		shareLink: __('Shareable link', 'kanbanwp'),
		copy: __('Copy', 'kanbanwp'),
		copied: __('Copied!', 'kanbanwp'),
		archiveTask: __('Archive task', 'kanbanwp'),
		unarchiveTask: __('Unarchive task', 'kanbanwp'),
		deleteTask: __('Delete task', 'kanbanwp'),
		deleteTaskConfirm: __('Delete this task permanently?', 'kanbanwp'),
		taskArchived: __('Task archived.', 'kanbanwp'),
		taskDeleted: __('Task deleted.', 'kanbanwp'),
		refresh: __('Refresh', 'kanbanwp'),
		retryAuth: __('Your session may have expired. Please refresh the page.', 'kanbanwp'),
		forbidden: __('You do not have permission to do that.', 'kanbanwp'),
		saved: __('Saved.', 'kanbanwp'),
		priorityLow: __('Low', 'kanbanwp'),
		priorityNormal: __('Normal', 'kanbanwp'),
		priorityHigh: __('High', 'kanbanwp'),
		priorityUrgent: __('Urgent', 'kanbanwp'),
		today: __('Today', 'kanbanwp'),
		tomorrow: __('Tomorrow', 'kanbanwp'),
		liftedTask: __('Task lifted. Use arrow keys to move, Enter to drop, Escape to cancel.', 'kanbanwp'),
		droppedTask: __('Task dropped.', 'kanbanwp'),
		cancelDrag: __('Drag cancelled.', 'kanbanwp'),
		closePanel: __('Close panel', 'kanbanwp'),
		previousMonth: __('Previous month', 'kanbanwp'),
		nextMonth: __('Next month', 'kanbanwp'),
		quickAddHint: __('Click a day to add a task due that day.', 'kanbanwp'),
		bulkSelected: __('selected', 'kanbanwp'),
		boardSettings: __('Board settings', 'kanbanwp'),
		confirm: __('Confirm', 'kanbanwp'),
		name: __('Name', 'kanbanwp'),
		authorUnknown: __('Unknown', 'kanbanwp'),
		justNow: __('just now', 'kanbanwp'),
		yesterday: __('Yesterday', 'kanbanwp'),
		noActivity: __('No activity yet.', 'kanbanwp'),
		taskCreated: __('created this task', 'kanbanwp'),
		taskUpdated: __('updated this task', 'kanbanwp'),
		taskMoved: __('moved this task', 'kanbanwp'),
		commentAdded: __('commented', 'kanbanwp'),
		taskCount: __('Total tasks', 'kanbanwp'),
		sessionExpired: __('Your session expired. Reload the page.', 'kanbanwp'),
		onePerPage: __('Only one board can be shown per page.', 'kanbanwp'),
		showSwimlanes: __('Show swimlanes', 'kanbanwp'),
		postSync: __('When a card enters this stage, set the linked post to:', 'kanbanwp'),
		postSyncNone: __('No change', 'kanbanwp'),
		postStatusDraft: __('Draft', 'kanbanwp'),
		postStatusPending: __('Pending review', 'kanbanwp'),
		postStatusPublish: __('Published', 'kanbanwp'),
		postStatusPrivate: __('Private', 'kanbanwp'),
		ai: __('AI', 'kanbanwp'),
		aiTextToTasks: __('Text to tasks', 'kanbanwp'),
		aiTextToTasksHint: __('Paste notes, an email or a list. AI turns it into tasks.', 'kanbanwp'),
		aiNotes: __('Notes', 'kanbanwp'),
		aiCreateTasks: __('Create tasks', 'kanbanwp'),
		aiSummarizeBoard: __('Summarize board', 'kanbanwp'),
		aiBreakdown: __('Break down into subtasks', 'kanbanwp'),
		aiSummarizeTask: __('Summarize task', 'kanbanwp'),
		aiWorking: __('Working…', 'kanbanwp'),
		aiNoSuggestions: __('AI returned no suggestions.', 'kanbanwp'),
		aiCreateSubtasks: __('Create selected subtasks', 'kanbanwp'),
		close: __('Close', 'kanbanwp')
	};

	function t(key) {
		return STRINGS[key] !== undefined ? STRINGS[key] : key;
	}

	/* Accessible names for icon-only remove/delete buttons. */
	function removeLabel(item) {
		/* translators: %s: name of the item the button removes. */
		return sprintf(__('Remove: %s', 'kanbanwp'), item);
	}

	function deleteLabel(item) {
		/* translators: %s: name of the item the button deletes. */
		return sprintf(__('Delete: %s', 'kanbanwp'), item);
	}

	function roleLabel(role) {
		var key = 'role' + String(role || '').charAt(0).toUpperCase() + String(role || '').slice(1);
		return STRINGS[key] !== undefined ? STRINGS[key] : String(role || '');
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	function esc(s) {
		if (s === null || s === undefined) {
			return '';
		}
		return String(s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	// <input type="color"> only takes #rrggbb; expand #rgb and fall back
	// for anything else, so the picker shows the stored color.
	function hex6(c, fallback) {
		var m = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/i.exec(c || '');
		if (m) {
			return ('#' + m[1] + m[1] + m[2] + m[2] + m[3] + m[3]).toLowerCase();
		}
		return /^#[0-9a-f]{6}$/i.test(c || '') ? String(c).toLowerCase() : fallback;
	}

	/* WCAG relative luminance of a #rrggbb color. */
	function luminance(hex) {
		var out = 0;
		[[1, 0.2126], [3, 0.7152], [5, 0.0722]].forEach(function (p) {
			var v = parseInt(hex.substr(p[0], 2), 16) / 255;
			v = v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
			out += v * p[1];
		});
		return out;
	}

	var INK_LUMINANCE = luminance('#1f2430');

	/* Label chip text: dark ink or white, whichever contrasts more with the
	 * label color. Colors that aren't #rgb or #rrggbb keep the white default. */
	function chipInkClass(color) {
		var hex = hex6(String(color || '').trim(), '');
		if (!hex) {
			return '';
		}
		var lum = luminance(hex);
		return (lum + 0.05) / (INK_LUMINANCE + 0.05) > 1.05 / (lum + 0.05) ? ' kwp-chip-ink-dark' : '';
	}

	/* Labels saved before 1.0.7 by AI or CSV import may have no color. */
	function labelColor(l) {
		return hex6(String((l && l.color) || '').trim(), '#64748b');
	}

	function labelChipHtml(l, withTitle) {
		var color = labelColor(l);
		return '<span class="kwp-chip' + chipInkClass(color) + '" style="background:' + esc(color) + '"' + (withTitle ? ' title="' + esc(l.name) + '"' : '') + '>' + esc(l.name) + '</span>';
	}

	function $(sel, root) {
		return (root || document).querySelector(sel);
	}

	function $all(sel, root) {
		return Array.prototype.slice.call((root || document).querySelectorAll(sel));
	}

	function pad(n) {
		return (n < 10 ? '0' : '') + n;
	}

	function todayStr() {
		var d = new Date();
		return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
	}

	function fmtDate(ymd) {
		if (!ymd) {
			return '';
		}
		var parts = String(ymd).substr(0, 10).split('-');
		if (parts.length < 3) {
			return esc(ymd);
		}
		var d = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
		try {
			return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
		} catch (e) {
			return esc(ymd);
		}
	}

	function dueClass(due) {
		if (!due) {
			return '';
		}
		var today = todayStr();
		if (due < today) {
			return 'kwp-due-overdue';
		}
		if (due === today) {
			return 'kwp-due-today';
		}
		return '';
	}

	function dueLabel(due) {
		if (!due) {
			return '';
		}
		var today = todayStr();
		var d = new Date(due + 'T00:00:00');
		var now = new Date(today + 'T00:00:00');
		var diff = Math.round((d - now) / 86400000);
		var label = fmtDate(due);
		if (diff < 0) {
			/* translators: %d: number of days. */
			return label + ' (' + sprintf(_n('%d day overdue', '%d days overdue', Math.abs(diff), 'kanbanwp'), Math.abs(diff)) + ')';
		}
		if (diff === 0) {
			return label + ' (' + t('today') + ')';
		}
		if (diff === 1) {
			return label + ' (' + t('tomorrow') + ')';
		}
		/* translators: %d: number of days. */
		return label + ' (' + sprintf(_n('due in %d day', 'due in %d days', diff, 'kanbanwp'), diff) + ')';
	}

	/* Server timestamps are site-local "Y-m-d H:i:s"; convert with the site's
	 * GMT offset (hours) from the config. Strings with Z or an offset are
	 * parsed as they are. */
	function siteTimeToMs(str) {
		str = String(str);
		if (/(Z|[+-]\d{2}:?\d{2})$/.test(str)) {
			return new Date(str).getTime();
		}
		var m = str.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/);
		if (!m) {
			return NaN;
		}
		var off = parseFloat((App.config && App.config.gmtOffset) || 0) || 0;
		return Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +(m[6] || 0)) - off * 3600000;
	}

	/* UTC ISO time with Z, used for modified_since (the server converts it). */
	function nowIsoUtc() {
		return new Date().toISOString().slice(0, 19) + 'Z';
	}

	function timeAgo(iso) {
		if (!iso) {
			return '';
		}
		var ts = siteTimeToMs(iso);
		if (isNaN(ts)) {
			return '';
		}
		var mins = Math.max(0, Math.round((Date.now() - ts) / 60000));
		if (mins < 1) {
			return t('justNow');
		}
		if (mins < 60) {
			/* translators: %d: number of minutes. */
			return sprintf(_n('%d min ago', '%d mins ago', mins, 'kanbanwp'), mins);
		}
		var hrs = Math.round(mins / 60);
		if (hrs < 24) {
			/* translators: %d: number of hours. */
			return sprintf(_n('%d hr ago', '%d hrs ago', hrs, 'kanbanwp'), hrs);
		}
		var days = Math.round(hrs / 24);
		if (days === 1) {
			return t('yesterday');
		}
		try {
			return new Date(ts).toLocaleDateString();
		} catch (e) {
			return String(iso).substr(0, 10);
		}
	}

	function debounce(fn, ms) {
		var timer = null;
		return function () {
			var args = arguments;
			var ctx = this;
			clearTimeout(timer);
			timer = setTimeout(function () {
				fn.apply(ctx, args);
			}, ms);
		};
	}

	function initials(name) {
		if (!name) {
			return '?';
		}
		var parts = String(name).trim().split(/\s+/);
		return (parts[0].charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase();
	}

	/* ID-list helpers: task assignees/labels/watchers/dependencies and comment
	 * mentions are stored as JSON arrays of STRING ids — always compare via String(). */
	function idIn(list, id) {
		id = String(id);
		return (list || []).some(function (x) { return String(x) === id; });
	}

	function idToggle(list, id) {
		id = String(id);
		var out = (list || []).map(function (x) { return String(x); });
		var ix = out.indexOf(id);
		if (ix === -1) {
			out.push(id);
		} else {
			out.splice(ix, 1);
		}
		return out;
	}

	/* ------------------------------------------------------------------ */
	/* API                                                                 */
	/* ------------------------------------------------------------------ */

	// With plain permalinks the REST base is "?rest_route=...", so a path's own "?" must become "&".
	function restJoin(base, path) {
		return base.indexOf('?') === -1 ? base + path : base + path.replace('?', '&');
	}

	var API = {
		base: '',
		nonce: '',
		init: function (config) {
			this.base = String(config.restUrl || '').replace(/\/$/, '');
			this.nonce = config.nonce || '';
			this.ajaxUrl = config.ajaxUrl || '';
		},
		/* Ask WordPress for a fresh REST nonce (logged-in users only). */
		refreshNonce: function () {
			var self = this;
			if (!self.ajaxUrl) {
				return Promise.reject();
			}
			var url = self.ajaxUrl + (self.ajaxUrl.indexOf('?') === -1 ? '?' : '&') + 'action=rest-nonce';
			return fetch(url, { credentials: 'same-origin' }).then(function (res) {
				return res.text().then(function (text) {
					text = String(text || '').trim();
					if (!res.ok || !/^[a-f0-9]{6,32}$/i.test(text)) {
						throw new Error('nonce');
					}
					self.nonce = text;
					return text;
				});
			});
		},
		request: function (path, options, retried) {
			var self = this;
			options = options || {};
			var fetchOpts = {
				method: options.method || 'GET',
				headers: {
					'X-WP-Nonce': self.nonce,
					'Content-Type': 'application/json'
				},
				credentials: 'same-origin'
			};
			if (options.body !== undefined) {
				fetchOpts.body = JSON.stringify(options.body);
			}
			return fetch(restJoin(self.base, path), fetchOpts).then(function (res) {
				return res.text().then(function (text) {
					var data = null;
					try {
						data = text ? JSON.parse(text) : null;
					} catch (e) {
						data = null;
					}
					if (res.ok) {
						return data;
					}
					var code = data && data.code ? data.code : '';
					// An expired nonce: get a fresh one and retry once.
					if (code === 'rest_cookie_invalid_nonce') {
						if (retried) {
							throw { code: res.status, message: t('sessionExpired'), data: data };
						}
						return self.refreshNonce().then(function () {
							return self.request(path, options, true);
						}, function () {
							throw { code: res.status, message: t('sessionExpired'), data: data };
						});
					}
					if (res.status === 401) {
						throw { code: 401, message: t('retryAuth'), data: data };
					}
					var msg = (data && data.message) ? data.message : (res.status === 403 ? t('forbidden') : 'HTTP ' + res.status);
					throw { code: res.status, message: msg, data: data };
				});
			});
		},
		get: function (path) {
			return this.request(path, { method: 'GET' });
		},
		post: function (path, body) {
			return this.request(path, { method: 'POST', body: body || {} });
		},
		put: function (path, body) {
			return this.request(path, { method: 'PUT', body: body || {} });
		},
		del: function (path) {
			return this.request(path, { method: 'DELETE' });
		}
	};

	/* ------------------------------------------------------------------ */
	/* App state                                                           */
	/* ------------------------------------------------------------------ */

	var App = {
		el: null,
		config: null,
		board: null,
		tasks: {},       // id -> task
		taskOrder: [],   // ordered ids as received
		views: [],
		filters: { search: '', assignee: '', label: '', priority: '', due: '' },
		currentView: 'kanban',
		tableSort: { key: 'position', dir: 1 },
		calCursor: null, // Date at first of displayed month
		lastSync: null,
		pollTimer: null,
		pendingUpdates: 0,
		panelTaskId: 0,
		panelDirty: false,
		panelOpener: null,   // element focused when the panel opened
		panelOpenerTask: 0,  // task the panel opened with (finds its card if the opener was re-rendered)
		panelInert: null,    // elements made inert while the panel is open
		commentsCache: {},
		subtasksCache: {}, // taskId -> subtasks from the last include_subtasks fetch
		commentDraft: null, // {taskId, text, internal}: unsent comment kept across panel re-renders
		activityCache: null,
		favKey: '',
		kbdDrag: null,   // {taskId, stageId, index} for keyboard DnD

		canEdit: function () {
			return !this.config.readOnly;
		},
		canManage: function () {
			return !!this.config.canManage && !this.config.readOnly;
		},
		canComment: function () {
			// Read-only portal users may still comment when their board role allows it (client role).
			return !!(this.board && this.board.can_comment);
		},
		canViewInternal: function () {
			return !!(this.board && this.board.can_view_internal);
		},
		canUseAI: function () {
			// aiEnabled = AI configured and this user allowed (set in PHP); AI routes need edit rights.
			return !!this.config.aiEnabled && this.canEdit();
		}
	};

	/* ------------------------------------------------------------------ */
	/* Toast + popover + live region                                        */
	/* ------------------------------------------------------------------ */

	function toast(message, opts) {
		opts = opts || {};
		var wrap = $('.kwp-toasts', App.el);
		if (!wrap) {
			return;
		}
		var div = document.createElement('div');
		div.className = 'kwp-toast' + (opts.kind ? ' kwp-toast-' + opts.kind : '');
		div.innerHTML = '<span class="kwp-toast-msg"></span>' +
			(opts.actionLabel ? '<button type="button" class="kwp-toast-action"></button>' : '') +
			'<button type="button" class="kwp-toast-close" aria-label="' + esc(t('close')) + '">×</button>';
		$('.kwp-toast-msg', div).textContent = message;
		if (opts.actionLabel) {
			var ab = $('.kwp-toast-action', div);
			ab.textContent = opts.actionLabel;
			ab.addEventListener('click', function () {
				opts.onAction && opts.onAction();
				div.remove();
			});
		}
		$('.kwp-toast-close', div).addEventListener('click', function () {
			div.remove();
		});
		wrap.appendChild(div);
		setTimeout(function () {
			if (div.parentNode) {
				div.classList.add('kwp-toast-out');
				setTimeout(function () {
					div.remove();
				}, 300);
			}
		}, opts.timeout || 5000);
	}

	function announce(message) {
		var live = $('.kwp-live', App.el);
		if (live) {
			live.textContent = '';
			setTimeout(function () {
				live.textContent = message;
			}, 50);
		}
	}

	/* Focus helpers for the panel, dialogs, popovers and re-renders. */

	function focusables(root) {
		return $all('a[href], button, input, select, textarea, [tabindex]', root).filter(function (node) {
			return !node.disabled && node.tabIndex >= 0 && node.type !== 'hidden' && node.getClientRects().length > 0;
		});
	}

	/* Keep Tab inside a modal box: wrap from the last control to the first. */
	function trapTab(e, box) {
		if (e.key !== 'Tab' || !box) {
			return;
		}
		var items = focusables(box);
		var active = document.activeElement;
		if (!items.length) {
			e.preventDefault();
			box.focus();
			return;
		}
		if (e.shiftKey && (active === items[0] || active === box)) {
			e.preventDefault();
			items[items.length - 1].focus();
		} else if (!e.shiftKey && active === items[items.length - 1]) {
			e.preventDefault();
			items[0].focus();
		}
	}

	/* Set inert on the app's other top-level parts while a modal is open.
	 * Toasts and the live region stay usable. Returns the elements changed,
	 * so undoInert() removes only what this call added. */
	function inertOutside(keep) {
		var changed = [];
		Array.prototype.forEach.call(App.el.children, function (child) {
			if (child === keep || child.contains(keep) || child.hasAttribute('inert') ||
				child.classList.contains('kwp-toasts') || child.classList.contains('kwp-live')) {
				return;
			}
			child.setAttribute('inert', '');
			changed.push(child);
		});
		return changed;
	}

	function undoInert(list) {
		(list || []).forEach(function (node) {
			node.removeAttribute('inert');
		});
	}

	/* A selector that finds the same control again after a re-render. */
	var FOCUS_KEYS = ['data-action', 'data-pa', 'data-qa-input', 'data-filter', 'data-id', 'data-view', 'data-cl-id', 'data-key', 'data-index', 'data-comment-id', 'data-emoji', 'data-date'];

	function focusSelector(node) {
		if (!node || !node.getAttribute || !(node.getAttribute('data-action') || node.getAttribute('data-pa') || node.getAttribute('data-qa-input') || node.getAttribute('data-filter'))) {
			return '';
		}
		var quote = function (v) {
			return '"' + String(v).replace(/["\\]/g, '\\$&') + '"';
		};
		var sel = node.tagName.toLowerCase();
		FOCUS_KEYS.forEach(function (name) {
			if (node.hasAttribute(name)) {
				sel += '[' + name + '=' + quote(node.getAttribute(name)) + ']';
			}
		});
		if (node.getAttribute('data-pa') === 'assignee') {
			sel += '[value=' + quote(node.value) + ']';
		}
		return sel;
	}

	function findBySelector(sel, root) {
		try {
			return sel && root ? root.querySelector(sel) : null;
		} catch (e) {
			return null;
		}
	}

	/* Re-rendering a box replaces the focused control. saveFocus() notes it
	 * before; restoreFocus() focuses the same control in the new markup (or
	 * the nearest ancestor that has a selector, or the box), so keyboard
	 * users keep their place. */
	function saveFocus(box) {
		var active = document.activeElement;
		if (!box || !active || active === box || !box.contains(active)) {
			return null;
		}
		var sel = '';
		for (var n = active; n && n !== box && !sel; n = n.parentNode) {
			sel = focusSelector(n);
		}
		return { el: active, sel: sel };
	}

	function restoreFocus(box, state) {
		// Nothing was focused in the box, the control survived, or focus has
		// already moved somewhere else on purpose.
		if (!state || document.contains(state.el) || (document.activeElement && document.activeElement !== document.body)) {
			return;
		}
		var again = findBySelector(state.sel, box);
		if (again && again.tabIndex >= 0) {
			again.focus();
		} else if (box.hasAttribute('tabindex')) {
			box.focus();
		}
	}

	function keepFocus(box, render) {
		var state = saveFocus(box);
		render();
		restoreFocus(box, state);
	}

	/* An element may have been re-rendered since it was stored (e.g. a
	 * popover's button after the header re-renders); find the current one. */
	function liveElement(node) {
		if (!node || document.contains(node)) {
			return node;
		}
		return findBySelector(focusSelector(node), App.el);
	}

	var popoverEl = null;
	var popoverAnchor = null;

	function closePopover(restoreFocus) {
		var anchor = liveElement(popoverAnchor);
		var hadFocus = !!(popoverEl && popoverEl.contains(document.activeElement));
		if (popoverEl && popoverEl.parentNode) {
			popoverEl.parentNode.removeChild(popoverEl);
		}
		popoverEl = null;
		popoverAnchor = null;
		document.removeEventListener('click', popoverOutside, true);
		document.removeEventListener('keydown', popoverKeydown, true);
		if (anchor) {
			anchor.setAttribute('aria-expanded', 'false');
			// Focus was inside the popover: give it back to its button.
			if ((restoreFocus || hadFocus) && anchor.focus) {
				anchor.focus();
			}
		}
	}

	function popoverKeydown(e) {
		if (!popoverEl) {
			return;
		}
		if (e.key === 'Escape') {
			// Close only the popover: don't let the same key close the task panel.
			e.preventDefault();
			e.stopPropagation();
			closePopover(true);
			return;
		}
		// Tab past either end closes the popover and goes back to its button,
		// instead of jumping to the end of the page where the popover lives.
		if (e.key === 'Tab' && popoverEl.contains(document.activeElement)) {
			var items = focusables(popoverEl);
			var edge = e.shiftKey ? items[0] : items[items.length - 1];
			if (!items.length || document.activeElement === edge || document.activeElement === popoverEl) {
				e.preventDefault();
				closePopover(true);
			}
		}
	}

	function popoverOutside(e) {
		if (popoverEl && !popoverEl.contains(e.target) && !e.target.closest('[data-popover-anchor]')) {
			closePopover();
		}
	}

	/* Popovers are non-modal dialogs. label names popovers without a
	 * .kwp-pop-title heading. */
	function openPopover(anchor, html, onMount, label) {
		closePopover();
		anchor = liveElement(anchor) || anchor;
		popoverAnchor = anchor;
		popoverEl = document.createElement('div');
		popoverEl.className = 'kwp-popover';
		popoverEl.setAttribute('role', 'dialog');
		popoverEl.innerHTML = html;
		var title = $('.kwp-pop-title', popoverEl);
		if (title) {
			title.id = 'kwp-pop-title';
			popoverEl.setAttribute('aria-labelledby', title.id);
		} else {
			popoverEl.setAttribute('aria-label', label || anchor.textContent.trim());
		}
		anchor.setAttribute('aria-expanded', 'true');
		document.body.appendChild(popoverEl);
		var r = anchor.getBoundingClientRect();
		var pw = Math.min(340, window.innerWidth - 16);
		popoverEl.style.width = pw + 'px';
		var left = Math.min(r.left, window.innerWidth - pw - 8);
		popoverEl.style.left = Math.max(8, left) + window.scrollX + 'px';
		popoverEl.style.top = (r.bottom + window.scrollY + 6) + 'px';
		if (onMount) {
			onMount(popoverEl);
		}
		// Move focus in, unless onMount already focused a field.
		if (!popoverEl.contains(document.activeElement)) {
			var first = focusables(popoverEl)[0];
			if (!first) {
				popoverEl.setAttribute('tabindex', '-1');
				first = popoverEl;
			}
			first.focus();
		}
		setTimeout(function () {
			document.addEventListener('click', popoverOutside, true);
		}, 10);
		document.addEventListener('keydown', popoverKeydown, true);
		return popoverEl;
	}

	/* Attributes for buttons that open a popover. */
	var POPOVER_ANCHOR = ' data-popover-anchor aria-haspopup="dialog" aria-expanded="false"';

	/* ------------------------------------------------------------------ */
	/* Boot                                                                */
	/* ------------------------------------------------------------------ */

	var VIEW_KEYS = ['kanban', 'list', 'table', 'calendar', 'timeline', 'mytasks'];

	function boot(el, config) {
		if (el.classList.contains('kwp-app') || el.classList.contains('kwp-one-per-page')) {
			return; // Already booted (idempotent for builder previews).
		}
		// Where the app sends requests (and the user's REST nonce) comes only
		// from window.kanbanwpTrusted, which WordPress prints before this file.
		// Mount markup can come from post content, so its data-kwp-config may
		// set the board and view but never the URLs or the nonce.
		var trusted = window.kanbanwpTrusted;
		if (!trusted || !trusted.restUrl) {
			return;
		}
		var merged = {};
		Object.keys(config || {}).forEach(function (key) {
			merged[key] = config[key];
		});
		merged.restUrl = trusted.restUrl;
		merged.ajaxUrl = trusted.ajaxUrl || '';
		merged.adminUrl = trusted.adminUrl || '';
		merged.nonce = trusted.nonce || '';
		config = merged;
		// App is a single instance: a second board on the same page gets a notice.
		if (App.el && App.el !== el && document.documentElement.contains(App.el)) {
			el.classList.add('kwp-one-per-page');
			el.innerHTML = '<p class="kanbanwp-error">' + esc(t('onePerPage')) + '</p>';
			return;
		}
		// The previous mount was removed (e.g. a builder re-rendered its preview).
		if (App.pollTimer) {
			clearInterval(App.pollTimer);
			App.pollTimer = null;
		}
		App.panelTaskId = 0;
		App.panelOpener = null;
		App.panelInert = null;
		App.commentsCache = {};
		App.subtasksCache = {};
		App.activityCache = null;
		App.commentDraft = null;
		App.el = el;
		// wp_localize_script() delivers numbers as strings; IDs are compared strictly below.
		config.currentUserId = parseInt(config.currentUserId, 10) || 0;
		config.boardId = parseInt(config.boardId, 10) || 0;
		App.config = config;
		var initialView = String(config.view || '').replace(/[-_]/g, '');
		if (VIEW_KEYS.indexOf(initialView) !== -1) {
			App.currentView = initialView;
		}
		App.favKey = 'kwp_fav_' + config.boardId + '_' + config.currentUserId;
		API.init(config);

		el.classList.add('kwp-app');
		el.innerHTML =
			'<div class="kwp-loading" role="status"><span class="kwp-spinner"></span><span>' + esc(t('loading')) + '</span></div>' +
			'<div class="kwp-live screen-reader-text" aria-live="polite"></div>';

		Promise.all([
			API.get('/boards/' + config.boardId),
			API.get('/boards/' + config.boardId + '/tasks?limit=500'),
			API.get('/boards/' + config.boardId + '/views')
		]).then(function (res) {
			App.board = res[0];
			setTasks(res[1] || []);
			App.views = res[2] || [];
			App.lastSync = nowIsoUtc();
			renderShell();
			startPolling();
			// Deep link: ?task=ID opens the panel.
			var m = window.location.search.match(/[?&]task=(\d+)/);
			if (m) {
				openPanel(parseInt(m[1], 10));
			}
		}).catch(function (err) {
			el.innerHTML = '<div class="kwp-error" role="alert">' + esc((err && err.message) || t('loadError')) + '</div>';
		});
	}

	function setTasks(list) {
		App.tasks = {};
		App.taskOrder = [];
		(list || []).forEach(function (task) {
			App.tasks[task.id] = task;
			App.taskOrder.push(task.id);
		});
	}

	function refreshTasks() {
		return API.get('/boards/' + App.config.boardId + '/tasks?limit=500').then(function (list) {
			setTasks(list || []);
			App.lastSync = nowIsoUtc();
			App.pendingUpdates = 0;
			renderMain();
			renderHeaderCounts();
			if (App.panelTaskId) {
				var fresh = App.tasks[App.panelTaskId];
				if (fresh && !App.panelDirty) {
					renderPanelBody(fresh);
				}
			}
		});
	}

	function startPolling() {
		if (App.pollTimer || App.config.readOnly) {
			// Poll even in readOnly portal so viewers see updates; but respect a flag.
		}
		App.pollTimer = setInterval(function () {
			if (!App.lastSync || document.hidden) {
				return;
			}
			var since = encodeURIComponent(App.lastSync);
			API.get('/boards/' + App.config.boardId + '/tasks?modified_since=' + since + '&limit=200')
				.then(function (list) {
					if (!list || !list.length) {
						return;
					}
					var changed = 0;
					list.forEach(function (remote) {
						var local = App.tasks[remote.id];
						if (!local || local.updated_at !== remote.updated_at) {
							App.tasks[remote.id] = remote;
							if (App.taskOrder.indexOf(remote.id) === -1) {
								App.taskOrder.push(remote.id);
							}
							changed++;
						}
					});
					if (changed > 0) {
						App.pendingUpdates += changed;
						/* translators: %d: number of changed tasks. */
						var updatesMsg = sprintf(_n('%d update available', '%d updates available', App.pendingUpdates, 'kanbanwp'), App.pendingUpdates);
						toast(updatesMsg, {
							actionLabel: t('refresh'),
							onAction: function () {
								refreshTasks().catch(function () {});
							}
						});
						announce(updatesMsg);
					}
				})
				.catch(function () { /* silent: next tick retries */ });
		}, 15000);
	}

	/* ------------------------------------------------------------------ */
	/* Shell: header + filter bar + main                                    */
	/* ------------------------------------------------------------------ */

	function renderShell() {
		var el = App.el;
		el.innerHTML =
			'<div class="kwp-topbar" id="kwp-topbar"></div>' +
			'<div class="kwp-filterbar" id="kwp-filterbar"></div>' +
			'<div class="kwp-main" id="kwp-main" tabindex="-1"></div>' +
			'<div class="kwp-panel-overlay" id="kwp-panel-overlay" hidden><aside class="kwp-panel" id="kwp-panel" role="dialog" aria-modal="true" tabindex="-1" aria-label="' + esc(t('taskDetails')) + '"></aside></div>' +
			// Key help read with every card and task row (aria-describedby).
			'<p class="screen-reader-text" id="kwp-card-help">' + esc(App.canEdit() ? t('cardHelp') : t('openTaskHelp')) + '</p>' +
			'<p class="screen-reader-text" id="kwp-row-help">' + esc(t('openTaskHelp')) + '</p>' +
			'<div class="kwp-toasts" aria-live="polite"></div>' +
			'<div class="kwp-live screen-reader-text" aria-live="polite"></div>';
		renderHeader();
		renderFilterBar();
		renderMain();
		bindShellEvents();
	}

	function isFav() {
		return !!(App.board && App.board.favorite);
	}

	function renderHeader() {
		var bar = $('#kwp-topbar', App.el);
		keepFocus(bar, function () {
			renderHeaderBar(bar);
		});
	}

	function renderHeaderBar(bar) {
		var b = App.board;
		var fav = isFav();
		var membersHtml = (b.members || []).slice(0, 6).map(function (m) {
			return '<span class="kwp-avatar" title="' + esc(m.name) + ' (' + esc(roleLabel(m.role)) + ')">' +
				(m.avatar ? '<img src="' + esc(m.avatar) + '" alt="' + esc(m.name) + '">' : esc(initials(m.name))) +
				'</span>';
		}).join('');
		var extra = (b.members || []).length > 6 ? '<span class="kwp-avatar kwp-avatar-more">+' + ((b.members || []).length - 6) + '</span>' : '';

		bar.innerHTML =
			'<div class="kwp-board-title-wrap">' +
				(App.canManage()
					? '<button type="button" class="kwp-board-title kwp-board-title-editable" data-action="rename-board" title="' + esc(t('renameBoard')) + '">' + esc(b.name) + '</button>'
					: '<h1 class="kwp-board-title">' + esc(b.name) + '</h1>') +
				(b.template && b.template !== 'none' ? '<span class="kwp-badge kwp-badge-template">' + esc(b.template) + '</span>' : '') +
				(b.archived ? '<span class="kwp-badge kwp-badge-archived">' + esc(t('archiveBoard')) + '</span>' : '') +
			'</div>' +
			'<div class="kwp-topbar-actions">' +
				'<button type="button" class="kwp-btn kwp-btn-ghost kwp-members-btn" data-action="manage-members"' + POPOVER_ANCHOR + '>' +
					(membersHtml ? '<span class="kwp-members-stack" aria-hidden="true">' + membersHtml + extra + '</span>' : '') +
					'<span class="kwp-members-label">' + esc(App.canManage() ? t('manageMembers') : t('members')) + '</span>' +
				'</button>' +
				(App.canEdit() ? '<button type="button" class="kwp-btn kwp-btn-ghost" data-action="label-manager"' + POPOVER_ANCHOR + '>' + esc(t('labels')) + '</button>' : '') +
				(App.canUseAI() ? '<button type="button" class="kwp-btn kwp-btn-ghost" data-action="ai-menu"' + POPOVER_ANCHOR + '><span aria-hidden="true">✨ </span>' + esc(t('ai')) + '</button>' : '') +
				(App.canManage() ? '<button type="button" class="kwp-btn kwp-btn-ghost" data-action="board-settings"' + POPOVER_ANCHOR + '>' + esc(t('boardSettings')) + '</button>' : '') +
				'<button type="button" class="kwp-btn kwp-btn-ghost kwp-fav' + (fav ? ' is-fav' : '') + '" data-action="toggle-fav" title="' + esc(t('favorite')) + '" aria-label="' + esc(t('favorite')) + '" aria-pressed="' + (fav ? 'true' : 'false') + '">★</button>' +
				(App.canManage() ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-danger" data-action="archive-board">' + esc(b.archived ? t('unarchiveBoard') : t('archiveBoard')) + '</button>' : '') +
			'</div>' +
			'<div class="kwp-header-counts" id="kwp-header-counts"></div>';
		renderHeaderCounts();
	}

	function renderHeaderCounts() {
		var el = $('#kwp-header-counts', App.el);
		if (!el) {
			return;
		}
		var visible = filteredTasks().filter(function (x) { return !x.task.archived; });
		/* translators: %d: number of tasks. */
		el.innerHTML = '<span class="kwp-count">' + esc(sprintf(_n('%d task', '%d tasks', visible.length, 'kanbanwp'), visible.length)) + '</span>';
	}

	function viewTabs() {
		return [
			{ key: 'kanban', label: t('kanban') },
			{ key: 'list', label: t('list') },
			{ key: 'table', label: t('table') },
			{ key: 'calendar', label: t('calendar') },
			{ key: 'timeline', label: t('timeline') },
			{ key: 'mytasks', label: t('myTasks'), title: t('myTasksNote') }
		];
	}

	function renderFilterBar() {
		var bar = $('#kwp-filterbar', App.el);
		keepFocus(bar, function () {
			renderFilterBarContent(bar);
		});
	}

	function renderFilterBarContent(bar) {
		var b = App.board;
		var labelOpts = '<option value="">' + esc(t('allLabels')) + '</option>' + (b.labels || []).map(function (l) {
			return '<option value="' + l.id + '"' + (String(App.filters.label) === String(l.id) ? ' selected' : '') + '>' + esc(l.name) + '</option>';
		}).join('');
		// Toggle buttons (aria-pressed), not tabs: the views share one main area.
		var tabs = viewTabs().map(function (v) {
			return '<button type="button" aria-pressed="' + (App.currentView === v.key) + '" class="kwp-tab' + (App.currentView === v.key ? ' is-active' : '') + '" data-action="view-switch" data-view="' + v.key + '"' + (v.title ? ' title="' + esc(v.title) + '"' : '') + '>' + esc(v.label) + '</button>';
		}).join('');

		bar.innerHTML =
			'<div class="kwp-tabs" role="group" aria-label="' + esc(t('boardView')) + '">' + tabs + '</div>' +
			'<div class="kwp-filters">' +
				'<input type="search" class="kwp-filter-search" data-filter="search" placeholder="' + esc(t('search')) + '" value="' + esc(App.filters.search) + '" aria-label="' + esc(t('search')) + '">' +
				'<select class="kwp-filter" data-filter="assignee" aria-label="' + esc(t('assignee')) + '">' +
					'<option value="">' + esc(t('allAssignees')) + '</option>' +
					'<option value="me"' + (App.filters.assignee === 'me' ? ' selected' : '') + '>' + esc(t('myTasks')) + '</option>' +
					'<option value="0"' + (App.filters.assignee === '0' ? ' selected' : '') + '>' + esc(t('unassigned')) + '</option>' +
					(b.members || []).map(function (m) {
						return '<option value="' + m.id + '"' + (String(App.filters.assignee) === String(m.id) ? ' selected' : '') + '>' + esc(m.name) + '</option>';
					}).join('') +
				'</select>' +
				'<select class="kwp-filter" data-filter="label" aria-label="' + esc(t('label')) + '">' + labelOpts + '</select>' +
				'<select class="kwp-filter" data-filter="priority" aria-label="' + esc(t('priority')) + '">' +
					'<option value="">' + esc(t('allPriorities')) + '</option>' +
					['urgent', 'high', 'normal', 'low'].map(function (p) {
						return '<option value="' + p + '"' + (App.filters.priority === p ? ' selected' : '') + '>' + esc(t('priority' + p.charAt(0).toUpperCase() + p.slice(1))) + '</option>';
					}).join('') +
				'</select>' +
				'<select class="kwp-filter" data-filter="due" aria-label="' + esc(t('due')) + '">' +
					'<option value="">' + esc(t('anyTime')) + '</option>' +
					'<option value="overdue"' + (App.filters.due === 'overdue' ? ' selected' : '') + '>' + esc(t('overdue')) + '</option>' +
					'<option value="today"' + (App.filters.due === 'today' ? ' selected' : '') + '>' + esc(t('dueToday')) + '</option>' +
					'<option value="week"' + (App.filters.due === 'week' ? ' selected' : '') + '>' + esc(t('dueWeek')) + '</option>' +
				'</select>' +
				'<div class="kwp-views-wrap"><button type="button" class="kwp-btn kwp-btn-ghost" data-action="views-menu"' + POPOVER_ANCHOR + '>' + esc(t('savedViews')) + '</button></div>' +
			'</div>';

		var searchInput = $('.kwp-filter-search', bar);
		searchInput.addEventListener('input', debounce(function () {
			App.filters.search = searchInput.value;
			renderMain();
			renderHeaderCounts();
		}, 250));
		$all('.kwp-filter', bar).forEach(function (sel) {
			sel.addEventListener('change', function () {
				App.filters[sel.getAttribute('data-filter')] = sel.value;
				renderMain();
				renderHeaderCounts();
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* Filtering                                                             */
	/* ------------------------------------------------------------------ */

	function filteredTasks() {
		var f = App.filters;
		var today = todayStr();
		var weekEnd = (function () {
			var d = new Date();
			d.setDate(d.getDate() + 7);
			return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
		})();
		var out = [];
		App.taskOrder.forEach(function (id) {
			var task = App.tasks[id];
			if (!task || task.archived) {
				return;
			}
			if (f.search) {
				var hay = (task.title + ' ' + (task.description || '')).toLowerCase();
				if (hay.indexOf(f.search.toLowerCase()) === -1) {
					return;
				}
			}
			if (f.assignee !== '' && f.assignee !== undefined) {
				if (f.assignee === 'me') {
					if (!idIn(task.assignees, App.config.currentUserId)) {
						return;
					}
				} else if (f.assignee === '0') {
					if ((task.assignees || []).length) {
						return;
					}
				} else if (!idIn(task.assignees, f.assignee)) {
					return;
				}
			}
			if (f.label && !idIn(task.labels, f.label)) {
				return;
			}
			if (f.priority && task.priority !== f.priority) {
				return;
			}
			if (f.due) {
				var dd = task.due_date || '';
				if (f.due === 'overdue' && !(dd && dd < today)) {
					return;
				}
				if (f.due === 'today' && dd !== today) {
					return;
				}
				if (f.due === 'week' && !(dd && dd >= today && dd <= weekEnd)) {
					return;
				}
			}
			out.push({ task: task });
		});
		return out;
	}

	function labelById(id) {
		var found = null;
		// Task label IDs arrive as strings, board label IDs as integers.
		(App.board.labels || []).forEach(function (l) {
			if (String(l.id) === String(id)) {
				found = l;
			}
		});
		return found;
	}

	function memberById(id) {
		var found = null;
		(App.board.members || []).forEach(function (m) {
			if (m.id === id) {
				found = m;
			}
		});
		return found;
	}

	function stageById(id) {
		var found = null;
		(App.board.stages || []).forEach(function (s) {
			if (s.id === id) {
				found = s;
			}
		});
		return found;
	}

	/* decorative: the name is printed next to the avatar, so screen readers
	 * skip the avatar instead of reading the name twice. */
	function avatarHtml(user, size, decorative) {
		var cls = 'kwp-avatar' + (size === 'sm' ? ' kwp-avatar-sm' : '');
		var name = (user && user.name) || '';
		if (user && user.avatar) {
			return '<span class="' + cls + '" title="' + esc(name) + '"' + (decorative ? ' aria-hidden="true"' : '') + '><img src="' + esc(user.avatar) + '" alt="' + (decorative ? '' : esc(name)) + '"></span>';
		}
		return '<span class="' + cls + '" title="' + esc(name || '?') + '"' + (decorative ? ' aria-hidden="true"' : ' role="img" aria-label="' + esc(name || t('authorUnknown')) + '"') + '>' + esc(initials(name)) + '</span>';
	}

	/* ------------------------------------------------------------------ */
	/* Cards                                                                 */
	/* ------------------------------------------------------------------ */

	function priorityIcon(p) {
		var map = { urgent: 'kwp-prio-urgent', high: 'kwp-prio-high', normal: 'kwp-prio-normal', low: 'kwp-prio-low' };
		var label = t('priority' + p.charAt(0).toUpperCase() + p.slice(1));
		/* translators: %s: priority level, e.g. High. */
		var text = sprintf(__('Priority: %s', 'kanbanwp'), label);
		return '<span class="kwp-prio ' + (map[p] || map.normal) + '" title="' + esc(text) + '" role="img" aria-label="' + esc(text) + '">⚑</span>';
	}

	/* Card footer item: the icon and count are shown; screen readers get text. */
	function metaItem(title, visible, spoken) {
		return '<span class="kwp-meta-item" title="' + esc(title) + '"><span aria-hidden="true">' + esc(visible) + '</span><span class="screen-reader-text">' + esc(spoken) + '</span></span>';
	}

	function cardHtml(task) {
		var labels = (task.labels || []).map(function (lid) {
			var l = labelById(lid);
			return l ? labelChipHtml(l, true) : '';
		}).join('');
		var assignees = (task.assignee_users || []).map(function (u) {
			return avatarHtml(u, 'sm');
		}).join('');
		var due = task.due_date ? '<span class="kwp-due ' + dueClass(task.due_date) + '" title="' + esc(dueLabel(task.due_date)) + '"><span aria-hidden="true">◷ ' + esc(fmtDate(task.due_date)) + '</span>' +
			/* translators: %s: due date, e.g. "Nov 9, 2026 (2 days overdue)". */
			'<span class="screen-reader-text">' + esc(sprintf(__('Due %s', 'kanbanwp'), dueLabel(task.due_date))) + '</span></span>' : '';
		var clTotal = (task.checklist || []).length;
		var clDone = task.checklist_done || 0;
		var meta = [];
		var n;
		if (task.comments_count) {
			n = parseInt(task.comments_count, 10) || 0;
			/* translators: %d: number of comments. */
			meta.push(metaItem(t('comments'), '💬 ' + n, sprintf(_n('%d comment', '%d comments', n, 'kanbanwp'), n)));
		}
		if (clTotal) {
			/* translators: 1: checklist items done, 2: checklist items in total. */
			meta.push(metaItem(t('checklist'), '☑ ' + clDone + '/' + clTotal, sprintf(__('Checklist: %1$d of %2$d done', 'kanbanwp'), clDone, clTotal)));
		}
		if (task.linked_post_id) {
			/* translators: %s: title of the linked post. */
			var postText = task.linked_post_title ? sprintf(__('Linked post: %s', 'kanbanwp'), task.linked_post_title) : t('linkedPost');
			meta.push(metaItem(postText, '🔗', postText));
		}
		if ((task.dependencies || []).length) {
			n = task.dependencies.length;
			/* translators: %d: number of tasks this task waits for. */
			meta.push(metaItem(t('dependencies'), '⛔ ' + n, sprintf(_n('Blocked by %d task', 'Blocked by %d tasks', n, 'kanbanwp'), n)));
		}
		if ((task.subtasks_count || (task.subtasks || []).length)) {
			n = parseInt(task.subtasks_count, 10) || (task.subtasks || []).length;
			/* translators: %d: number of subtasks. */
			meta.push(metaItem(t('subtasks'), '⇄ ' + n, sprintf(_n('%d subtask', '%d subtasks', n, 'kanbanwp'), n)));
		}
		var cover = task.cover_image_url ? '<div class="kwp-card-cover"><img src="' + esc(task.cover_image_url) + '" alt="" loading="lazy"></div>' : '';
		return cover +
			(task.internal_only ? '<span class="kwp-badge kwp-badge-internal"><span aria-hidden="true">🔒 </span>' + esc(t('internalBadge')) + '</span>' : '') +
			(labels ? '<div class="kwp-card-labels">' + labels + '</div>' : '') +
			'<div class="kwp-card-title">' + esc(task.title) + '</div>' +
			'<div class="kwp-card-foot">' +
				'<span class="kwp-card-prio">' + priorityIcon(task.priority || 'normal') + '</span>' +
				due +
				'<span class="kwp-card-meta">' + meta.join('') + '</span>' +
				'<span class="kwp-card-assignees">' + assignees + '</span>' +
			'</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Main view dispatcher                                                  */
	/* ------------------------------------------------------------------ */

	function renderMain() {
		var main = $('#kwp-main', App.el);
		if (!main) {
			return;
		}
		// Re-rendering replaces the focused card or row; keepFocus puts focus
		// back on it (e.g. after a keyboard move or a refresh).
		keepFocus(main, function () {
			var v = App.currentView;
			if (v === 'kanban') {
				renderKanban(main);
			} else if (v === 'list') {
				renderList(main);
			} else if (v === 'table') {
				renderTable(main);
			} else if (v === 'calendar') {
				renderCalendar(main);
			} else if (v === 'timeline') {
				renderTimeline(main);
			} else if (v === 'mytasks') {
				renderMyTasks(main);
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Kanban view                                                           */
	/* ------------------------------------------------------------------ */

	function swimlanesEnabled() {
		return !!(App.board.settings && App.board.settings.swimlanes);
	}

	function swimlaneValues() {
		var vals = [];
		App.taskOrder.forEach(function (id) {
			var task = App.tasks[id];
			if (!task || task.archived) {
				return;
			}
			var sw = task.swimlane || '';
			if (vals.indexOf(sw) === -1) {
				vals.push(sw);
			}
		});
		vals.sort();
		return vals;
	}

	function tasksForStage(stageId, swimlane) {
		var out = [];
		App.taskOrder.forEach(function (id) {
			var task = App.tasks[id];
			if (!task || task.archived || task.stage_id !== stageId) {
				return;
			}
			if (swimlane !== undefined && (task.swimlane || '') !== swimlane) {
				return;
			}
			out.push(task);
		});
		return out;
	}

	function stageColumnHtml(stage, swimlane) {
		var all = tasksForStage(stage.id, swimlane);
		var visibleIds = {};
		filteredTasks().forEach(function (x) { visibleIds[x.task.id] = true; });
		var tasks = all.filter(function (task) { return visibleIds[task.id]; });
		var count = all.length;
		var over = stage.wip_limit > 0 && count > stage.wip_limit;
		// The card's content (labels, title, due date, assignees) is its name;
		// #kwp-card-help explains Enter and Space.
		var cards = tasks.map(function (task) {
			return '<article class="kwp-card" tabindex="0" role="button" aria-describedby="kwp-card-help" draggable="false" data-task-id="' + task.id + '" data-action="open-task" data-id="' + task.id + '">' + cardHtml(task) + '</article>';
		}).join('');
		var swAttr = swimlane !== undefined ? ' data-swimlane="' + esc(swimlane) + '"' : '';
		/* translators: %d: number of tasks in the column. */
		var overText = sprintf(_n('%d task, over the WIP limit', '%d tasks, over the WIP limit', count, 'kanbanwp'), count);
		/* translators: %s: the column's WIP limit, or a dash for none. */
		var wipText = sprintf(__('WIP limit: %s', 'kanbanwp'), stage.wip_limit || '—');
		return '<section class="kwp-column" data-stage-id="' + stage.id + '"' + swAttr + ' aria-label="' + esc(stage.name) + '">' +
			'<header class="kwp-column-head" style="' + (stage.color ? 'border-top-color:' + esc(stage.color) + ';' : '') + '">' +
				'<span class="kwp-column-name">' + esc(stage.name) + '</span>' +
				(App.canEdit() ? '<button type="button" class="kwp-column-menu" data-action="stage-menu" data-id="' + stage.id + '"' + POPOVER_ANCHOR + ' aria-label="' + esc(t('stageOptions')) + '" title="' + esc(t('stageOptions')) + '">⋯</button>' : '') +
				'<span class="kwp-column-count' + (over ? ' is-over' : '') + '" title="' + esc(over ? overText : wipText) + '">' + count + (stage.wip_limit > 0 ? '/' + stage.wip_limit : '') + '</span>' +
				(over ? '<span class="kwp-badge kwp-badge-warn">⚠ ' + esc(t('overLimit')) + '</span>' : '') +
			'</header>' +
			'<div class="kwp-column-cards" data-dropzone="1">' + cards +
				(App.canEdit() ? '<button type="button" class="kwp-quickadd-btn" data-action="quick-add" data-stage-id="' + stage.id + '"' + swAttr + '>+ ' + esc(t('addTask')) + '</button>' : '') +
			'</div>' +
		'</section>';
	}

	function renderKanban(main) {
		var stages = App.board.stages || [];
		if (!stages.length) {
			main.innerHTML = '<div class="kwp-empty">' + esc(t('noTasks')) + '</div>';
			return;
		}
		var html;
		var addCol = App.canEdit() ? '<div class="kwp-column kwp-column-add"><button type="button" class="kwp-btn kwp-btn-ghost" data-action="stage-add"' + POPOVER_ANCHOR + '>+ ' + esc(t('addStage')) + '</button></div>' : '';
		if (swimlanesEnabled()) {
			var lanes = swimlaneValues();
			if (!lanes.length) {
				lanes = [''];
			}
			html = '<div class="kwp-swimlanes">' + lanes.map(function (sw, i) {
				var cols = stages.map(function (s) {
					return stageColumnHtml(s, sw);
				}).join('') + (i === 0 ? addCol : '');
				return '<div class="kwp-swimlane"><div class="kwp-swimlane-label">' + esc(sw || t('noSwimlane')) + '</div><div class="kwp-board-cols">' + cols + '</div></div>';
			}).join('') + '</div>';
		} else {
			html = '<div class="kwp-board-cols">' + stages.map(function (s) {
				return stageColumnHtml(s);
			}).join('') + addCol + '</div>';
		}
		main.innerHTML = html;
		bindKanbanDnd(main);
	}

	/* IDs of a stage's active tasks in board order, without one task. */
	function stageTaskIds(stageId, exceptId) {
		return tasksForStage(stageId).filter(function (task) {
			return task.id !== exceptId;
		}).map(function (task) {
			return task.id;
		});
	}

	/* Stage-wide index for "drop above task beforeId" (no beforeId = end of the stage). */
	function stagePositionBefore(stageId, taskId, beforeId) {
		var ids = stageTaskIds(stageId, taskId);
		var ix = beforeId ? ids.indexOf(beforeId) : -1;
		return ix === -1 ? ids.length : ix;
	}

	/* Put a moved task at its new index in App.taskOrder and renumber the
	 * local positions of the stages it left and entered. */
	function applyLocalMove(taskId, fromStage, stageId, position) {
		var ids = stageTaskIds(stageId, taskId);
		var order = App.taskOrder.filter(function (x) { return x !== taskId; });
		var at;
		if (position < ids.length) {
			at = order.indexOf(ids[position]);
		} else if (ids.length) {
			at = order.indexOf(ids[ids.length - 1]) + 1;
		} else {
			at = order.length;
		}
		order.splice(at, 0, taskId);
		App.taskOrder = order;
		[fromStage, stageId].forEach(function (sid) {
			tasksForStage(sid).forEach(function (task, i) {
				task.position = i;
			});
		});
	}

	function moveTaskApi(taskId, stageId, position, swimlane) {
		var fromStage = App.tasks[taskId] ? App.tasks[taskId].stage_id : stageId;
		position = Math.max(0, Math.min(parseInt(position, 10) || 0, stageTaskIds(stageId, taskId).length));
		var body = { stage_id: stageId, position: position };
		return API.post('/tasks/' + taskId + '/move', body).then(function (updated) {
			if (swimlane !== undefined && App.tasks[taskId] && (App.tasks[taskId].swimlane || '') !== swimlane) {
				return API.put('/tasks/' + taskId, { swimlane: swimlane }).then(function (u2) {
					return u2;
				});
			}
			return updated;
		}).then(function (updated) {
			if (updated && updated.id) {
				App.tasks[updated.id] = updated;
			}
			if (App.tasks[taskId]) {
				applyLocalMove(taskId, fromStage, App.tasks[taskId].stage_id, position);
			}
			renderMain();
			renderHeaderCounts();
			if (App.panelTaskId === taskId && !App.panelDirty) {
				renderPanelBody(App.tasks[taskId]);
			}
			return updated;
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
			refreshTasks().catch(function () {});
		});
	}

	function movedToText(stageId) {
		/* translators: %s: column (stage) name. */
		return sprintf(__('Moved to %s', 'kanbanwp'), (stageById(stageId) || {}).name || '');
	}

	/* Pointer-based drag & drop (mouse + touch). */
	function bindKanbanDnd(root) {
		// #kwp-main survives every re-render, so bind its listeners once.
		if (!App.canEdit() || root.getAttribute('data-kwp-dnd')) {
			return;
		}
		root.setAttribute('data-kwp-dnd', '1');
		var drag = null; // {taskId, ghost, placeholder, fromStage, swimlane}
		var suppressClickUntil = 0;
		root.addEventListener('click', function (e) {
			if (Date.now() < suppressClickUntil) {
				suppressClickUntil = 0;
				e.preventDefault();
				e.stopPropagation();
			}
		}, true);

		function isInteractive(target) {
			return !!target.closest('button, a, input, textarea, select, [contenteditable], .kwp-quickadd-btn');
		}

		root.addEventListener('pointerdown', function (e) {
			if (e.button !== 0 && e.pointerType === 'mouse') {
				return;
			}
			var card = e.target.closest('.kwp-card');
			if (!card || isInteractive(e.target)) {
				return;
			}
			var taskId = parseInt(card.getAttribute('data-task-id'), 10);
			drag = {
				taskId: taskId,
				card: card,
				startX: e.clientX,
				startY: e.clientY,
				active: false,
				pointerId: e.pointerId,
				ghost: null,
				placeholder: null,
				fromStage: parseInt(card.closest('.kwp-column').getAttribute('data-stage-id'), 10),
				swimlane: card.closest('.kwp-column').getAttribute('data-swimlane')
			};
		});

		root.addEventListener('pointermove', function (e) {
			if (!drag || e.pointerId !== drag.pointerId) {
				return;
			}
			if (!drag.active) {
				var dx = e.clientX - drag.startX;
				var dy = e.clientY - drag.startY;
				if (Math.sqrt(dx * dx + dy * dy) < 6) {
					return;
				}
				startGhostDrag(e);
			}
			moveGhostDrag(e);
		});

		function startGhostDrag(e) {
			drag.active = true;
			var card = drag.card;
			var rect = card.getBoundingClientRect();
			var ghost = card.cloneNode(true);
			ghost.className = 'kwp-card kwp-drag-ghost';
			ghost.style.width = rect.width + 'px';
			ghost.style.position = 'fixed';
			ghost.style.left = rect.left + 'px';
			ghost.style.top = rect.top + 'px';
			ghost.style.pointerEvents = 'none';
			ghost.style.zIndex = 9999;
			document.body.appendChild(ghost);
			drag.ghost = ghost;
			drag.offsetX = e.clientX - rect.left;
			drag.offsetY = e.clientY - rect.top;
			card.classList.add('kwp-drag-src');
			announce(t('liftedTask'));
			try {
				card.setPointerCapture && drag.card.setPointerCapture(drag.pointerId);
			} catch (err) {}
		}

		function moveGhostDrag(e) {
			drag.ghost.style.left = (e.clientX - drag.offsetX) + 'px';
			drag.ghost.style.top = (e.clientY - drag.offsetY) + 'px';
			drag.ghost.style.display = 'none';
			var under = document.elementFromPoint(e.clientX, e.clientY);
			drag.ghost.style.display = '';
			$all('.kwp-drop-hint', root).forEach(function (el) {
				el.classList.remove('kwp-drop-hint');
			});
			// Find the zone before removing the old placeholder: the pointer is
			// often over the placeholder itself, and a detached node has no parents.
			var zone = under && under.closest ? under.closest('.kwp-column-cards') : null;
			if (!zone && under && under.closest) {
				// Pointer over the column header, padding or gap: use that column's card list.
				var overCol = under.closest('.kwp-column');
				zone = overCol ? overCol.querySelector('.kwp-column-cards') : null;
			}
			if (drag.placeholder && drag.placeholder.parentNode) {
				drag.placeholder.parentNode.removeChild(drag.placeholder);
			}
			if (!zone || !root.contains(zone)) {
				drag.placeholder = null;
				return;
			}
			zone.classList.add('kwp-drop-hint');
			var ph = document.createElement('div');
			ph.className = 'kwp-drop-placeholder';
			var cards = $all('.kwp-card', zone).filter(function (c) {
				return c !== drag.card;
			});
			var placed = false;
			for (var i = 0; i < cards.length; i++) {
				var r = cards[i].getBoundingClientRect();
				if (e.clientY < r.top + r.height / 2) {
					zone.insertBefore(ph, cards[i]);
					placed = true;
					break;
				}
			}
			if (!placed) {
				var addBtn = $('.kwp-quickadd-btn', zone);
				if (addBtn) {
					zone.insertBefore(ph, addBtn);
				} else {
					zone.appendChild(ph);
				}
			}
			drag.placeholder = ph;
			drag.targetZone = zone;
		}

		function endGhostDrag(e, cancelled) {
			if (!drag) {
				return;
			}
			var d = drag;
			drag = null;
			if (d.active) {
				// The browser fires a click after pointerup; don't let it open the card.
				suppressClickUntil = Date.now() + 400;
			}
			if (d.ghost && d.ghost.parentNode) {
				d.ghost.parentNode.removeChild(d.ghost);
			}
			d.card.classList.remove('kwp-drag-src');
			$all('.kwp-drop-hint', root).forEach(function (el) {
				el.classList.remove('kwp-drop-hint');
			});
			if (!d.active) {
				return; // it was a click; let the open-task handler run.
			}
			if (e) {
				e.preventDefault();
			}
			if (cancelled || !d.targetZone || !d.placeholder) {
				if (d.placeholder && d.placeholder.parentNode) {
					d.placeholder.parentNode.removeChild(d.placeholder);
				}
				announce(t('cancelDrag'));
				return;
			}
			var col = d.targetZone.closest('.kwp-column');
			var stageId = parseInt(col.getAttribute('data-stage-id'), 10);
			var swimlane = col.getAttribute('data-swimlane');
			// The first card after the placeholder is the one the task lands above.
			var beforeId = 0;
			var node = d.placeholder.nextElementSibling;
			while (node) {
				if (node !== d.card && node.classList.contains('kwp-card')) {
					beforeId = parseInt(node.getAttribute('data-task-id'), 10) || 0;
					break;
				}
				node = node.nextElementSibling;
			}
			var position = stagePositionBefore(stageId, d.taskId, beforeId);
			if (d.placeholder.parentNode) {
				d.placeholder.parentNode.removeChild(d.placeholder);
			}
			announce(movedToText(stageId));
			moveTaskApi(d.taskId, stageId, position, swimlane === null ? undefined : swimlane);
		}

		root.addEventListener('pointerup', function (e) {
			if (drag && e.pointerId === drag.pointerId) {
				endGhostDrag(e, false);
			}
		});
		root.addEventListener('pointercancel', function (e) {
			if (drag && e.pointerId === drag.pointerId) {
				endGhostDrag(e, true);
			}
		});

		/* Keyboard DnD on focused cards. */
		root.addEventListener('keydown', function (e) {
			var card = e.target.closest ? e.target.closest('.kwp-card') : null;
			if (!card) {
				return;
			}
			var taskId = parseInt(card.getAttribute('data-task-id'), 10);
			// Space lifts a card; Enter (not lifted) is left to the shell handler, which opens it.
			if (e.key === ' ' && !App.kbdDrag) {
				e.preventDefault();
				e.stopPropagation();
				var col = card.closest('.kwp-column');
				var siblings = $all('.kwp-card', col.querySelector('.kwp-column-cards'));
				App.kbdDrag = {
					taskId: taskId,
					stageId: parseInt(col.getAttribute('data-stage-id'), 10),
					swimlane: col.getAttribute('data-swimlane'),
					index: siblings.indexOf(card)
				};
				card.classList.add('kwp-kbd-lifted');
				announce(t('liftedTask'));
				return;
			}
			if (!App.kbdDrag || App.kbdDrag.taskId !== taskId) {
				return;
			}
			var stages = App.board.stages || [];
			var stageIds = stages.map(function (s) { return s.id; });
			e.stopPropagation();
			if (e.key === 'Escape') {
				e.preventDefault();
				cancelKbdDrag();
				announce(t('cancelDrag'));
				return;
			}
			if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
				e.preventDefault();
				var si = stageIds.indexOf(App.kbdDrag.stageId);
				si += (e.key === 'ArrowRight' ? 1 : -1);
				if (si >= 0 && si < stageIds.length) {
					App.kbdDrag.stageId = stageIds[si];
					App.kbdDrag.index = 999999;
					announce(movedToText(stageIds[si]));
					previewKbdDrag();
				}
				return;
			}
			if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
				e.preventDefault();
				var maxIndex = kbdCount(App.kbdDrag);
				App.kbdDrag.index = Math.min(App.kbdDrag.index, maxIndex) + (e.key === 'ArrowDown' ? 1 : -1);
				App.kbdDrag.index = Math.max(0, Math.min(App.kbdDrag.index, maxIndex));
				previewKbdDrag();
				announce(sprintf(
					/* translators: 1: position in the column, 2: number of places, 3: column name. */
					__('Position %1$d of %2$d in %3$s', 'kanbanwp'),
					App.kbdDrag.index + 1,
					maxIndex + 1,
					(stageById(App.kbdDrag.stageId) || {}).name || ''
				));
				return;
			}
			if (e.key === 'Enter' || e.key === ' ') {
				e.preventDefault();
				var kd = App.kbdDrag;
				cancelKbdDrag();
				announce(t('droppedTask'));
				moveTaskApi(kd.taskId, kd.stageId, kbdPosition(kd), kd.swimlane === null ? undefined : kd.swimlane);
			}
		});

		/* kd.index counts the target column's cards without the lifted one. */
		function kbdPosition(kd) {
			var col = kbdColumn(kd);
			var cards = col ? $all('.kwp-card', col).filter(function (c) {
				return parseInt(c.getAttribute('data-task-id'), 10) !== kd.taskId;
			}) : [];
			var before = cards[kd.index];
			return stagePositionBefore(kd.stageId, kd.taskId, before ? parseInt(before.getAttribute('data-task-id'), 10) : 0);
		}

		function kbdCount(kd) {
			var col = kbdColumn(kd);
			return col ? $all('.kwp-card', col).filter(function (c) {
				return parseInt(c.getAttribute('data-task-id'), 10) !== kd.taskId;
			}).length : 0;
		}

		function kbdColumn(kd) {
			var sel = '.kwp-column[data-stage-id="' + kd.stageId + '"]';
			var cols = $all(sel, root);
			if (kd.swimlane !== null && kd.swimlane !== undefined) {
				cols = cols.filter(function (c) { return c.getAttribute('data-swimlane') === kd.swimlane; });
			}
			return cols.length ? cols[0].querySelector('.kwp-column-cards') : null;
		}

		function previewKbdDrag() {
			$all('.kwp-kbd-target', root).forEach(function (el) {
				el.classList.remove('kwp-kbd-target');
			});
			var col = kbdColumn(App.kbdDrag);
			if (col) {
				col.classList.add('kwp-kbd-target');
			}
		}

		function cancelKbdDrag() {
			App.kbdDrag = null;
			$all('.kwp-kbd-lifted', root).forEach(function (el) {
				el.classList.remove('kwp-kbd-lifted');
			});
			$all('.kwp-kbd-target', root).forEach(function (el) {
				el.classList.remove('kwp-kbd-target');
			});
		}
	}

	/* Quick-add inline form. */
	function showQuickAdd(btn) {
		var zone = btn.closest('.kwp-column-cards');
		if ($('.kwp-quickadd-form', zone)) {
			return;
		}
		btn.style.display = 'none';
		var form = document.createElement('div');
		form.className = 'kwp-quickadd-form';
		form.innerHTML = '<input type="text" class="kwp-quickadd-input" placeholder="' + esc(t('taskTitle')) + '" aria-label="' + esc(t('taskTitleLabel')) + '">' +
			'<div class="kwp-quickadd-actions"><button type="button" class="kwp-btn kwp-btn-primary kwp-btn-sm" data-qa="save">' + esc(t('add')) + '</button>' +
			'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-qa="cancel">' + esc(t('cancel')) + '</button></div>';
		zone.insertBefore(form, btn);
		var input = $('.kwp-quickadd-input', form);
		input.focus();
		function close() {
			form.remove();
			btn.style.display = '';
			btn.focus();
		}
		form.addEventListener('click', function (e) {
			var qa = e.target.getAttribute('data-qa');
			if (qa === 'cancel') {
				close();
			} else if (qa === 'save') {
				save();
			}
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				save();
			} else if (e.key === 'Escape') {
				e.preventDefault();
				close();
			}
		});
		function save() {
			var title = input.value.trim();
			if (!title) {
				input.focus();
				return;
			}
			var col = btn.closest('.kwp-column');
			var stageId = parseInt(col.getAttribute('data-stage-id'), 10);
			var swimlane = col.getAttribute('data-swimlane');
			var body = { title: title, stage_id: stageId };
			if (swimlane) {
				body.swimlane = swimlane;
			}
			input.disabled = true;
			API.post('/boards/' + App.config.boardId + '/tasks', body).then(function (task) {
				App.tasks[task.id] = task;
				App.taskOrder.push(task.id);
				App.lastSync = nowIsoUtc();
				renderMain();
				renderHeaderCounts();
				announce(t('saved'));
			}).catch(function (err) {
				toast((err && err.message) || t('loadError'), { kind: 'error' });
				input.disabled = false;
			});
		}
	}

	/* ------------------------------------------------------------------ */
	/* List view                                                             */
	/* ------------------------------------------------------------------ */

	function renderList(main) {
		var stages = App.board.stages || [];
		var html = stages.map(function (stage) {
			var tasks = tasksForStage(stage.id).filter(function (task) {
				return filteredTasks().some(function (x) { return x.task.id === task.id; });
			});
			if (!tasks.length && Object.keys(App.filters).some(function (k) { return App.filters[k]; })) {
				return '';
			}
			var rows = tasks.map(function (task) {
				// No aria-label: the row's content (priority, title, due date,
				// assignees) is its accessible name.
				return '<div class="kwp-list-row" data-action="open-task" data-id="' + task.id + '" tabindex="0" role="button" aria-describedby="kwp-row-help">' +
					'<span class="kwp-list-prio">' + priorityIcon(task.priority || 'normal') + '</span>' +
					'<span class="kwp-list-title" data-action="inline-title" data-id="' + task.id + '">' + esc(task.title) + '</span>' +
					(task.due_date ? '<span class="kwp-due ' + dueClass(task.due_date) + '">' + esc(fmtDate(task.due_date)) + '</span>' : '<span></span>') +
					'<span class="kwp-list-assignees">' + (task.assignee_users || []).map(function (u) { return avatarHtml(u, 'sm'); }).join('') + '</span>' +
					(task.internal_only ? '<span class="kwp-badge kwp-badge-internal" role="img" aria-label="' + esc(t('internalBadge')) + '">🔒</span>' : '') +
				'</div>';
			}).join('');
			return '<section class="kwp-list-group"><h3 class="kwp-list-stage">' + esc(stage.name) + ' <span class="kwp-column-count">' + tasks.length + '</span></h3>' +
				(rows || '<div class="kwp-empty-sm">' + esc(t('noTasks')) + '</div>') + '</section>';
		}).join('');
		main.innerHTML = html || '<div class="kwp-empty">' + esc(t('noTasksMatch')) + '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Table view                                                            */
	/* ------------------------------------------------------------------ */

	function sortedTasks() {
		var list = filteredTasks().map(function (x) { return x.task; });
		var key = App.tableSort.key;
		var dir = App.tableSort.dir;
		var prioRank = { urgent: 0, high: 1, normal: 2, low: 3 };
		list.sort(function (a, b) {
			var r = 0;
			if (key === 'title') {
				r = String(a.title).localeCompare(String(b.title));
			} else if (key === 'stage') {
				r = (stageById(a.stage_id) || { name: '' }).name.localeCompare((stageById(b.stage_id) || { name: '' }).name);
			} else if (key === 'priority') {
				r = (prioRank[a.priority] !== undefined ? prioRank[a.priority] : 2) - (prioRank[b.priority] !== undefined ? prioRank[b.priority] : 2);
			} else if (key === 'due_date') {
				r = String(a.due_date || 'zzzz').localeCompare(String(b.due_date || 'zzzz'));
			} else if (key === 'assignees') {
				r = (a.assignee_users || []).length - (b.assignee_users || []).length;
			} else if (key === 'labels') {
				r = (a.labels || []).length - (b.labels || []).length;
			} else {
				r = a.position - b.position;
			}
			return r * dir;
		});
		return list;
	}

	function renderTable(main) {
		var cols = [
			{ key: 'title', label: t('task') },
			{ key: 'stage', label: t('stage') },
			{ key: 'priority', label: t('priority') },
			{ key: 'assignees', label: t('assignees') },
			{ key: 'due_date', label: t('dueDate') },
			{ key: 'labels', label: t('labels') }
		];
		var thead = cols.map(function (c) {
			var arrow = App.tableSort.key === c.key ? (App.tableSort.dir === 1 ? ' ▲' : ' ▼') : '';
			return '<th><button type="button" class="kwp-th-sort" data-action="table-sort" data-key="' + c.key + '">' + esc(c.label) + arrow + '</button></th>';
		}).join('');
		var rows = sortedTasks().map(function (task) {
			var st = stageById(task.stage_id);
			// The row stays a table row (a click anywhere opens the task); the
			// title is a real button for keyboard and screen reader users.
			return '<tr data-action="open-task" data-id="' + task.id + '">' +
				'<td class="kwp-td-title"><button type="button" class="kwp-row-open" data-action="open-task" data-id="' + task.id + '">' + esc(task.title) + '</button>' + (task.internal_only ? ' <span class="kwp-badge kwp-badge-internal" role="img" aria-label="' + esc(t('internalBadge')) + '">🔒</span>' : '') + '</td>' +
				'<td>' + esc(st ? st.name : '') + '</td>' +
				'<td><span aria-hidden="true">' + priorityIcon(task.priority || 'normal') + '</span> ' + esc(t('priority' + (task.priority || 'normal').charAt(0).toUpperCase() + (task.priority || 'normal').slice(1))) + '</td>' +
				'<td>' + (task.assignee_users || []).map(function (u) { return avatarHtml(u, 'sm'); }).join('') + '</td>' +
				'<td>' + (task.due_date ? '<span class="kwp-due ' + dueClass(task.due_date) + '">' + esc(fmtDate(task.due_date)) + '</span>' : '—') + '</td>' +
				'<td>' + (task.labels || []).map(function (lid) {
					var l = labelById(lid);
					return l ? labelChipHtml(l, false) : '';
				}).join(' ') + '</td>' +
			'</tr>';
		}).join('');
		main.innerHTML = '<div class="kwp-table-wrap"><table class="kwp-table"><thead><tr>' + thead + '</tr></thead><tbody>' +
			(rows || '<tr><td colspan="6" class="kwp-empty-sm">' + esc(t('noTasksMatch')) + '</td></tr>') + '</tbody></table></div>';
	}

	/* ------------------------------------------------------------------ */
	/* Calendar view                                                         */
	/* ------------------------------------------------------------------ */

	function renderCalendar(main) {
		if (!App.calCursor) {
			var now = new Date();
			App.calCursor = new Date(now.getFullYear(), now.getMonth(), 1);
		}
		var cur = App.calCursor;
		var y = cur.getFullYear();
		var m = cur.getMonth();
		var monthName;
		try {
			monthName = cur.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
		} catch (e) {
			monthName = y + '-' + pad(m + 1);
		}
		var firstDow = new Date(y, m, 1).getDay();
		var daysInMonth = new Date(y, m + 1, 0).getDate();

		// Map date -> tasks (start..due span).
		var byDate = {};
		filteredTasks().forEach(function (x) {
			var task = x.task;
			var start = task.start_date || task.due_date;
			var end = task.due_date || task.start_date;
			if (!start || !end) {
				return;
			}
			var s = new Date(start + 'T00:00:00');
			var e2 = new Date(end + 'T00:00:00');
			for (var d = new Date(s); d <= e2; d.setDate(d.getDate() + 1)) {
				var key = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
				(byDate[key] = byDate[key] || []).push(task);
			}
		});

		var cells = '';
		for (var i = 0; i < firstDow; i++) {
			cells += '<div class="kwp-cal-day is-pad"></div>';
		}
		var today = todayStr();
		for (var day = 1; day <= daysInMonth; day++) {
			var key = y + '-' + pad(m + 1) + '-' + pad(day);
			var chips = (byDate[key] || []).slice(0, 4).map(function (task) {
				return '<button type="button" class="kwp-cal-chip' + (task.due_date === key ? ' is-due' : '') + '" data-action="open-task" data-id="' + task.id + '" title="' + esc(task.title) + '">' + esc(task.title) + '</button>';
			}).join('');
			var more = (byDate[key] || []).length > 4 ? '<span class="kwp-cal-more">+' + ((byDate[key] || []).length - 4) + '</span>' : '';
			// A click anywhere in the day adds a task. For the keyboard, the day
			// number is the button (making the whole cell a button would hide
			// the task chips inside it from screen readers).
			/* translators: %s: a date. */
			var addLabel = sprintf(__('Add a task due %s', 'kanbanwp'), fmtDate(key));
			cells += '<div class="kwp-cal-day' + (key === today ? ' is-today' : '') + '" data-date="' + key + '" data-action="cal-day">' +
				(App.canEdit()
					? '<button type="button" class="kwp-cal-num" data-action="cal-day" data-date="' + key + '" aria-label="' + esc(addLabel) + '" title="' + esc(addLabel) + '">' + day + '</button>'
					: '<span class="kwp-cal-num">' + day + '</span>') +
				'<div class="kwp-cal-chips">' + chips + more + '</div></div>';
		}
		var dowNames = [];
		try {
			for (var k = 0; k < 7; k++) {
				dowNames.push(new Date(2026, 9, 4 + k).toLocaleDateString(undefined, { weekday: 'short' }));
			}
		} catch (e) {
			dowNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
		}
		main.innerHTML =
			'<div class="kwp-cal-head"><button type="button" class="kwp-btn kwp-btn-ghost" data-action="cal-prev" aria-label="' + esc(t('previousMonth')) + '">‹</button>' +
			'<h2 class="kwp-cal-title">' + esc(monthName) + '</h2>' +
			'<button type="button" class="kwp-btn kwp-btn-ghost" data-action="cal-next" aria-label="' + esc(t('nextMonth')) + '">›</button></div>' +
			(App.canEdit() ? '<p class="kwp-hint">' + esc(t('quickAddHint')) + '</p>' : '') +
			'<div class="kwp-cal-grid"><div class="kwp-cal-dow">' + dowNames.map(function (d) { return '<span>' + esc(d) + '</span>'; }).join('') + '</div>' + cells + '</div>';
	}

	/* ------------------------------------------------------------------ */
	/* Timeline view                                                         */
	/* ------------------------------------------------------------------ */

	function renderTimeline(main) {
		var list = filteredTasks().map(function (x) { return x.task; }).filter(function (task) {
			return task.start_date || task.due_date;
		});
		if (!list.length) {
			main.innerHTML = '<div class="kwp-empty">' + esc(t('noTasksMatch')) + '</div>';
			return;
		}
		var min = null, max = null;
		list.forEach(function (task) {
			[task.start_date, task.due_date].forEach(function (d) {
				if (!d) {
					return;
				}
				if (!min || d < min) {
					min = d;
				}
				if (!max || d > max) {
					max = d;
				}
			});
		});
		var minD = new Date(min + 'T00:00:00');
		var maxD = new Date(max + 'T00:00:00');
		minD.setDate(minD.getDate() - 3);
		maxD.setDate(maxD.getDate() + 3);
		var totalDays = Math.max(1, Math.round((maxD - minD) / 86400000));
		var dayW = 36;
		list.sort(function (a, b) {
			return String(a.start_date || a.due_date).localeCompare(String(b.start_date || b.due_date));
		});
		var rows = list.map(function (task) {
			var s = task.start_date || task.due_date;
			var e2 = task.due_date || task.start_date;
			var off = Math.round((new Date(s + 'T00:00:00') - minD) / 86400000);
			var len = Math.max(1, Math.round((new Date(e2 + 'T00:00:00') - new Date(s + 'T00:00:00')) / 86400000) + 1);
			var st = stageById(task.stage_id);
			var color = (st && st.color) || '#4f46e5';
			return '<div class="kwp-tl-row"><div class="kwp-tl-label" data-action="open-task" data-id="' + task.id + '" tabindex="0" role="button">' + esc(task.title) + '</div>' +
				'<div class="kwp-tl-track" style="width:' + (totalDays * dayW) + 'px"><div class="kwp-tl-bar' + (dueClass(task.due_date) === 'kwp-due-overdue' ? ' is-overdue' : '') + '" data-action="open-task" data-id="' + task.id + '" tabindex="0" role="button" aria-label="' + esc(task.title) + '" style="left:' + (off * dayW) + 'px;width:' + Math.max(dayW * 0.6, len * dayW - 4) + 'px;background:' + esc(color) + '" title="' + esc(fmtDate(s) + ' → ' + fmtDate(e2)) + '"></div></div></div>';
		}).join('');
		// Day markers.
		var marks = '';
		for (var i = 0; i <= totalDays; i++) {
			var d = new Date(minD.getTime());
			d.setDate(d.getDate() + i);
			var lbl = (i % 7 === 0) ? '<span>' + pad(d.getDate()) + '/' + pad(d.getMonth() + 1) + '</span>' : '';
			marks += '<div class="kwp-tl-day" style="width:' + dayW + 'px">' + lbl + '</div>';
		}
		main.innerHTML = '<div class="kwp-tl-wrap"><div class="kwp-tl-head"><div class="kwp-tl-label"></div><div class="kwp-tl-days" style="width:' + (totalDays * dayW) + 'px">' + marks + '</div></div>' +
			'<div class="kwp-tl-body">' + rows + '</div></div>';
	}

	/* ------------------------------------------------------------------ */
	/* My Tasks view                                                         */
	/* ------------------------------------------------------------------ */

	function renderMyTasks(main) {
		var mine = filteredTasks().map(function (x) { return x.task; }).filter(function (task) {
			return idIn(task.assignees, App.config.currentUserId);
		});
		mine.sort(function (a, b) {
			return String(a.due_date || 'zzzz').localeCompare(String(b.due_date || 'zzzz'));
		});
		var rows = mine.map(function (task) {
			var st = stageById(task.stage_id);
			return '<div class="kwp-list-row" data-action="open-task" data-id="' + task.id + '" tabindex="0" role="button" aria-describedby="kwp-row-help">' +
				'<span class="kwp-list-prio">' + priorityIcon(task.priority || 'normal') + '</span>' +
				'<span class="kwp-list-title">' + esc(task.title) + '</span>' +
				'<span class="kwp-list-stage-name">' + esc(st ? st.name : '') + '</span>' +
				(task.due_date ? '<span class="kwp-due ' + dueClass(task.due_date) + '">' + esc(fmtDate(task.due_date)) + '</span>' : '<span>—</span>') +
			'</div>';
		}).join('');
		main.innerHTML = '<p class="kwp-hint">' + esc(t('myTasksNote')) + '</p>' +
			(rows ? '<div class="kwp-list-group">' + rows + '</div>' : '<div class="kwp-empty">' + esc(t('noTasksMatch')) + '</div>');
	}

	/* ------------------------------------------------------------------ */
	/* Task side panel                                                       */
	/* ------------------------------------------------------------------ */

	function openPanel(taskId) {
		var overlay = $('#kwp-panel-overlay', App.el);
		var panel = $('#kwp-panel', App.el);
		if (overlay.hidden) {
			// Opening, not switching tasks inside the panel: remember what had
			// focus, so closing the panel can return to it.
			var active = document.activeElement;
			App.panelOpener = active && active !== document.body && App.el.contains(active) ? active : null;
			App.panelOpenerTask = taskId;
		}
		App.panelTaskId = taskId;
		App.panelDirty = false;
		if (App.commentDraft && App.commentDraft.taskId !== taskId) {
			App.commentDraft = null;
		}
		overlay.hidden = false;
		panel.innerHTML = '<div class="kwp-loading"><span class="kwp-spinner"></span></div>';
		// The panel is modal: focus goes in, and the board behind it is inert.
		panel.focus();
		if (!App.panelInert) {
			App.panelInert = inertOutside(overlay);
		}
		document.body.classList.add('kwp-panel-open');

		Promise.all([
			API.get('/tasks/' + taskId + '?include_subtasks=1'),
			API.get('/tasks/' + taskId + '/comments').catch(function () { return []; }),
			// Only this task's entries, so a busy board can't push them off the page.
			API.get('/boards/' + App.config.boardId + '/activity?task_id=' + taskId + '&limit=20').catch(function () { return []; })
		]).then(function (res) {
			var task = res[0];
			if (!task || !task.id) {
				closePanel();
				return;
			}
			App.tasks[task.id] = task;
			App.commentsCache[task.id] = res[1] || [];
			App.activityCache = res[2] || [];
			renderPanelBody(task);
			var closeBtn = $('.kwp-panel-close', panel);
			if (closeBtn) {
				closeBtn.focus();
			}
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
			closePanel();
		});
	}

	function closePanel() {
		var wasOpen = !!App.panelTaskId || !!App.panelInert;
		App.panelTaskId = 0;
		App.panelDirty = false;
		var overlay = $('#kwp-panel-overlay', App.el);
		if (overlay) {
			overlay.hidden = true;
		}
		undoInert(App.panelInert);
		App.panelInert = null;
		document.body.classList.remove('kwp-panel-open');
		var url = window.location.href.replace(/([?&])task=\d+&?/, '$1').replace(/[?&]$/, '');
		try {
			window.history.replaceState(null, '', url);
		} catch (e) {}
		if (!wasOpen) {
			return;
		}
		// Back to what opened the panel. It may have been re-rendered (or
		// deleted) meanwhile: then the task's card or row, then the board.
		var main = $('#kwp-main', App.el);
		var back = liveElement(App.panelOpener);
		if (!back || !main || !main.contains(back) || focusables(main).indexOf(back) === -1) {
			back = main ? focusables(main).filter(function (node) {
				return node.getAttribute('data-action') === 'open-task' && node.getAttribute('data-id') === String(App.panelOpenerTask);
			})[0] : null;
		}
		App.panelOpener = null;
		App.panelOpenerTask = 0;
		back = back || main;
		if (back) {
			back.focus();
		}
	}

	function markDirty() {
		App.panelDirty = true;
	}

	function panelTask() {
		return App.tasks[App.panelTaskId];
	}

	function updateTaskField(taskId, data, opts) {
		opts = opts || {};
		markDirty();
		return API.put('/tasks/' + taskId, data).then(function (updated) {
			App.tasks[taskId] = updated;
			App.lastSync = nowIsoUtc();
			if (!opts.keepPanel) {
				renderPanelBody(updated);
			}
			renderMain();
			renderHeaderCounts();
			App.panelDirty = false;
			return updated;
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
			throw err;
		});
	}

	function mentionsToHtml(content) {
		// Replace @[id] tokens with @Name.
		return String(content).replace(/@\[(\d+)\]/g, function (m, id) {
			var member = memberById(parseInt(id, 10));
			var name = member ? member.name : t('authorUnknown');
			return '<span class="kwp-mention">@' + esc(name) + '</span>';
		});
	}

	function extractMentions(text) {
		var ids = [];
		String(text).replace(/@\[(\d+)\]/g, function (m, id) {
			var uid = parseInt(id, 10);
			if (uid && ids.indexOf(uid) === -1) {
				ids.push(uid);
			}
			return m;
		});
		return ids;
	}

	function reactionsFor(task, commentId) {
		var cf = task.custom_fields || {};
		var r = cf._reactions || {};
		return r[String(commentId)] || {};
	}

	function renderReactions(task, comment) {
		var reactions = reactionsFor(task, comment.id);
		var emojis = Object.keys(reactions);
		if (!emojis.length) {
			return '';
		}
		return '<div class="kwp-reactions">' + emojis.map(function (emoji) {
			var users = reactions[emoji] || [];
			var mine = idIn(users, App.config.currentUserId);
			return '<button type="button" class="kwp-reaction' + (mine ? ' is-mine' : '') + '" data-action="toggle-reaction" data-comment-id="' + comment.id + '" data-emoji="' + esc(emoji) + '" title="' + esc(users.length + '') + '"' + (App.canEdit() ? '' : ' disabled') + '>' + esc(emoji) + ' ' + users.length + '</button>';
		}).join('') + '</div>';
	}

	function commentHtml(task, comment) {
		var canModerate = App.canManage() || (comment.author && comment.author.id === App.config.currentUserId);
		var body = mentionsToHtml(esc(comment.content));
		return '<div class="kwp-comment' + (comment.internal ? ' is-internal' : '') + '" data-comment-id="' + comment.id + '">' +
			'<div class="kwp-comment-head">' + avatarHtml(comment.author, 'sm', true) +
				'<span class="kwp-comment-author">' + esc(comment.author ? comment.author.name : t('authorUnknown')) + '</span>' +
				'<span class="kwp-comment-time">' + esc(timeAgo(comment.created_at)) + '</span>' +
				(comment.internal ? '<span class="kwp-badge kwp-badge-internal"><span aria-hidden="true">🔒 </span>' + esc(t('internalBadge')) + '</span>' : '') +
				(canModerate && App.canComment() ? '<span class="kwp-comment-actions"><button type="button" class="kwp-link" data-action="edit-comment" data-id="' + comment.id + '">' + esc(t('edit')) + '</button> <button type="button" class="kwp-link kwp-link-danger" data-action="delete-comment" data-id="' + comment.id + '">' + esc(t('delete')) + '</button></span>' : '') +
			'</div>' +
			'<div class="kwp-comment-body">' + body + '</div>' +
			renderReactions(task, comment) +
			(App.canEdit() ? '<div class="kwp-comment-foot"><button type="button" class="kwp-link" data-action="react-menu" data-id="' + comment.id + '"' + POPOVER_ANCHOR + '><span aria-hidden="true">☺ </span>' + esc(t('react')) + '</button></div>' : '') +
		'</div>';
	}

	/* Descriptions are sanitized HTML from the server. Plain-text ones (no
	 * block tags) keep their line breaks. */
	function descHtml(d) {
		d = String(d || '');
		if (/<(p|br|div|ul|ol|li|h[1-6]|blockquote|pre|table)[\s>\/]/i.test(d)) {
			return d;
		}
		return d.replace(/\r?\n/g, '<br>');
	}

	/* Stored HTML (task descriptions) sits in a [data-kwp-stored] container.
	 * wp_kses_post keeps data-* attributes, ids and classes, so strip the
	 * app's hooks from it after it is inserted: data-* attributes, and
	 * kwp/kanbanwp ids and classes. Panel lookups ([data-pa], [data-qa-input],
	 * #ids) and click handlers then can't pick up a description's own markup. */
	function neutralizeStored(root) {
		$all('[data-kwp-stored] *', root).forEach(function (node) {
			Array.prototype.slice.call(node.attributes).forEach(function (attr) {
				var name = attr.name.toLowerCase();
				if (name.indexOf('data-') === 0 || (name === 'id' && /^(kwp|kanbanwp)/i.test(attr.value))) {
					node.removeAttribute(attr.name);
				}
			});
			Array.prototype.slice.call(node.classList || []).forEach(function (cls) {
				if (/^(kwp|kanbanwp)/i.test(cls)) {
					node.classList.remove(cls);
				}
			});
		});
	}

	/* The [data-action] element a click or key press acts on. Anything inside
	 * stored HTML counts as the stored container itself, so a description's
	 * own <button data-action="..."> never runs an app action. */
	function actionTarget(node) {
		if (!node || !node.closest) {
			return null;
		}
		var stored = null;
		for (var n = node.closest('[data-kwp-stored]'); n; n = n.parentNode && n.parentNode.closest ? n.parentNode.closest('[data-kwp-stored]') : null) {
			stored = n; // outermost one: the app's own container
		}
		return (stored || node).closest('[data-action]');
	}

	function renderPanelBody(task) {
		var panel = $('#kwp-panel', App.el);
		// Only include_subtasks fetches carry the subtask list. Saves, moves and
		// refreshes return the task without it, so reuse the last list loaded.
		if (Array.isArray(task.subtasks)) {
			App.subtasksCache[task.id] = task.subtasks;
		} else if (App.subtasksCache[task.id]) {
			task.subtasks = App.subtasksCache[task.id];
		}
		var editable = App.canEdit();
		// Keep an unsent comment when the panel re-renders after another save.
		var openBox = $('[data-qa-input="comment"]', panel);
		if (openBox && String(panel.getAttribute('data-task-id')) === String(task.id) && openBox.value) {
			var openInternal = $('[data-qa-input="comment-internal"]', panel);
			App.commentDraft = { taskId: task.id, text: openBox.value, internal: !!(openInternal && openInternal.checked) };
		}
		var draft = (App.commentDraft && App.commentDraft.taskId === task.id) ? App.commentDraft : null;
		var stages = App.board.stages || [];
		var canInternal = App.canViewInternal();

		var stageOpts = stages.map(function (s) {
			return '<option value="' + s.id + '"' + (task.stage_id === s.id ? ' selected' : '') + '>' + esc(s.name) + '</option>';
		}).join('');

		var prioOpts = ['low', 'normal', 'high', 'urgent'].map(function (p) {
			return '<option value="' + p + '"' + (task.priority === p ? ' selected' : '') + '>' + esc(t('priority' + p.charAt(0).toUpperCase() + p.slice(1))) + '</option>';
		}).join('');

		var assigneeBoxes = (App.board.members || []).map(function (m) {
			var checked = idIn(task.assignees, m.id);
			return '<label class="kwp-check"><input type="checkbox" data-pa="assignee" value="' + m.id + '"' + (checked ? ' checked' : '') + (editable ? '' : ' disabled') + '> ' + avatarHtml(m, 'sm', true) + ' <span>' + esc(m.name) + '</span></label>';
		}).join('');

		// On: filled with the label color and a check mark. Off: white chip
		// with the label color as its border. Both keep full text contrast.
		var labelChips = (App.board.labels || []).map(function (l) {
			var on = idIn(task.labels, l.id);
			return '<button type="button" class="kwp-chip kwp-chip-toggle' + (on ? ' is-on' + chipInkClass(labelColor(l)) : ' is-off') + '" style="' + (on ? 'background:' : 'border-color:') + esc(labelColor(l)) + '" data-action="toggle-label" data-id="' + l.id + '"' + (editable ? '' : ' disabled') + ' aria-pressed="' + on + '">' +
				(on ? '<span aria-hidden="true">✓ </span>' : '') + esc(l.name) + '</button>';
		}).join('');

		var cl = task.checklist || [];
		var clDone = task.checklist_done || 0;
		var clPct = cl.length ? Math.round((clDone / cl.length) * 100) : 0;
		var clHtml = cl.map(function (item) {
			return '<div class="kwp-cl-item" data-cl-id="' + esc(item.id) + '">' +
				'<input type="checkbox" data-pa="cl-toggle" ' + (item.done ? ' checked' : '') + (editable ? '' : ' disabled') + ' aria-label="' + esc(item.text) + '">' +
				'<span class="kwp-cl-text' + (item.done ? ' is-done' : '') + '">' + esc(item.text) + '</span>' +
				(editable ? '<button type="button" class="kwp-link kwp-link-danger" data-action="cl-delete" data-cl-id="' + esc(item.id) + '" aria-label="' + esc(removeLabel(item.text)) + '">×</button>' : '') +
			'</div>';
		}).join('');

		var attHtml = (task.attachments || []).map(function (a, i) {
			return '<div class="kwp-att"><a href="' + esc(a.url) + '" target="_blank" rel="noopener"><span aria-hidden="true">📎 </span>' + esc(a.filename || a.url) + '</a>' +
				(editable ? '<button type="button" class="kwp-link kwp-link-danger" data-action="att-remove" data-index="' + i + '" aria-label="' + esc(removeLabel(a.filename || a.url)) + '">' + esc(t('remove')) + '</button>' : '') + '</div>';
		}).join('');

		var subHtml = (task.subtasks || []).map(function (s) {
			return '<div class="kwp-sub" data-action="open-task" data-id="' + s.id + '" tabindex="0" role="button"><span class="kwp-sub-status" aria-hidden="true">' + (s.archived ? '📦' : '○') + '</span><span>' + esc(s.title) + '</span></div>';
		}).join('');

		var cfRows = Object.keys(task.custom_fields || {}).filter(function (k) { return k !== '_reactions'; }).map(function (k) {
			return '<div class="kwp-cf-row"><span class="kwp-cf-key">' + esc(k) + '</span><span class="kwp-cf-val">' + esc(String(task.custom_fields[k])) + '</span>' +
				(editable ? '<button type="button" class="kwp-link kwp-link-danger" data-action="cf-remove" data-key="' + esc(k) + '" aria-label="' + esc(removeLabel(k)) + '">×</button>' : '') + '</div>';
		}).join('');

		var depHtml = (task.dependencies || []).map(function (depId) {
			var dep = App.tasks[depId];
			var depName = '#' + depId + (dep ? ' ' + dep.title : '');
			return '<div class="kwp-dep"><button type="button" class="kwp-link" data-action="open-task" data-id="' + depId + '">' + esc(depName) + '</button>' +
				(editable ? '<button type="button" class="kwp-link kwp-link-danger" data-action="dep-remove" data-id="' + depId + '" aria-label="' + esc(removeLabel(depName)) + '">×</button>' : '') + '</div>';
		}).join('');

		var comments = App.commentsCache[task.id] || [];
		var commentsHtml = comments.map(function (c) { return commentHtml(task, c); }).join('') || '<div class="kwp-empty-sm">' + esc(t('noComments')) + '</div>';

		var activityHtml = '';
		if (App.activityCache) {
			var items = App.activityCache.filter(function (a) { return a.task_id === task.id; }).slice(0, 20);
			activityHtml = items.map(function (a) {
				return '<div class="kwp-act"><span class="kwp-act-user">' + esc(activityActor(a)) + '</span> <span class="kwp-act-action">' + esc(activityLabel(a.action)) + '</span> <span class="kwp-act-time">' + esc(timeAgo(a.created_at)) + '</span></div>';
			}).join('') || '<div class="kwp-empty-sm">' + esc(t('noActivity')) + '</div>';
		}

		var rec = task.recurring || {};
		var watching = idIn(task.watchers, App.config.currentUserId);
		var shareUrl = shareLinkFor(task);

		var swimlaneOptions = swimlaneValues().filter(function (v) { return v; }).map(function (v) {
			return '<option value="' + esc(v) + '">';
		}).join('');

		var focusState = saveFocus(panel);
		panel.innerHTML =
			'<div class="kwp-panel-head">' +
				'<span class="kwp-panel-id">#' + task.id + '</span>' +
				(task.internal_only ? '<span class="kwp-badge kwp-badge-internal"><span aria-hidden="true">🔒 </span>' + esc(t('internalBadge')) + '</span>' : '') +
				'<span class="kwp-panel-head-sp"></span>' +
				(editable ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="toggle-watch">' + esc(watching ? t('unwatch') : t('watch')) + '</button>' : '') +
				(editable ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="archive-task">' + esc(task.archived ? t('unarchiveTask') : t('archiveTask')) + '</button>' : '') +
				(App.canManage() ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm kwp-btn-danger" data-action="delete-task">' + esc(t('deleteTask')) + '</button>' : '') +
				'<button type="button" class="kwp-panel-close" data-action="panel-close" aria-label="' + esc(t('closePanel')) + '">×</button>' +
			'</div>' +
			'<div class="kwp-panel-body">' +
				(editable
					? '<input type="text" class="kwp-panel-title-input" data-pa="title" value="' + esc(task.title) + '" aria-label="' + esc(t('taskTitleLabel')) + '">'
					: '<h2 class="kwp-panel-title">' + esc(task.title) + '</h2>') +
				(App.canUseAI() ? '<div class="kwp-btn-row kwp-ai-row">' +
					'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="ai-breakdown"><span aria-hidden="true">✨ </span>' + esc(t('aiBreakdown')) + '</button>' +
					'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="ai-summarize-task"><span aria-hidden="true">✨ </span>' + esc(t('aiSummarizeTask')) + '</button>' +
				'</div>' : '') +
				'<div class="kwp-panel-grid">' +
					'<label class="kwp-field"><span>' + esc(t('stage')) + '</span><select data-pa="stage_id"' + (editable ? '' : ' disabled') + '>' + stageOpts + '</select></label>' +
					'<label class="kwp-field"><span>' + esc(t('priority')) + '</span><select data-pa="priority"' + (editable ? '' : ' disabled') + '>' + prioOpts + '</select></label>' +
					'<label class="kwp-field"><span>' + esc(t('startDate')) + '</span><input type="date" data-pa="start_date" value="' + esc(task.start_date || '') + '"' + (editable ? '' : ' disabled') + '></label>' +
					'<label class="kwp-field"><span>' + esc(t('dueDate')) + '</span><input type="date" data-pa="due_date" value="' + esc(task.due_date || '') + '"' + (editable ? '' : ' disabled') + '></label>' +
					(swimlanesEnabled() || task.swimlane ? '<label class="kwp-field"><span>' + esc(t('swimlane')) + '</span><input type="text" data-pa="swimlane" list="kwp-swimlane-list" value="' + esc(task.swimlane || '') + '"' + (editable ? '' : ' disabled') + '><datalist id="kwp-swimlane-list">' + swimlaneOptions + '</datalist></label>' : '') +
					(canInternal && editable ? '<label class="kwp-check kwp-field"><input type="checkbox" data-pa="internal_only"' + (task.internal_only ? ' checked' : '') + '> ' + esc(t('internalOnly')) + '</label>' : '') +
				'</div>' +

				'<section class="kwp-sec"><h3>' + esc(t('description')) + '</h3>' +
					(editable
						? '<div class="kwp-desc-view" data-action="desc-edit" data-kwp-stored tabindex="0" role="button" title="' + esc(t('editDescription')) + '">' + (task.description ? descHtml(task.description) : '<span class="kwp-placeholder">' + esc(t('editDescription')) + '</span>') + '</div>'
						: '<div class="kwp-desc-view" data-kwp-stored>' + descHtml(task.description || '') + '</div>') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('assignees')) + '</h3><div class="kwp-assignee-list">' + (assigneeBoxes || '<div class="kwp-empty-sm">' + esc(t('noMembers')) + '</div>') + '</div></section>' +

				'<section class="kwp-sec"><h3>' + esc(t('labels')) + '</h3><div class="kwp-label-chips">' + (labelChips || '<div class="kwp-empty-sm">' + esc(t('noLabels')) + '</div>') + '</div></section>' +

				'<section class="kwp-sec"><h3>' + esc(t('checklist')) + ' <span class="kwp-muted">' + clDone + '/' + cl.length + '</span></h3>' +
					(cl.length ? '<div class="kwp-progress"><div class="kwp-progress-bar" style="width:' + clPct + '%"></div></div>' : '') +
					'<div class="kwp-cl-list">' + clHtml + '</div>' +
					(editable ? '<div class="kwp-inline-add"><input type="text" data-qa-input="cl" placeholder="' + esc(t('addChecklistItem')) + '" aria-label="' + esc(t('newChecklistItem')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="cl-add">' + esc(t('add')) + '</button></div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('attachments')) + '</h3><div class="kwp-att-list">' + (attHtml || '<div class="kwp-empty-sm">—</div>') + '</div>' +
					(editable ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="att-add">+ ' + esc(t('addAttachment')) + '</button>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('subtasks')) + '</h3><div class="kwp-sub-list">' + (subHtml || '<div class="kwp-empty-sm">—</div>') + '</div>' +
					(editable ? '<div class="kwp-inline-add"><input type="text" data-qa-input="sub" placeholder="' + esc(t('addSubtask')) + '" aria-label="' + esc(t('newSubtask')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="sub-add">' + esc(t('add')) + '</button></div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('customFields')) + '</h3><div class="kwp-cf-list">' + (cfRows || '<div class="kwp-empty-sm">—</div>') + '</div>' +
					(editable ? '<div class="kwp-inline-add"><input type="text" data-qa-input="cf-key" placeholder="' + esc(t('fieldName')) + '" aria-label="' + esc(t('fieldName')) + '"><input type="text" data-qa-input="cf-val" placeholder="' + esc(t('fieldValue')) + '" aria-label="' + esc(t('fieldValueLabel')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="cf-add">' + esc(t('add')) + '</button></div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('dependencies')) + '</h3><div class="kwp-dep-list">' + (depHtml || '<div class="kwp-empty-sm">—</div>') + '</div>' +
					(editable ? '<div class="kwp-inline-add"><input type="number" min="1" data-qa-input="dep" placeholder="' + esc(t('addDependency')) + '" aria-label="' + esc(t('blockingTaskId')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="dep-add">' + esc(t('add')) + '</button></div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('coverImage')) + '</h3>' +
					(task.cover_image_url ? '<div class="kwp-cover-preview"><img src="' + esc(task.cover_image_url) + '" alt=""></div>' : '') +
					(editable ? '<div class="kwp-btn-row"><button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="cover-set">' + esc(t('setCover')) + '</button>' +
					(task.cover_image_id ? '<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-action="cover-remove">' + esc(t('removeCover')) + '</button>' : '') + '</div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('linkedPost')) + '</h3>' +
					(task.linked_post_id
						? '<div class="kwp-post-link"><span aria-hidden="true">🔗</span> <a href="' + esc(App.config.adminUrl.replace(/\/$/, '') + '/post.php?post=' + task.linked_post_id + '&action=edit') + '">' + esc(task.linked_post_title || ('#' + task.linked_post_id)) + '</a>' +
							(editable ? ' <button type="button" class="kwp-link kwp-link-danger" data-action="post-unlink">' + esc(t('remove')) + '</button>' : '') + '</div>'
						: (editable ? '<div class="kwp-inline-add"><input type="number" min="1" data-qa-input="post" placeholder="' + esc(t('postId')) + '" aria-label="' + esc(t('postId')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="post-link">' + esc(t('linkPost')) + '</button></div>' : '<div class="kwp-empty-sm">—</div>')) +
				'</section>' +

				(editable ? '<section class="kwp-sec"><h3>' + esc(t('recurring')) + '</h3><div class="kwp-panel-grid">' +
					'<label class="kwp-field"><span>' + esc(t('recurrence')) + '</span><select data-pa="recurring_freq">' +
						'<option value="">' + esc(t('never')) + '</option>' +
						['daily', 'weekly', 'monthly'].map(function (f) { return '<option value="' + f + '"' + (rec.frequency === f ? ' selected' : '') + '>' + esc(t(f)) + '</option>'; }).join('') +
					'</select></label>' +
					'<label class="kwp-field"><span>' + esc(t('nextRun')) + '</span><input type="date" data-pa="recurring_next" value="' + esc(rec.next_run || '') + '"></label>' +
				'</div></section>' : '') +

				'<section class="kwp-sec"><h3>' + esc(t('shareLink')) + '</h3><div class="kwp-inline-add"><input type="text" readonly value="' + esc(shareUrl) + '" data-qa-input="share" aria-label="' + esc(t('shareLink')) + '"><button type="button" class="kwp-btn kwp-btn-sm" data-action="copy-share">' + esc(t('copy')) + '</button></div></section>' +

				'<section class="kwp-sec"><h3>' + esc(t('comments')) + ' <span class="kwp-muted">' + comments.length + '</span></h3>' +
					'<div class="kwp-comments">' + commentsHtml + '</div>' +
					(App.canComment() ? '<div class="kwp-comment-add">' +
						'<textarea data-qa-input="comment" rows="2" placeholder="' + esc(t('addComment')) + '" aria-label="' + esc(t('addComment')) + '">' + esc(draft ? draft.text : '') + '</textarea>' +
						'<div class="kwp-mention-drop" hidden></div>' +
						'<div class="kwp-comment-add-foot">' +
							(canInternal ? '<label class="kwp-check"><input type="checkbox" data-qa-input="comment-internal"' + (draft && draft.internal ? ' checked' : '') + '> ' + esc(t('internalComment')) + '</label>' : '<span></span>') +
							'<button type="button" class="kwp-btn kwp-btn-primary kwp-btn-sm" data-action="comment-add">' + esc(t('postComment')) + '</button>' +
						'</div></div>' : '') +
				'</section>' +

				'<section class="kwp-sec"><h3>' + esc(t('activity')) + '</h3><div class="kwp-activity">' + activityHtml + '</div></section>' +
			'</div>';

		neutralizeStored(panel);
		panel.setAttribute('data-task-id', String(task.id));
		bindPanelEvents(panel, task);
		restoreFocus(panel, focusState);
	}

	function shareLinkFor(task) {
		// The page the board is on (wp-admin board screen or the front-end page
		// with the shortcode), so members without wp-admin access can open it.
		var url = String(window.location.href).split('#')[0]
			.replace(/([?&])task=\d+(&|$)/, function (m, pre, post) { return post ? pre : ''; });
		return url + (url.indexOf('?') === -1 ? '?' : '&') + 'task=' + task.id;
	}

	function activityLabel(action) {
		// Keys without separators also match rows logged before dots were kept.
		var map = {
			'taskcreated': t('taskCreated'),
			'taskupdated': t('taskUpdated'),
			'taskmoved': t('taskMoved'),
			'commentadded': t('commentAdded')
		};
		return map[String(action).replace(/[._]/g, '')] || String(action).replace(/[._]/g, ' ');
	}

	function activityActor(a) {
		if (a.user && a.user.id) {
			return a.user.name;
		}
		if (a.agent && 0 === a.agent.indexOf('mcp:')) {
			return a.agent.slice(4);
		}
		return a.agent === 'ai' ? t('ai') : (a.user ? a.user.name : t('authorUnknown'));
	}

	/* ------------------------------------------------------------------ */
	/* Panel events                                                          */
	/* ------------------------------------------------------------------ */

	function bindPanelEvents(panel, task) {
		var taskId = task.id;

		// Simple field changes (debounced for text inputs).
		var saveField = debounce(function (input) {
			var key = input.getAttribute('data-pa');
			var data = {};
			if (key === 'title') {
				var v = input.value.trim();
				if (!v || v === task.title) {
					return;
				}
				data.title = v;
			} else if (key === 'stage_id') {
				var newStage = parseInt(input.value, 10);
				if (newStage === task.stage_id) {
					return;
				}
				moveTaskApi(taskId, newStage, 999999).then(function () {
					toast(t('saved'));
				});
				return;
			} else if (key === 'priority') {
				data.priority = input.value;
			} else if (key === 'start_date' || key === 'due_date') {
				data[key] = input.value || null;
			} else if (key === 'swimlane') {
				data.swimlane = input.value;
			} else if (key === 'internal_only') {
				data.internal_only = input.checked;
			} else if (key === 'recurring_freq' || key === 'recurring_next') {
				var freq = $('[data-pa="recurring_freq"]', panel).value;
				var next = $('[data-pa="recurring_next"]', panel).value;
				data.recurring = freq ? { frequency: freq, next_run: next || todayStr() } : null;
			} else if (key === 'assignee') {
				var checked = $all('[data-pa="assignee"]:checked', panel).map(function (c) { return String(c.value); });
				data.assignees = checked;
			} else {
				return;
			}
			updateTaskField(taskId, data, { keepPanel: key === 'title' }).then(function () {
				if (key !== 'title') {
					toast(t('saved'));
				}
			}).catch(function () {});
		}, 600);

		$all('[data-pa]', panel).forEach(function (input) {
			var key = input.getAttribute('data-pa');
			if (key === 'assignee') {
				input.addEventListener('change', function () { saveField(input); });
			} else if (input.type === 'checkbox' || input.tagName === 'SELECT' || input.type === 'date') {
				input.addEventListener('change', function () { saveField(input); });
			} else {
				input.addEventListener('input', function () { saveField(input); });
				input.addEventListener('change', function () { saveField(input); });
			}
		});

		// Description inline editor.
		var descView = $('.kwp-desc-view', panel);
		if (descView && descView.hasAttribute('data-action')) {
			descView.addEventListener('click', startDescEdit);
			descView.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					startDescEdit();
				}
			});
		}
		function startDescEdit() {
			if (!App.canEdit() || $('.kwp-desc-edit', panel)) {
				return;
			}
			var ta = document.createElement('textarea');
			ta.className = 'kwp-desc-edit';
			ta.rows = 5;
			ta.setAttribute('aria-label', t('description'));
			ta.value = task.description || '';
			descView.replaceWith(ta);
			ta.focus();
			var done = false;
			function finish(save, refocus) {
				if (done) {
					return;
				}
				done = true;
				if (save && ta.value !== (task.description || '')) {
					updateTaskField(taskId, { description: ta.value }).then(function () {
						toast(t('saved'));
					}).catch(function () {
						renderPanelBody(panelTask());
					});
				} else {
					renderPanelBody(panelTask());
					// Escape: back to the description, not to the panel itself.
					var view = refocus ? $('.kwp-desc-view', panel) : null;
					if (view) {
						view.focus();
					}
				}
			}
			ta.addEventListener('blur', function () { finish(true); });
			ta.addEventListener('keydown', function (e) {
				if (e.key === 'Escape') {
					// The textarea is gone by the time the event bubbles, so the
					// shell's "Escape in a field" check can't see it: stop here,
					// or the same key closes the whole panel.
					e.stopPropagation();
					finish(false, true);
				}
			});
		}

		// @mention autocomplete in the comment box.
		var commentBox = $('[data-qa-input="comment"]', panel);
		if (commentBox) {
			var rememberDraft = function () {
				var ib = $('[data-qa-input="comment-internal"]', panel);
				App.commentDraft = commentBox.value ? { taskId: taskId, text: commentBox.value, internal: !!(ib && ib.checked) } : null;
			};
			commentBox.addEventListener('input', rememberDraft);
			var internalBox = $('[data-qa-input="comment-internal"]', panel);
			if (internalBox) {
				internalBox.addEventListener('change', rememberDraft);
			}
			var drop = $('.kwp-mention-drop', panel);
			commentBox.addEventListener('input', function () {
				var pos = commentBox.selectionStart;
				var before = commentBox.value.slice(0, pos);
				var m = before.match(/@([\w .-]*)$/);
				if (!m) {
					drop.hidden = true;
					return;
				}
				var q = m[1].toLowerCase();
				var matches = (App.board.members || []).filter(function (mem) {
					return mem.name.toLowerCase().indexOf(q) !== -1 && mem.id !== App.config.currentUserId;
				}).slice(0, 6);
				if (!matches.length) {
					drop.hidden = true;
					return;
				}
				drop.innerHTML = matches.map(function (mem) {
					return '<button type="button" class="kwp-mention-opt" data-uid="' + mem.id + '" data-uname="' + esc(mem.name) + '">' + avatarHtml(mem, 'sm', true) + ' ' + esc(mem.name) + '</button>';
				}).join('');
				drop.hidden = false;
				$all('.kwp-mention-opt', drop).forEach(function (btn) {
					btn.addEventListener('mousedown', function (e) {
						e.preventDefault();
						var uid = btn.getAttribute('data-uid');
						var token = '@[' + uid + '] ';
						commentBox.value = before.replace(/@[\w .-]*$/, token) + commentBox.value.slice(pos);
						drop.hidden = true;
						commentBox.focus();
					});
				});
			});
			commentBox.addEventListener('blur', function () {
				setTimeout(function () { drop.hidden = true; }, 200);
			});
		}
	}

	function wpMediaPicker(opts, cb) {
		// wp_localize_script sends false as "", so test for falsy, not === false.
		if ('canUpload' in App.config && !App.config.canUpload) {
			toast(t('noUploadPermission'), { kind: 'error' });
			return;
		}
		if (!(window.wp && wp.media)) {
			toast(t('noMediaLibrary'), { kind: 'error' });
			return;
		}
		var frame = wp.media({
			title: opts.title || t('addAttachment'),
			multiple: !!opts.multiple,
			library: { type: opts.type || '' }
		});
		frame.on('select', function () {
			var sel = frame.state().get('selection').toJSON();
			cb(sel);
		});
		frame.open();
	}

	function toggleReaction(taskId, commentId, emoji) {
		if (!App.canEdit()) {
			return;
		}
		// Reactions live in the task's custom_fields and the whole object is
		// saved, so start from the latest copy to keep other people's reactions.
		API.get('/tasks/' + taskId).then(function (fresh) {
			if (fresh && fresh.id) {
				App.tasks[taskId] = Object.assign({}, App.tasks[taskId] || {}, { custom_fields: fresh.custom_fields, updated_at: fresh.updated_at });
			}
			saveReaction(taskId, commentId, emoji);
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
		});
	}

	function saveReaction(taskId, commentId, emoji) {
		var task = App.tasks[taskId];
		var cf = Object.assign({}, task.custom_fields || {});
		var reactions = (cf._reactions && typeof cf._reactions === 'object' && !Array.isArray(cf._reactions)) ? Object.assign({}, cf._reactions) : {};
		var users = ((reactions[String(commentId)] && reactions[String(commentId)][emoji]) ? reactions[String(commentId)][emoji].slice() : []).map(function (u) { return String(u); });
		var me = String(App.config.currentUserId);
		var ix = users.indexOf(me);
		if (ix === -1) {
			users.push(me);
		} else {
			users.splice(ix, 1);
		}
		reactions[String(commentId)] = Object.assign({}, reactions[String(commentId)] || {});
		if (users.length) {
			reactions[String(commentId)][emoji] = users;
		} else {
			delete reactions[String(commentId)][emoji];
		}
		if (!Object.keys(reactions[String(commentId)]).length) {
			delete reactions[String(commentId)];
		}
		cf._reactions = reactions;
		updateTaskField(taskId, { custom_fields: cf }, { keepPanel: true }).then(function (updated) {
			// Re-render just the comments section.
			API.get('/tasks/' + taskId + '/comments').then(function (list) {
				App.commentsCache[taskId] = list || [];
				var panel = $('#kwp-panel', App.el);
				var wrap = $('.kwp-comments', panel);
				if (wrap) {
					keepFocus(panel, function () {
						wrap.innerHTML = (list || []).map(function (c) { return commentHtml(updated, c); }).join('');
					});
				}
			}).catch(function () {});
		}).catch(function () {});
	}

	/* ------------------------------------------------------------------ */
	/* Shell events (delegation)                                             */
	/* ------------------------------------------------------------------ */

	function bindShellEvents() {
		var el = App.el;

		el.addEventListener('click', function (e) {
			var target = actionTarget(e.target);
			if (!target) {
				return;
			}
			var action = target.getAttribute('data-action');
			var id = target.getAttribute('data-id');

			// A second click on a popover's button closes it.
			if (popoverEl && target.hasAttribute('data-popover-anchor') && target.getAttribute('aria-expanded') === 'true') {
				closePopover(true);
				return;
			}

			if (action === 'open-task') {
				// Don't open when the click was the start of a drag (handled separately),
				// or when clicking interactive children. The open-task element itself
				// may be a button (table title, calendar chip, dependency link).
				var inner = e.target.closest('button, a, input, textarea, select');
				if (inner && inner !== target) {
					return;
				}
				openPanel(parseInt(id, 10));
			} else if (action === 'view-switch') {
				App.currentView = target.getAttribute('data-view');
				$all('.kwp-tab', el).forEach(function (tab) {
					tab.classList.toggle('is-active', tab === target);
					tab.setAttribute('aria-pressed', tab === target ? 'true' : 'false');
				});
				renderMain();
			} else if (action === 'quick-add') {
				showQuickAdd(target);
			} else if (action === 'table-sort') {
				var key = target.getAttribute('data-key');
				if (App.tableSort.key === key) {
					App.tableSort.dir *= -1;
				} else {
					App.tableSort = { key: key, dir: 1 };
				}
				renderMain();
			} else if (action === 'cal-prev' || action === 'cal-next') {
				App.calCursor.setMonth(App.calCursor.getMonth() + (action === 'cal-next' ? 1 : -1));
				renderMain();
			} else if (action === 'cal-day') {
				if (e.target.closest('.kwp-cal-chip')) {
					return; // chip has its own open-task action.
				}
				if (!App.canEdit()) {
					return;
				}
				var date = target.getAttribute('data-date');
				var title = window.prompt(t('taskTitle'), '');
				if (title && title.trim()) {
					var stageId = (App.board.stages || [])[0] ? App.board.stages[0].id : 0;
					API.post('/boards/' + App.config.boardId + '/tasks', { title: title.trim(), stage_id: stageId, due_date: date }).then(function (task) {
						App.tasks[task.id] = task;
						App.taskOrder.push(task.id);
						renderMain();
						renderHeaderCounts();
						toast(t('saved'));
					}).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				}
			} else if (action === 'rename-board') {
				var titleBtn = target;
				var input = document.createElement('input');
				input.type = 'text';
				input.className = 'kwp-board-title-input';
				input.value = App.board.name;
				input.setAttribute('aria-label', t('renameBoard'));
				var done = false;
				var finish = function (commit) {
					if (done) {
						return;
					}
					done = true;
					var name = input.value.trim();
					if (commit && name && name !== App.board.name) {
						API.put('/boards/' + App.config.boardId, { name: name }).then(function (b) {
							App.board = b;
							renderHeader();
							toast(t('boardRenamed'));
						}).catch(function (err) {
							renderHeader();
							toast((err && err.message) || t('loadError'), { kind: 'error' });
						});
					} else {
						renderHeader();
					}
				};
				input.addEventListener('keydown', function (ev) {
					if (ev.key === 'Enter') {
						ev.preventDefault();
						finish(true);
					} else if (ev.key === 'Escape') {
						finish(false);
					}
				});
				input.addEventListener('blur', function () { finish(true); });
				titleBtn.parentNode.replaceChild(input, titleBtn);
				input.focus();
				input.select();
			} else if (action === 'toggle-fav') {
				var fav = !isFav();
				API.put('/boards/' + App.config.boardId, { favorite: fav }).then(function (b) {
					App.board.favorite = !!b.favorite;
					target.classList.toggle('is-fav', App.board.favorite);
					target.setAttribute('aria-pressed', App.board.favorite ? 'true' : 'false');
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'archive-board') {
				if (!window.confirm(t('archiveBoardConfirm'))) {
					return;
				}
				API.post('/boards/' + App.config.boardId + '/archive', { archived: !App.board.archived }).then(function (b) {
					App.board = b;
					renderHeader();
					toast(t('boardArchived'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'manage-members') {
				openMembersPopover(target);
			} else if (action === 'ai-menu') {
				openAiMenu(target);
			} else if (action === 'board-settings') {
				openBoardSettingsPopover(target);
			} else if (action === 'ai-breakdown') {
				aiBreakdown(panelTask());
			} else if (action === 'ai-summarize-task') {
				aiSummarizeTask(panelTask());
			} else if (action === 'label-manager') {
				openLabelsPopover(target);
			} else if (action === 'stage-menu') {
				openStagePopover(target, parseInt(id, 10));
			} else if (action === 'stage-add') {
				openStagePopover(target, 0);
			} else if (action === 'views-menu') {
				openViewsPopover(target);
			} else if (action === 'panel-close') {
				closePanel();
			} else if (action === 'inline-title') {
				e.stopPropagation();
				inlineTitleEdit(target);
			} else if (action === 'toggle-watch') {
				var pt = panelTask();
				API.post('/tasks/' + pt.id + '/watch', {}).then(function (res) {
					pt.watchers = res.watchers;
					renderPanelBody(pt);
					toast(t('saved'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'archive-task') {
				var pt2 = panelTask();
				updateTaskField(pt2.id, { archived: pt2.archived ? 0 : 1 }).then(function () {
					toast(t('taskArchived'));
				}).catch(function () {});
			} else if (action === 'delete-task') {
				if (!window.confirm(t('deleteTaskConfirm'))) {
					return;
				}
				var delId = panelTask().id;
				API.del('/tasks/' + delId).then(function () {
					delete App.tasks[delId];
					App.taskOrder = App.taskOrder.filter(function (x) { return x !== delId; });
					closePanel();
					renderMain();
					renderHeaderCounts();
					toast(t('taskDeleted'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'toggle-label') {
				var task3 = panelTask();
				var labels = idToggle(task3.labels, id);
				updateTaskField(task3.id, { labels: labels }, { keepPanel: true }).then(function (updated) {
					renderPanelBody(updated);
				}).catch(function () {});
			} else if (action === 'cl-add') {
				var input = $('[data-qa-input="cl"]', $('#kwp-panel', el));
				addChecklistItem(input);
			} else if (action === 'cl-delete') {
				var task4 = panelTask();
				var clId = target.getAttribute('data-cl-id');
				var cl = (task4.checklist || []).filter(function (item) { return String(item.id) !== String(clId); });
				updateTaskField(task4.id, { checklist: cl }).catch(function () {});
			} else if (action === 'sub-add') {
				var sinput = $('[data-qa-input="sub"]', $('#kwp-panel', el));
				var stitle = sinput.value.trim();
				if (!stitle) {
					return;
				}
				var pt3 = panelTask();
				API.post('/boards/' + App.config.boardId + '/tasks', { title: stitle, stage_id: pt3.stage_id, parent_id: pt3.id }).then(function (sub) {
					App.tasks[sub.id] = sub;
					return API.get('/tasks/' + pt3.id + '?include_subtasks=1');
				}).then(function (fresh) {
					App.tasks[fresh.id] = fresh;
					renderPanelBody(fresh);
					toast(t('saved'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'cf-add') {
				var kInput = $('[data-qa-input="cf-key"]', $('#kwp-panel', el));
				var vInput = $('[data-qa-input="cf-val"]', $('#kwp-panel', el));
				var key = kInput.value.trim();
				if (!key || key === '_reactions') {
					return;
				}
				var task5 = panelTask();
				var cf = Object.assign({}, task5.custom_fields || {});
				cf[key] = vInput.value;
				updateTaskField(task5.id, { custom_fields: cf }).catch(function () {});
			} else if (action === 'cf-remove') {
				var task6 = panelTask();
				var cf2 = Object.assign({}, task6.custom_fields || {});
				delete cf2[target.getAttribute('data-key')];
				updateTaskField(task6.id, { custom_fields: cf2 }).catch(function () {});
			} else if (action === 'dep-add') {
				var dInput = $('[data-qa-input="dep"]', $('#kwp-panel', el));
				var depId = parseInt(dInput.value, 10);
				var task7 = panelTask();
				if (!depId || depId === task7.id) {
					return;
				}
				var deps = (task7.dependencies || []).map(function (d) { return String(d); });
				if (!idIn(deps, depId)) {
					deps.push(String(depId));
				}
				updateTaskField(task7.id, { dependencies: deps }).catch(function () {});
			} else if (action === 'dep-remove') {
				var task8 = panelTask();
				var deps2 = (task8.dependencies || []).map(function (d) { return String(d); }).filter(function (d) { return d !== String(id); });
				updateTaskField(task8.id, { dependencies: deps2 }).catch(function () {});
			} else if (action === 'att-add') {
				wpMediaPicker({ multiple: true, title: t('addAttachment') }, function (files) {
					var task9 = panelTask();
					var atts = (task9.attachments || []).slice();
					files.forEach(function (f) {
						atts.push({ id: f.id, url: f.url, filename: f.filename || f.title });
					});
					updateTaskField(task9.id, { attachments: atts }).catch(function () {});
				});
			} else if (action === 'att-remove') {
				var task10 = panelTask();
				var atts2 = (task10.attachments || []).slice();
				atts2.splice(parseInt(target.getAttribute('data-index'), 10), 1);
				updateTaskField(task10.id, { attachments: atts2 }).catch(function () {});
			} else if (action === 'cover-set') {
				wpMediaPicker({ multiple: false, title: t('coverImage'), type: 'image' }, function (files) {
					if (files.length) {
						updateTaskField(panelTask().id, { cover_image_id: files[0].id }).catch(function () {});
					}
				});
			} else if (action === 'cover-remove') {
				updateTaskField(panelTask().id, { cover_image_id: 0 }).catch(function () {});
			} else if (action === 'post-link') {
				var pInput = $('[data-qa-input="post"]', $('#kwp-panel', el));
				var postId = parseInt(pInput.value, 10);
				if (postId) {
					updateTaskField(panelTask().id, { linked_post_id: postId }).catch(function () {});
				}
			} else if (action === 'post-unlink') {
				updateTaskField(panelTask().id, { linked_post_id: 0 }).catch(function () {});
			} else if (action === 'comment-add') {
				submitComment();
			} else if (action === 'edit-comment') {
				startCommentEdit(parseInt(id, 10));
			} else if (action === 'delete-comment') {
				if (!window.confirm(t('deleteCommentConfirm'))) {
					return;
				}
				var cid = parseInt(id, 10);
				API.del('/comments/' + cid).then(function () {
					App.commentsCache[panelTask().id] = (App.commentsCache[panelTask().id] || []).filter(function (c) { return c.id !== cid; });
					renderPanelBody(panelTask());
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			} else if (action === 'react-menu') {
				openReactMenu(target, parseInt(id, 10));
			} else if (action === 'toggle-reaction') {
				toggleReaction(panelTask().id, parseInt(target.getAttribute('data-comment-id'), 10), target.getAttribute('data-emoji'));
			} else if (action === 'copy-share') {
				var shareInput = $('[data-qa-input="share"]', $('#kwp-panel', el));
				shareInput.select();
				try {
					document.execCommand('copy');
				} catch (err) {}
				if (navigator.clipboard) {
					navigator.clipboard.writeText(shareInput.value).catch(function () {});
				}
				toast(t('copied'));
			} else if (action === 'desc-edit') {
				// handled by direct binding; ignore here.
			}
		});

		// Keyboard: Enter/Space on rows.
		el.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && App.panelTaskId) {
				// Escape inside a field cancels that field, not the panel.
				if (e.target.closest && e.target.closest('#kwp-panel') && /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName)) {
					return;
				}
				closePanel();
				return;
			}
			var target = actionTarget(e.target);
			if (!target) {
				return;
			}
			var action = target.getAttribute('data-action');
			if ((e.key === 'Enter' || e.key === ' ') && (action === 'open-task' || action === 'inline-title' || action === 'desc-edit')) {
				if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') {
					return;
				}
				e.preventDefault();
				target.click();
			}
		});

		// Overlay click closes panel.
		el.addEventListener('click', function (e) {
			if (e.target.id === 'kwp-panel-overlay') {
				closePanel();
			}
		});

		// The panel is modal: Tab wraps inside it. inert on the board covers
		// the rest of the app; this also covers the page around the app and
		// browsers without inert.
		var panelEl = $('#kwp-panel', el);
		panelEl.addEventListener('keydown', function (e) {
			if (App.panelTaskId) {
				trapTab(e, panelEl);
			}
		});

		// Checklist toggle + inline-add Enter keys (delegated).
		el.addEventListener('change', function (e) {
			var pa = e.target.getAttribute && e.target.getAttribute('data-pa');
			if (pa === 'cl-toggle' && App.panelTaskId) {
				var row = e.target.closest('.kwp-cl-item');
				var task = panelTask();
				var cl = (task.checklist || []).map(function (item) {
					if (String(item.id) === String(row.getAttribute('data-cl-id'))) {
						return { id: item.id, text: item.text, done: e.target.checked ? 1 : 0 };
					}
					return item;
				});
				updateTaskField(task.id, { checklist: cl }, { keepPanel: true }).then(function (updated) {
					renderPanelBody(updated);
				}).catch(function () {});
			}
		});
		el.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' && e.target.getAttribute && e.target.getAttribute('data-qa-input')) {
				var kind = e.target.getAttribute('data-qa-input');
				// Enter in an inline add box does what its button does.
				var enterAction = { sub: 'sub-add', 'cf-key': 'cf-add', 'cf-val': 'cf-add', dep: 'dep-add', post: 'post-link' }[kind];
				if (kind === 'cl') {
					e.preventDefault();
					addChecklistItem(e.target);
				} else if (enterAction && !e.isComposing) {
					var row = e.target.closest('.kwp-inline-add');
					var btn = row && row.querySelector('[data-action="' + enterAction + '"]');
					if (btn) {
						e.preventDefault();
						btn.click();
					}
				} else if (kind === 'comment' && (e.ctrlKey || e.metaKey)) {
					e.preventDefault();
					submitComment();
				}
			}
		});
	}

	function addChecklistItem(input) {
		if (!input) {
			return;
		}
		var text = input.value.trim();
		if (!text || !App.panelTaskId) {
			return;
		}
		var task = panelTask();
		var cl = (task.checklist || []).slice();
		cl.push({ id: 'cl' + Date.now(), text: text, done: 0 });
		input.value = '';
		updateTaskField(task.id, { checklist: cl }).catch(function () {});
	}

	function inlineTitleEdit(span) {
		if (!App.canEdit()) {
			return;
		}
		var taskId = parseInt(span.getAttribute('data-id'), 10);
		var task = App.tasks[taskId];
		var input = document.createElement('input');
		input.type = 'text';
		input.className = 'kwp-inline-title-input';
		input.setAttribute('aria-label', t('taskTitleLabel'));
		input.value = task.title;
		span.replaceWith(input);
		input.focus();
		input.select();
		var done = false;
		function finish(save) {
			if (done) {
				return;
			}
			done = true;
			var v = input.value.trim();
			if (save && v && v !== task.title) {
				API.put('/tasks/' + taskId, { title: v }).then(function (updated) {
					App.tasks[taskId] = updated;
					renderMain();
					toast(t('saved'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
					renderMain();
				});
			} else {
				renderMain();
			}
		}
		input.addEventListener('blur', function () { finish(true); });
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Enter') {
				finish(true);
			} else if (e.key === 'Escape') {
				finish(false);
			}
			e.stopPropagation();
		});
	}

	function submitComment() {
		var panel = $('#kwp-panel', App.el);
		var box = $('[data-qa-input="comment"]', panel);
		var content = box.value.trim();
		if (!content || !App.panelTaskId) {
			return;
		}
		var internalBox = $('[data-qa-input="comment-internal"]', panel);
		var mentions = extractMentions(content);
		box.disabled = true;
		API.post('/tasks/' + App.panelTaskId + '/comments', {
			content: content,
			internal: internalBox && internalBox.checked ? true : false,
			mentions: mentions
		}).then(function (comment) {
			var list = App.commentsCache[App.panelTaskId] || [];
			list.push(comment);
			App.commentsCache[App.panelTaskId] = list;
			App.commentDraft = null;
			box.value = '';
			var task = panelTask();
			task.comments_count = (task.comments_count || 0) + 1;
			renderPanelBody(task);
			toast(t('saved'));
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
			box.disabled = false;
		});
	}

	function startCommentEdit(commentId) {
		var panel = $('#kwp-panel', App.el);
		var wrap = $('.kwp-comment[data-comment-id="' + commentId + '"]', panel);
		if (!wrap || $('.kwp-comment-edit', wrap)) {
			return;
		}
		var list = App.commentsCache[App.panelTaskId] || [];
		var comment = null;
		list.forEach(function (c) { if (c.id === commentId) { comment = c; } });
		if (!comment) {
			return;
		}
		var body = $('.kwp-comment-body', wrap);
		var ta = document.createElement('textarea');
		ta.className = 'kwp-comment-edit';
		ta.rows = 3;
		ta.setAttribute('aria-label', t('editComment'));
		// Keep @[id] tokens as they are: they are how mentions are stored.
		ta.value = comment.content;
		var btns = document.createElement('div');
		btns.className = 'kwp-comment-edit-actions';
		btns.innerHTML = '<button type="button" class="kwp-btn kwp-btn-primary kwp-btn-sm" data-ce="save">' + esc(t('update')) + '</button> ' +
			'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-ce="cancel">' + esc(t('cancel')) + '</button>';
		body.innerHTML = '';
		body.appendChild(ta);
		body.appendChild(btns);
		ta.focus();
		btns.addEventListener('click', function (e) {
			var ce = e.target.getAttribute('data-ce');
			if (ce === 'cancel') {
				renderPanelBody(panelTask());
			} else if (ce === 'save') {
				var v = ta.value.trim();
				if (!v) {
					return;
				}
				API.put('/comments/' + commentId, { content: v }).then(function (updated) {
					list.forEach(function (c, i) { if (c.id === commentId) { list[i] = updated; } });
					renderPanelBody(panelTask());
					toast(t('saved'));
				}).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			}
		});
	}

	function openReactMenu(anchor, commentId) {
		var emojis = ['👍', '❤️', '🎉', '👀', '✅', '😄'];
		openPopover(anchor, '<div class="kwp-react-menu">' + emojis.map(function (em) {
			return '<button type="button" class="kwp-react-opt" data-emoji="' + em + '">' + em + '</button>';
		}).join('') + '</div>', function (pop) {
			$all('.kwp-react-opt', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					closePopover();
					toggleReaction(panelTask().id, commentId, btn.getAttribute('data-emoji'));
				});
			});
		}, t('react'));
	}

	/* ------------------------------------------------------------------ */
	/* Stage popover (add, rename, WIP limit, reorder, delete)               */
	/* ------------------------------------------------------------------ */

	function reloadStages(tasksToo) {
		closePopover();
		return API.get('/boards/' + App.config.boardId).then(function (board) {
			App.board = board;
			return tasksToo ? refreshTasks() : null;
		}).then(function () {
			renderMain();
		}).catch(function (err) {
			toast((err && err.message) || t('loadError'), { kind: 'error' });
		});
	}

	/* Board setting stage_post_sync: { stage_id: post_status }. */
	function postSyncMap() {
		var map = boardSettings().stage_post_sync;
		return (map && typeof map === 'object' && !Array.isArray(map)) ? map : {};
	}

	function postSyncFor(stageId) {
		var v = postSyncMap()[String(stageId)];
		return ['draft', 'pending', 'publish', 'private'].indexOf(v) !== -1 ? v : '';
	}

	function openStagePopover(anchor, stageId) {
		var stages = App.board.stages || [];
		var idx = -1;
		stages.forEach(function (s, i) {
			if (s.id === stageId) {
				idx = i;
			}
		});
		var stage = idx >= 0 ? stages[idx] : null;
		var html = '<div class="kwp-pop-title">' + esc(stage ? t('stageOptions') : t('addStage')) + '</div>' +
			'<label class="kwp-pop-field">' + esc(t('stageName')) + '<input type="text" data-stage-name value="' + esc(stage ? stage.name : '') + '"></label>' +
			'<label class="kwp-pop-field">' + esc(t('stageColor')) + '<input type="color" data-stage-color value="' + esc(hex6(stage && stage.color, '#64748b')) + '"></label>' +
			'<label class="kwp-pop-field">' + esc(t('wipLimit')) + '<input type="number" min="0" step="1" data-stage-wip value="' + (stage ? (stage.wip_limit || 0) : 0) + '"></label>' +
			'<p class="kwp-hint">' + esc(t('wipLimitHint')) + '</p>' +
			(stage && App.canManage() ? '<label class="kwp-pop-field">' + esc(t('postSync')) + '<select data-stage-post-sync>' +
				[['', 'postSyncNone'], ['draft', 'postStatusDraft'], ['pending', 'postStatusPending'], ['publish', 'postStatusPublish'], ['private', 'postStatusPrivate']].map(function (o) {
					return '<option value="' + o[0] + '"' + (postSyncFor(stage.id) === o[0] ? ' selected' : '') + '>' + esc(t(o[1])) + '</option>';
				}).join('') + '</select></label>' : '') +
			'<div class="kwp-pop-actions"><button type="button" class="kwp-btn kwp-btn-sm kwp-btn-primary" data-stage-save>' + esc(stage ? t('save') : t('add')) + '</button></div>' +
			(stage ? '<div class="kwp-pop-actions">' +
				'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-ghost" data-stage-move="-1"' + (idx === 0 ? ' disabled' : '') + '>' + esc(t('moveLeft')) + '</button>' +
				'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-ghost" data-stage-move="1"' + (idx === stages.length - 1 ? ' disabled' : '') + '>' + esc(t('moveRight')) + '</button>' +
				'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-ghost kwp-btn-danger" data-stage-delete' + (stages.length < 2 ? ' disabled' : '') + '>' + esc(t('deleteStage')) + '</button>' +
			'</div>' : '');

		openPopover(anchor, html, function (pop) {
			var nameInput = $('[data-stage-name]', pop);
			var colorInput = $('[data-stage-color]', pop);
			// A color input always has a value, so only send it for a new stage
			// or when the user picked one. Saving a name or WIP change leaves
			// the stored color alone.
			var colorTouched = !stage;
			colorInput.addEventListener('input', function () { colorTouched = true; });
			nameInput.focus();

			function save() {
				var name = nameInput.value.trim();
				if (!name) {
					return;
				}
				var body = { name: name, wip_limit: Math.max(0, parseInt($('[data-stage-wip]', pop).value, 10) || 0) };
				if (colorTouched) {
					body.color = colorInput.value;
				}
				var req = stage
					? API.put('/stages/' + stage.id, body)
					: API.post('/boards/' + App.config.boardId + '/stages', body);
				req.then(function () { return reloadStages(false); }).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			}

			$('[data-stage-save]', pop).addEventListener('click', save);

			var syncSel = $('[data-stage-post-sync]', pop);
			if (syncSel) {
				syncSel.addEventListener('change', function () {
					var map = Object.assign({}, postSyncMap());
					if (syncSel.value) {
						map[String(stage.id)] = syncSel.value;
					} else {
						delete map[String(stage.id)];
					}
					syncSel.disabled = true;
					saveBoardSettings({ stage_post_sync: map }).then(function () {
						syncSel.disabled = false;
						toast(t('saved'));
					}).catch(function (err) {
						syncSel.disabled = false;
						syncSel.value = postSyncFor(stage.id);
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			}
			nameInput.addEventListener('keydown', function (e) {
				if (e.key === 'Enter') {
					save();
				}
			});

			$all('[data-stage-move]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var to = idx + parseInt(btn.getAttribute('data-stage-move'), 10);
					var ids = stages.map(function (s) { return s.id; });
					ids.splice(to, 0, ids.splice(idx, 1)[0]);
					API.post('/boards/' + App.config.boardId + '/stages/reorder', { ordered_ids: ids }).then(function () {
						return reloadStages(false);
					}).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});

			var delBtn = $('[data-stage-delete]', pop);
			if (delBtn) {
				delBtn.addEventListener('click', function () {
					if (!window.confirm(t('deleteStageConfirm'))) {
						return;
					}
					API.del('/stages/' + stage.id).then(function () {
						return reloadStages(true);
					}).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Board settings (manager): swimlanes                                   */
	/* ------------------------------------------------------------------ */

	function boardSettings() {
		var st = App.board && App.board.settings;
		return (st && typeof st === 'object' && !Array.isArray(st)) ? st : {};
	}

	/* The board update route replaces the whole settings object, so send
	 * the current settings with the change applied. */
	function saveBoardSettings(patch) {
		var settings = Object.assign({}, boardSettings(), patch);
		return API.put('/boards/' + App.config.boardId, { settings: settings }).then(function (b) {
			if (b && b.id) {
				App.board = b;
			}
			return b;
		});
	}

	function openBoardSettingsPopover(anchor) {
		var html = '<div class="kwp-pop-title">' + esc(t('boardSettings')) + '</div>' +
			'<label class="kwp-check"><input type="checkbox" data-bs-swimlanes' + (swimlanesEnabled() ? ' checked' : '') + '> ' + esc(t('showSwimlanes')) + '</label>';
		openPopover(anchor, html, function (pop) {
			var box = $('[data-bs-swimlanes]', pop);
			box.addEventListener('change', function () {
				box.disabled = true;
				saveBoardSettings({ swimlanes: box.checked }).then(function () {
					box.disabled = false;
					renderMain();
					if (App.panelTaskId && panelTask() && !App.panelDirty) {
						renderPanelBody(panelTask());
					}
					toast(t('saved'));
				}).catch(function (err) {
					box.disabled = false;
					box.checked = swimlanesEnabled();
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* AI tools                                                              */
	/* ------------------------------------------------------------------ */

	var dialogEl = null;
	var dialogInert = null;

	var dialogReturnFocus = null;
	function closeDialog() {
		if (dialogEl && dialogEl.parentNode) {
			dialogEl.parentNode.removeChild(dialogEl);
		}
		dialogEl = null;
		undoInert(dialogInert);
		dialogInert = null;
		// Give focus back to what opened the dialog, so Escape keeps working in
		// the panel. It may have been re-rendered while the dialog was open.
		var back = liveElement(dialogReturnFocus);
		dialogReturnFocus = null;
		if (back && back.focus) {
			back.focus();
		}
	}

	/* A simple modal inside the app. Buttons use data-dlg, not data-action,
	 * so the shell's click handler ignores them. */
	function openDialog(title, bodyHtml, onMount) {
		closeDialog();
		var opener = document.activeElement;
		closePopover();
		if (!opener || !document.contains(opener)) {
			opener = document.activeElement; // was in the popover: its button now has focus
		}
		dialogReturnFocus = opener && opener !== document.body ? opener : null;
		var wrap = document.createElement('div');
		wrap.className = 'kwp-dialog-overlay';
		wrap.innerHTML = '<div class="kwp-dialog" role="dialog" aria-modal="true" tabindex="-1" aria-label="' + esc(title) + '">' +
			'<div class="kwp-dialog-head"><h2 class="kwp-dialog-title">' + esc(title) + '</h2>' +
			'<button type="button" class="kwp-dialog-close" data-dlg="close" aria-label="' + esc(t('close')) + '">×</button></div>' +
			'<div class="kwp-dialog-body">' + bodyHtml + '</div></div>';
		App.el.appendChild(wrap);
		dialogEl = wrap;
		// Modal: the board and the task panel behind it are inert, Tab wraps inside.
		dialogInert = inertOutside(wrap);
		wrap.addEventListener('click', function (e) {
			if (e.target === wrap || e.target.closest('[data-dlg="close"]')) {
				closeDialog();
			}
		});
		wrap.addEventListener('keydown', function (e) {
			e.stopPropagation();
			if (e.key === 'Escape') {
				closeDialog();
				return;
			}
			trapTab(e, $('.kwp-dialog', wrap));
		});
		if (onMount) {
			onMount(wrap);
		}
		var focus = $('textarea, input, select, .kwp-dialog-close', wrap);
		if (focus) {
			focus.focus();
		}
		return wrap;
	}

	function dialogStatus(dlg, html) {
		var st = $('.kwp-dialog-status', dlg);
		if (st) {
			st.innerHTML = html;
		}
	}

	function workingHtml() {
		return '<span class="kwp-spinner"></span><span>' + esc(t('aiWorking')) + '</span>';
	}

	function errorHtml(err) {
		return '<span class="kwp-dialog-error" role="alert">' + esc((err && err.message) || t('loadError')) + '</span>';
	}

	function openAiMenu(anchor) {
		var html = '<div class="kwp-pop-title">' + esc(t('ai')) + '</div>' +
			'<div class="kwp-pop-menu">' +
			'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-ai="text-to-tasks">' + esc(t('aiTextToTasks')) + '</button>' +
			'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-ai="board-summary">' + esc(t('aiSummarizeBoard')) + '</button>' +
			'</div>';
		openPopover(anchor, html, function (pop) {
			$all('[data-ai]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var which = btn.getAttribute('data-ai');
					closePopover();
					if (which === 'text-to-tasks') {
						aiTextToTasks();
					} else {
						aiSummaryDialog(t('aiSummarizeBoard'), '/ai/board-summary', { board_id: App.config.boardId });
					}
				});
			});
		});
	}

	function aiTextToTasks() {
		var stageOpts = (App.board.stages || []).map(function (st) {
			return '<option value="' + st.id + '">' + esc(st.name) + '</option>';
		}).join('');
		var body = '<p class="kwp-hint">' + esc(t('aiTextToTasksHint')) + '</p>' +
			'<label class="kwp-pop-field">' + esc(t('aiNotes')) + '<textarea rows="8" data-dlg-text></textarea></label>' +
			'<label class="kwp-pop-field">' + esc(t('stage')) + '<select data-dlg-stage>' + stageOpts + '</select></label>' +
			'<div class="kwp-dialog-status" aria-live="polite"></div>' +
			'<div class="kwp-pop-actions"><button type="button" class="kwp-btn kwp-btn-primary kwp-btn-sm" data-dlg="submit">' + esc(t('aiCreateTasks')) + '</button>' +
			'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-dlg="close">' + esc(t('cancel')) + '</button></div>';
		openDialog(t('aiTextToTasks'), body, function (dlg) {
			var btn = $('[data-dlg="submit"]', dlg);
			btn.addEventListener('click', function () {
				var text = $('[data-dlg-text]', dlg).value.trim();
				if (!text) {
					$('[data-dlg-text]', dlg).focus();
					return;
				}
				// A disabled button loses focus; keep it in the dialog so Escape and Tab still work.
				$('.kwp-dialog', dlg).focus();
				btn.disabled = true;
				dialogStatus(dlg, workingHtml());
				API.post('/ai/text-to-tasks', {
					board_id: App.config.boardId,
					stage_id: parseInt($('[data-dlg-stage]', dlg).value, 10) || 0,
					text: text
				}).then(function (res) {
					var count = parseInt(res && res.count, 10) || 0;
					closeDialog();
					/* translators: %d: number of tasks created. */
					toast(sprintf(_n('%d task created.', '%d tasks created.', count, 'kanbanwp'), count));
					refreshTasks().catch(function () {});
				}).catch(function (err) {
					btn.disabled = false;
					dialogStatus(dlg, errorHtml(err));
				});
			});
		});
	}

	function aiSummaryDialog(title, path, body) {
		var dlg = openDialog(title, '<div class="kwp-dialog-status" aria-live="polite">' + workingHtml() + '</div>');
		API.post(path, body).then(function (res) {
			if (dlg !== dialogEl) {
				return; // closed or replaced meanwhile
			}
			dialogStatus(dlg, '<div class="kwp-ai-result">' + esc((res && res.summary) || '') + '</div>');
		}).catch(function (err) {
			if (dlg === dialogEl) {
				dialogStatus(dlg, errorHtml(err));
			}
		});
	}

	function aiSummarizeTask(task) {
		if (!task) {
			return;
		}
		aiSummaryDialog(t('aiSummarizeTask'), '/ai/summarize', { task_id: task.id });
	}

	function aiBreakdown(task) {
		if (!task) {
			return;
		}
		var dlg = openDialog(t('aiBreakdown'), '<div class="kwp-dialog-list"></div><div class="kwp-dialog-status" aria-live="polite">' + workingHtml() + '</div>');
		API.post('/ai/breakdown', { task_id: task.id }).then(function (res) {
			if (dlg !== dialogEl) {
				return;
			}
			var items = (res && res.subtasks) || [];
			if (!items.length) {
				dialogStatus(dlg, '<span class="kwp-empty-sm">' + esc(t('aiNoSuggestions')) + '</span>');
				return;
			}
			$('.kwp-dialog-list', dlg).innerHTML = items.map(function (item, i) {
				return '<label class="kwp-check kwp-dialog-item"><input type="checkbox" checked data-dlg-item="' + i + '"> <span>' + esc(item.title) + '</span></label>';
			}).join('') +
				'<div class="kwp-pop-actions"><button type="button" class="kwp-btn kwp-btn-primary kwp-btn-sm" data-dlg="create">' + esc(t('aiCreateSubtasks')) + '</button>' +
				'<button type="button" class="kwp-btn kwp-btn-ghost kwp-btn-sm" data-dlg="close">' + esc(t('cancel')) + '</button></div>';
			dialogStatus(dlg, '');
			var btn = $('[data-dlg="create"]', dlg);
			btn.addEventListener('click', function () {
				var picked = $all('[data-dlg-item]:checked', dlg).map(function (box) {
					return items[parseInt(box.getAttribute('data-dlg-item'), 10)];
				});
				if (!picked.length) {
					return;
				}
				$('.kwp-dialog', dlg).focus();
				btn.disabled = true;
				dialogStatus(dlg, workingHtml());
				var made = 0;
				// One at a time so subtasks keep the suggested order.
				var chain = Promise.resolve();
				picked.forEach(function (item) {
					chain = chain.then(function () {
						return API.post('/boards/' + App.config.boardId + '/tasks', {
							title: item.title,
							description: item.description || '',
							stage_id: task.stage_id,
							parent_id: task.id
						}).then(function (sub) {
							made++;
							if (sub && sub.id) {
								App.tasks[sub.id] = sub;
								if (App.taskOrder.indexOf(sub.id) === -1) {
									App.taskOrder.push(sub.id);
								}
							}
						});
					});
				});
				chain.then(function () {
					closeDialog();
					/* translators: %d: number of subtasks created. */
					toast(sprintf(_n('%d subtask created.', '%d subtasks created.', made, 'kanbanwp'), made));
				}, function (err) {
					btn.disabled = false;
					dialogStatus(dlg, errorHtml(err));
				}).then(function () {
					renderMain();
					renderHeaderCounts();
					if (App.panelTaskId === task.id) {
						return API.get('/tasks/' + task.id + '?include_subtasks=1').then(function (fresh) {
							App.tasks[fresh.id] = fresh;
							if (App.panelTaskId === fresh.id) {
								renderPanelBody(fresh);
							}
						});
					}
				}).catch(function () {});
			});
		}).catch(function (err) {
			if (dlg === dialogEl) {
				dialogStatus(dlg, errorHtml(err));
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Members popover                                                       */
	/* ------------------------------------------------------------------ */

	function openMembersPopover(anchor) {
		var b = App.board;
		var manage = App.canManage();
		var rows = (b.members || []).map(function (m) {
			return '<div class="kwp-pop-row">' + avatarHtml(m, 'sm', true) +
				'<span class="kwp-pop-name">' + esc(m.name) + '<br><small>' + esc(roleLabel(m.role)) + '</small></span>' +
				/* translators: %s: member's display name. */
				(manage ? '<select data-mrole="' + m.id + '" aria-label="' + esc(sprintf(__('Role for %s', 'kanbanwp'), m.name)) + '">' +
					['admin', 'member', 'client', 'viewer'].map(function (r) {
						return '<option value="' + r + '"' + (m.role === r ? ' selected' : '') + '>' + esc(roleLabel(r)) + '</option>';
					}).join('') + '</select>' +
					'<button type="button" class="kwp-link kwp-link-danger" data-mremove="' + m.id + '" title="' + esc(t('remove')) + '" aria-label="' + esc(removeLabel(m.name)) + '">×</button>'
					: '') +
			'</div>';
		}).join('');
		var html = '<div class="kwp-pop-title">' + esc(manage ? t('manageMembers') : t('members')) + '</div>' + rows +
			(manage ? '<div class="kwp-inline-add kwp-pop-add"><input type="text" data-mem-input placeholder="' + esc(t('userIdOrEmail')) + '" aria-label="' + esc(t('userIdOrEmail')) + '">' +
				'<select data-mem-role aria-label="' + esc(t('role')) + '">' +
				'<option value="viewer">' + esc(t('roleViewer')) + '</option>' +
				'<option value="client">' + esc(t('roleClient')) + '</option>' +
				'<option value="member">' + esc(t('roleMember')) + '</option>' +
				'<option value="admin">' + esc(t('roleAdmin')) + '</option></select>' +
				'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-primary" data-mem-add>' + esc(t('add')) + '</button></div>' : '');

		openPopover(anchor, html, function (pop) {
			function reload() {
				API.get('/boards/' + App.config.boardId).then(function (board) {
					App.board = board;
					renderHeader();
					openMembersPopover(anchor);
				}).catch(function () {});
			}
			$all('[data-mrole]', pop).forEach(function (sel) {
				sel.addEventListener('change', function () {
					var uid = sel.getAttribute('data-mrole');
					API.put('/boards/' + App.config.boardId + '/members/' + uid, { role: sel.value }).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});
			$all('[data-mremove]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					if (!window.confirm(t('removeMemberConfirm'))) {
						return;
					}
					API.del('/boards/' + App.config.boardId + '/members/' + btn.getAttribute('data-mremove')).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});
			var addBtn = $('[data-mem-add]', pop);
			if (addBtn) {
				addBtn.addEventListener('click', function () {
					var input = $('[data-mem-input]', pop);
					var role = $('[data-mem-role]', pop).value;
					var val = input.value.trim();
					if (!val) {
						return;
					}
					var body = { role: role };
					if (/^\d+$/.test(val)) {
						body.user_id = parseInt(val, 10);
					} else {
						body.user_email = val;
					}
					API.post('/boards/' + App.config.boardId + '/members', body).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Labels popover                                                        */
	/* ------------------------------------------------------------------ */

	function openLabelsPopover(anchor) {
		var rows = (App.board.labels || []).map(function (l) {
			return '<div class="kwp-pop-row">' + labelChipHtml(l, false) +
				'<span class="kwp-pop-name"></span>' +
				/* translators: %s: label name. */
				'<input type="color" value="' + esc(hex6(l.color, '#64748b')) + '" data-lcolor="' + l.id + '" aria-label="' + esc(sprintf(__('Color for %s', 'kanbanwp'), l.name)) + '">' +
				'<button type="button" class="kwp-link kwp-link-danger" data-lremove="' + l.id + '" aria-label="' + esc(deleteLabel(l.name)) + '">×</button></div>';
		}).join('');
		var html = '<div class="kwp-pop-title">' + esc(t('manageLabels')) + '</div>' + (rows || '<div class="kwp-empty-sm">' + esc(t('noLabels')) + '</div>') +
			'<div class="kwp-inline-add kwp-pop-add"><input type="text" data-label-name placeholder="' + esc(t('labelName')) + '" aria-label="' + esc(t('labelName')) + '">' +
			'<input type="color" data-label-color value="#4f46e5" aria-label="' + esc(t('color')) + '">' +
			'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-primary" data-label-add>' + esc(t('create')) + '</button></div>';

		openPopover(anchor, html, function (pop) {
			function reload() {
				API.get('/boards/' + App.config.boardId + '/labels').then(function (labels) {
					App.board.labels = labels;
					renderFilterBar();
					openLabelsPopover(anchor);
				}).catch(function () {});
			}
			$all('[data-lcolor]', pop).forEach(function (inp) {
				inp.addEventListener('change', function () {
					API.put('/labels/' + inp.getAttribute('data-lcolor'), { color: inp.value }).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});
			$all('[data-lremove]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					if (!window.confirm(t('deleteLabelConfirm'))) {
						return;
					}
					API.del('/labels/' + btn.getAttribute('data-lremove')).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});
			$('[data-label-add]', pop).addEventListener('click', function () {
				var name = $('[data-label-name]', pop).value.trim();
				if (!name) {
					return;
				}
				API.post('/boards/' + App.config.boardId + '/labels', {
					name: name,
					color: $('[data-label-color]', pop).value
				}).then(reload).catch(function (err) {
					toast((err && err.message) || t('loadError'), { kind: 'error' });
				});
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* Saved views popover                                                   */
	/* ------------------------------------------------------------------ */

	function openViewsPopover(anchor) {
		var rows = App.views.map(function (v) {
			return '<div class="kwp-pop-row"><button type="button" class="kwp-link kwp-view-apply" data-view-apply="' + v.id + '">' + esc(v.name) + '</button>' +
				(v.shared ? '<span class="kwp-badge">' + esc(t('shared')) + '</span>' : '') +
				'<span class="kwp-pop-name"></span>' +
				(v.can_modify ? '<button type="button" class="kwp-link kwp-link-danger" data-view-del="' + v.id + '" aria-label="' + esc(deleteLabel(v.name)) + '">×</button>' : '') + '</div>';
		}).join('');
		var html = '<div class="kwp-pop-title">' + esc(t('savedViews')) + '</div>' + (rows || '<div class="kwp-empty-sm">' + esc(t('noViews')) + '</div>') +
			(App.canEdit() ? '<div class="kwp-inline-add kwp-pop-add"><input type="text" data-view-name placeholder="' + esc(t('viewName')) + '" aria-label="' + esc(t('viewName')) + '">' +
			'<label class="kwp-check"><input type="checkbox" data-view-shared> ' + esc(t('shared')) + '</label>' +
			'<button type="button" class="kwp-btn kwp-btn-sm kwp-btn-primary" data-view-save>' + esc(t('save')) + '</button></div>' : '');

		openPopover(anchor, html, function (pop) {
			function reload() {
				API.get('/boards/' + App.config.boardId + '/views').then(function (views) {
					App.views = views;
					openViewsPopover(anchor);
				}).catch(function () {});
			}
			$all('[data-view-apply]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					var vid = parseInt(btn.getAttribute('data-view-apply'), 10);
					var view = null;
					App.views.forEach(function (v) { if (v.id === vid) { view = v; } });
					if (view) {
						App.filters = Object.assign({ search: '', assignee: '', label: '', priority: '', due: '' }, view.filters || {});
						closePopover();
						renderFilterBar();
						renderMain();
						renderHeaderCounts();
						toast(t('saved'));
					}
				});
			});
			$all('[data-view-del]', pop).forEach(function (btn) {
				btn.addEventListener('click', function () {
					if (!window.confirm(t('deleteViewConfirm'))) {
						return;
					}
					API.del('/views/' + btn.getAttribute('data-view-del')).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			});
			var saveBtn = $('[data-view-save]', pop);
			if (saveBtn) {
				saveBtn.addEventListener('click', function () {
					var name = $('[data-view-name]', pop).value.trim();
					if (!name) {
						return;
					}
					API.post('/boards/' + App.config.boardId + '/views', {
						name: name,
						shared: $('[data-view-shared]', pop).checked,
						filters: App.filters
					}).then(reload).catch(function (err) {
						toast((err && err.message) || t('loadError'), { kind: 'error' });
					});
				});
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Public API                                                            */
	/* ------------------------------------------------------------------ */

	function initApp(el, config) {
		if (typeof el === 'string') {
			el = document.querySelector(el);
		}
		if (!el) {
			return;
		}
		boot(el, config || window.kanbanwpApp || {});
	}

	window.KanbanWPApp = {
		init: initApp,
		// Exposed for the client portal / tests.
		refresh: function () {
			return refreshTasks();
		},
		openTask: function (id) {
			openPanel(id);
		}
	};

	// Builders that inject the shortcode HTML by AJAX can call this again.
	window.KanbanWP = window.KanbanWP || {};
	window.KanbanWP.boot = function (el, config) {
		if (el) {
			initApp(el, config);
		} else {
			autoBoot();
		}
	};

	// Auto-boot when the page provides the mount point + config.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', autoBoot);
	} else {
		autoBoot();
	}
	function autoBoot() {
		$all('#kanbanwp-app, .kanbanwp-app-mount').forEach(function (el) {
			// Front-end mounts carry their config in data-kwp-config.
			if (!el.kwpConfig && el.getAttribute('data-kwp-config')) {
				try {
					el.kwpConfig = JSON.parse(el.getAttribute('data-kwp-config'));
				} catch (e) {
					el.kwpConfig = null;
				}
				if (el.kwpConfig && !window.kanbanwpApp) {
					window.kanbanwpApp = el.kwpConfig;
				}
			}
			var config = el.kwpConfig || window.kanbanwpApp;
			if (config && !el.classList.contains('kwp-app') && !el.classList.contains('kwp-one-per-page')) {
				initApp(el, config);
			}
		});
	}
})();
