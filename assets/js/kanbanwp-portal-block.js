/**
 * KanbanWP — Gutenberg block editor UI for the kanbanwp/board block.
 */
(function (wp) {
	'use strict';

	if (!wp || !wp.blocks || !wp.blockEditor || !wp.element || !wp.components || !wp.i18n) {
		return;
	}

	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var createElement = wp.element.createElement;
	var SelectControl = wp.components.SelectControl;
	var __ = wp.i18n.__;

	// Dynamic block (rendered by PHP), so the saved markup is only the block
	// comment with its attributes; API version 3 doesn't change it.
	registerBlockType('kanbanwp/board', {
		apiVersion: 3,
		title: __('KanbanWP Board', 'kanbanwp'),
		icon: 'columns',
		category: 'widgets',
		attributes: {
			id: { type: 'number', default: 0 },
			view: { type: 'string', default: 'kanban' },
		},
		edit: function (props) {
			var attrs = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps({ className: 'kanbanwp-block-editor' });
			var cfg = window.kanbanwpPortalBlock || {};
			var boards = cfg.boards || [];

			var boardOptions = [{ label: __('Select a board…', 'kanbanwp'), value: 0 }].concat(
				boards.map(function (b) {
					return { label: b.title, value: b.id };
				})
			);

			return createElement(
				'div',
				blockProps,
				createElement(SelectControl, {
					label: __('Board', 'kanbanwp'),
					value: attrs.id,
					options: boardOptions,
					onChange: function (v) {
						setAttributes({ id: parseInt(v, 10) || 0 });
					},
				}),
				createElement(SelectControl, {
					label: __('View', 'kanbanwp'),
					value: attrs.view,
					options: [
						{ label: __('Kanban', 'kanbanwp'), value: 'kanban' },
						{ label: __('List', 'kanbanwp'), value: 'list' },
						{ label: __('Calendar', 'kanbanwp'), value: 'calendar' },
					],
					onChange: function (v) {
						setAttributes({ view: v });
					},
				}),
				attrs.id
					? createElement('p', null, __('This board will render on the front end.', 'kanbanwp'))
					: createElement('p', null, __('Choose a board to embed.', 'kanbanwp'))
			);
		},
		save: function () {
			return null; // Dynamic block: rendered by PHP.
		},
	});
})(window.wp);
