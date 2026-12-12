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
 * Compact Event List starter template for the Event Query Loop.
 *
 * One row per event on a seven-column grid: the start date, the start time,
 * and the linked title spanning the remaining five columns. A separator sits
 * between the list and the pagination.
 *
 * @since TBD
 *
 * @see https://github.com/GatherPress/gatherpress/issues/1805
 */
const EVENT_LIST_COMPACT_TEMPLATE = [
	[
		'core/post-template',
		{
			metadata: {
				name: __( 'Events Template', 'gatherpress' ),
			},
			layout: {
				type: 'default',
			},
		},
		[
			[
				'core/group',
				{
					layout: {
						type: 'grid',
						minimumColumnWidth: '3rem',
						columnCount: 7,
					},
				},
				[
					[
						'gatherpress/event-date',
						{
							displayType: 'start',
							startDateFormat: 'M j',
							style: {
								typography: {
									textAlign: 'right',
								},
							},
							fontSize: 'large',
						},
					],
					[
						'gatherpress/event-date',
						{
							displayType: 'start',
							startDateFormat: 'g:i a',
							style: {
								typography: {
									textAlign: 'center',
								},
							},
						},
					],
					[
						'core/post-title',
						{
							level: 3,
							isLink: true,
							style: {
								layout: {
									columnSpan: 5,
									rowSpan: 1,
								},
							},
						},
					],
				],
			],
		],
	],
	[
		'core/separator',
		{
			style: {
				spacing: {
					margin: {
						top: 'var:preset|spacing|40',
						bottom: 'var:preset|spacing|40',
					},
				},
			},
		},
	],
	QUERY_PAGINATION_VARIATION,
	QUERY_NO_RESULTS_VARIATION,
];

export default EVENT_LIST_COMPACT_TEMPLATE;
