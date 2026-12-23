/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { SCROLLABLE_LAYOUT } from '../../helpers/scrollable';
import { getAttributes, getTemplate } from '../occurrence-selector-control/template';
import { TEMPLATE } from '../occurrence-template/template';

const GAP = { style: { spacing: { blockGap: 'var:preset|spacing|20' } } };
const OCCURRENCES = [ 'gatherpress/occurrence-template', {}, TEMPLATE ];
const CARDS = [ 'gatherpress/occurrence-template', { className: 'is-style-card' }, TEMPLATE ];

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
			[ 'gatherpress/occurrence-selector-control', getAttributes( 'previous', true ), getTemplate( 'previous' ) ],
			[
				'core/group',
				{ style: { ...GAP.style, layout: { selfStretch: 'fill' } }, layout: SCROLLABLE_LAYOUT },
				[ CARDS ],
			],
			[ 'gatherpress/occurrence-selector-control', getAttributes( 'next', true ), getTemplate( 'next' ) ],
		],
	],
];

/**
 * The starter patterns of the Occurrence Selector block's picker.
 *
 * @since TBD
 *
 * @param {Array} patterns The patterns, each with `name`, `title`, `description` and an `InnerBlocks` `template`.
 *
 * @return {Array} The patterns to offer.
 */
export const PATTERNS = applyFilters( 'gatherpress.occurrenceSelectorPatterns', [
	{
		name: 'gatherpress/scrolling-occurrences',
		title: __( 'Scrolling cards', 'gatherpress' ),
		description: __( 'A row of occurrences that scrolls, with Previous and Next buttons.', 'gatherpress' ),
		template: SCROLLING_CARDS,
	},
	{
		name: 'gatherpress/wrapping-occurrences',
		title: __( 'Wrapping row', 'gatherpress' ),
		description: __( 'Occurrences side by side, on as many lines as they need.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'flex', flexWrap: 'wrap' } }, [ OCCURRENCES ] ] ],
	},
	{
		name: 'gatherpress/stacked-occurrences',
		title: __( 'List', 'gatherpress' ),
		description: __( 'One occurrence on each line.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'flex', orientation: 'vertical' } }, [ OCCURRENCES ] ] ],
	},
	{
		name: 'gatherpress/occurrence-grid',
		title: __( 'Grid', 'gatherpress' ),
		description: __( 'Cards in columns.', 'gatherpress' ),
		template: [ [ 'core/group', { ...GAP, layout: { type: 'grid', minimumColumnWidth: '12rem' } }, [ CARDS ] ] ],
	},
] );
