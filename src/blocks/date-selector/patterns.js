/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { SCROLLABLE_LAYOUT } from '../../helpers/scrollable';
import { TEMPLATE } from '../date-template/template';

const GAP = { style: { spacing: { blockGap: 'var:preset|spacing|20' } } };
const DATES = [ 'gatherpress/date-template', {}, TEMPLATE ];
const CARDS = [ 'gatherpress/date-template', { className: 'is-style-card' }, TEMPLATE ];

/**
 * A row of cards that scrolls, with a round button over each end.
 *
 * @since TBD
 *
 * @type {Array}
 */
const SCROLLING_CARDS = [
	[
		'core/group',
		{ layout: { type: 'flex', flexWrap: 'nowrap' } },
		[
			[ 'gatherpress/date-selector-control', { direction: 'previous', className: 'is-style-overlay' } ],
			[
				'core/group',
				{ style: { ...GAP.style, layout: { selfStretch: 'fill' } }, layout: SCROLLABLE_LAYOUT },
				[ CARDS ],
			],
			[ 'gatherpress/date-selector-control', { direction: 'next', className: 'is-style-overlay' } ],
		],
	],
];

/**
 * The starter patterns of the Date Selector block's picker.
 *
 * @since TBD
 *
 * @param {Array} patterns The patterns, each with `name`, `title`, `description` and an `InnerBlocks` `template`.
 *
 * @return {Array} The patterns to offer.
 */
export const PATTERNS = applyFilters( 'gatherpress.dateSelectorPatterns', [
	{
		name: 'gatherpress/scrolling-dates',
		title: __( 'Scrolling cards', 'gatherpress' ),
		description: __( 'A row of dates that scrolls, with Previous and Next buttons.', 'gatherpress' ),
		template: SCROLLING_CARDS,
	},
	{
		name: 'gatherpress/wrapping-dates',
		title: __( 'Wrapping row', 'gatherpress' ),
		description: __( 'Dates side by side, on as many lines as they need.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'flex', flexWrap: 'wrap' } }, [ DATES ] ] ],
	},
	{
		name: 'gatherpress/stacked-dates',
		title: __( 'List', 'gatherpress' ),
		description: __( 'One date on each line.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'flex', orientation: 'vertical' } }, [ DATES ] ] ],
	},
	{
		name: 'gatherpress/date-grid',
		title: __( 'Grid', 'gatherpress' ),
		description: __( 'Cards in columns.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'grid', minimumColumnWidth: '12rem' } }, [ CARDS ] ] ],
	},
] );
