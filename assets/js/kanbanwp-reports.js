/**
 * KanbanWP — Reports page.
 *
 * Fetches overview/workload/flow from the REST API, renders overview cards
 * and the workload table, and draws the cumulative-flow chart on <canvas>
 * with vanilla JS (stacked areas, one color per stage).
 */
(function () {
	'use strict';

	var cfg = window.kanbanwpReports || {};
	if (!cfg.restUrl || !cfg.nonce || !cfg.boardId) {
		return;
	}

	// With plain permalinks the REST base is "?rest_route=...", so a path's own "?" must become "&".
	function restJoin(base, path) {
		return base.indexOf('?') === -1 ? base + path : base + path.replace('?', '&');
	}

	function api(path) {
		return fetch(restJoin(cfg.restUrl, path), {
			method: 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce },
		}).then(function (res) {
			if (!res.ok) {
				throw new Error('http ' + res.status);
			}
			return res.json();
		});
	}

	function esc(s) {
		var d = document.createElement('div');
		d.textContent = s == null ? '' : String(s);
		return d.innerHTML;
	}

	// Translated label from PHP, or the English fallback.
	function label(key, fallback) {
		return (cfg.i18n && cfg.i18n[key]) || fallback;
	}

	function card(label, value) {
		return '<div style="background:#fff;border:1px solid #ccd0d4;border-radius:4px;padding:12px;">' +
			'<div style="font-size:12px;color:#646970;">' + esc(label) + '</div>' +
			'<div style="font-size:24px;font-weight:600;">' + esc(String(value)) + '</div></div>';
	}

	// Overview cards.
	api('/reports/overview?board_id=' + encodeURIComponent(cfg.boardId))
		.then(function (data) {
			var el = document.getElementById('kanbanwp-report-cards');
			if (!el) {
				return;
			}
			var html = '';
			html += card(label('totalTasks', 'Total tasks'), data.total_tasks);
			html += card(label('overdue', 'Overdue'), data.overdue);
			html += card(label('dueThisWeek', 'Due this week'), data.due_this_week);
			html += card(label('completedThisWeek', 'Completed this week'), data.completed_this_week);
			html += card(label('avgCycleTime', 'Avg cycle time (days)'), data.avg_cycle_time_days);
			(data.by_stage || []).forEach(function (s) {
				html += card(s.stage, s.tasks);
			});
			el.innerHTML = html;
		})
		.catch(function () {
			var el = document.getElementById('kanbanwp-report-cards');
			if (el) {
				el.innerHTML = '<p>' + esc((cfg.i18n && cfg.i18n.error) || 'Error') + '</p>';
			}
		});

	// Workload table.
	api('/reports/workload?board_id=' + encodeURIComponent(cfg.boardId))
		.then(function (data) {
			var tbody = document.querySelector('#kanbanwp-report-workload tbody');
			if (!tbody) {
				return;
			}
			var rows = data.members || [];
			if (!rows.length) {
				tbody.innerHTML = '<tr><td colspan="5">—</td></tr>';
				return;
			}
			tbody.innerHTML = rows.map(function (m) {
				return '<tr><td><strong>' + esc(m.name) + '</strong></td><td>' + esc(m.role) +
					'</td><td>' + esc(String(m.assigned)) + '</td><td>' + esc(String(m.overdue)) +
					'</td><td>' + esc(String(m.due_this_week)) + '</td></tr>';
			}).join('');
		})
		.catch(function () {});

	// Cumulative flow chart.
	api('/reports/flow?board_id=' + encodeURIComponent(cfg.boardId) + '&days=30')
		.then(function (data) {
			drawFlow(data);
		})
		.catch(function () {});

	function palette(i) {
		var hues = [210, 150, 35, 0, 280, 180, 100, 320, 60, 240];
		return 'hsl(' + hues[i % hues.length] + ', 55%, 55%)';
	}

	// Screen-reader copy of the chart data: one row per day, one column per stage.
	function renderFlowTable(dates, series, names) {
		var holder = document.getElementById('kanbanwp-flow-table');
		if (!holder) {
			return;
		}
		var html = '<table><caption>' + esc(label('flowTableCaption', 'Cumulative flow: tasks in each stage per day')) + '</caption>' +
			'<thead><tr><th scope="col">' + esc(label('date', 'Date')) + '</th>';
		names.forEach(function (name) {
			html += '<th scope="col">' + esc(name) + '</th>';
		});
		html += '</tr></thead><tbody>';
		dates.forEach(function (date, d) {
			html += '<tr><th scope="row">' + esc(date) + '</th>';
			names.forEach(function (name) {
				html += '<td>' + esc(String(series[name][d] || 0)) + '</td>';
			});
			html += '</tr>';
		});
		holder.innerHTML = html + '</tbody></table>';
	}

	function drawFlow(data) {
		var canvas = document.getElementById('kanbanwp-flow-chart');
		if (!canvas || !canvas.getContext) {
			return;
		}
		var ctx = canvas.getContext('2d');
		var W = canvas.width, H = canvas.height;
		var padL = 44, padR = 12, padT = 12, padB = 28;
		var dates = data.dates || [];
		var series = data.series || {};
		var names = Object.keys(series);
		if (!dates.length || !names.length) {
			return;
		}
		renderFlowTable(dates, series, names);

		var max = 0;
		for (var d = 0; d < dates.length; d++) {
			var total = 0;
			names.forEach(function (n) { total += series[n][d] || 0; });
			if (total > max) {
				max = total;
			}
		}
		if (max === 0) {
			max = 1;
		}

		ctx.clearRect(0, 0, W, H);
		var plotW = W - padL - padR, plotH = H - padT - padB;
		function x(i) { return padL + (plotW * i) / Math.max(1, dates.length - 1); }
		function y(v) { return padT + plotH - (plotH * v) / max; }

		// Gridlines + y labels.
		ctx.strokeStyle = '#e5e5e5';
		ctx.fillStyle = '#646970';
		ctx.font = '10px sans-serif';
		ctx.lineWidth = 1;
		var steps = Math.min(5, max);
		for (var g = 0; g <= steps; g++) {
			var v = Math.round((max * g) / steps);
			ctx.beginPath();
			ctx.moveTo(padL, y(v));
			ctx.lineTo(W - padR, y(v));
			ctx.stroke();
			ctx.fillText(String(v), 8, y(v) + 3);
		}

		// Stacked areas.
		var baseline = [];
		for (var i = 0; i < dates.length; i++) {
			baseline[i] = 0;
		}
		names.forEach(function (name, ni) {
			var counts = series[name];
			ctx.beginPath();
			ctx.moveTo(x(0), y(baseline[0]));
			for (var i = 0; i < dates.length; i++) {
				ctx.lineTo(x(i), y(baseline[i] + (counts[i] || 0)));
			}
			for (var j = dates.length - 1; j >= 0; j--) {
				ctx.lineTo(x(j), y(baseline[j]));
			}
			ctx.closePath();
			ctx.fillStyle = palette(ni);
			ctx.globalAlpha = 0.75;
			ctx.fill();
			ctx.globalAlpha = 1;
			for (var k = 0; k < dates.length; k++) {
				baseline[k] += counts[k] || 0;
			}
		});

		// X labels (first, middle, last).
		ctx.fillStyle = '#646970';
		[0, Math.floor(dates.length / 2), dates.length - 1].forEach(function (i) {
			ctx.fillText(dates[i], x(i) - 20, H - 8);
		});

		// Legend.
		var legend = document.getElementById('kanbanwp-flow-legend');
		if (legend) {
			legend.innerHTML = names.map(function (name, ni) {
				return '<span style="display:inline-block;margin-right:12px;font-size:12px;">' +
					'<span style="display:inline-block;width:12px;height:12px;background:' + palette(ni) +
					';margin-right:4px;vertical-align:-1px;"></span>' + esc(name) + '</span>';
			}).join('');
		}
	}
})();
