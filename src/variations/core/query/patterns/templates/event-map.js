/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { QUERY_NO_RESULTS_VARIATION } from '../../../query-no-results';
import { QUERY_PAGINATION_VARIATION } from '../../../query-pagination';

/**
 * Event Map starter template for the Event Query Loop.
 *
 * The post template under the map is the list for screen readers and for
 * people without JavaScript.
 *
 * @since TBD
 */
const EVENT_MAP_TEMPLATE = [
	[ 'gatherpress/venue-map', { showQueryEvents: true } ],
	[
		'core/post-template',
		{
			metadata: {
				name: __( 'Events Template', 'gatherpress' ),
			},
		},
		[
			[
				'gatherpress/event-date',
				{
					displayType: 'start',
					startDateFormat: ' D, M j, Y, g:i a ',
				},
			],
			[ 'core/post-title', { isLink: true, fontSize: 'medium' } ],
		],
	],
	QUERY_PAGINATION_VARIATION,
	QUERY_NO_RESULTS_VARIATION,
];

export default EVENT_MAP_TEMPLATE;
