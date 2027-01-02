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
 * Inner horizontal padding shared by the texts on each card.
 *
 * @since TBD
 */
const CARD_TEXT_PADDING = {
	right: 'var:preset|spacing|20',
	left: 'var:preset|spacing|20',
};

/**
 * Height of each card, in pixels.
 *
 * The cover and the group inside it both use it. The cover's inner container
 * is only as tall as its content, so a group height of `100%` would leave the
 * texts together in the middle of the card.
 *
 * @since TBD
 */
const CARD_HEIGHT = 430;

/**
 * Event Cover Grid starter template for the Event Query Loop.
 *
 * A three-column grid of cover cards that use the featured image as the
 * background, with a dark overlay. Each card shows the start date, without
 * the time zone, and the event's topics at the top, and the linked title and
 * the venue name at the bottom.
 *
 * @since TBD
 *
 * @see https://github.com/GatherPress/gatherpress/issues/1805
 */
const EVENT_COVER_GRID_TEMPLATE = [
	[
		'core/post-template',
		{
			metadata: {
				name: __( 'Events Template', 'gatherpress' ),
			},
			layout: {
				type: 'grid',
				columnCount: 3,
			},
		},
		[
			[
				'core/cover',
				{
					useFeaturedImage: true,
					// At 80%, the white text keeps a 4.5:1 contrast on a light
					// image or no image; at 70% it drops to about 4.2:1.
					dimRatio: 80,
					overlayColor: 'contrast',
					isUserOverlayColor: true,
					// Older core versions read the height from these two
					// attributes, newer ones from `style.dimensions.minHeight`.
					minHeight: CARD_HEIGHT,
					minHeightUnit: 'px',
					contentPosition: 'center center',
					textColor: 'base',
					borderColor: 'base',
					style: {
						dimensions: {
							minHeight: `${ CARD_HEIGHT }px`,
						},
						spacing: {
							padding: {
								top: '0',
								right: '0',
								bottom: '0',
								left: '0',
							},
						},
						elements: {
							link: {
								color: {
									text: 'var:preset|color|base',
								},
							},
						},
						border: {
							width: '1px',
						},
					},
					layout: {
						type: 'constrained',
					},
				},
				[
					[
						'core/group',
						{
							style: {
								dimensions: {
									minHeight: `${ CARD_HEIGHT }px`,
								},
								spacing: {
									padding: {
										top: 'var:preset|spacing|20',
										bottom: 'var:preset|spacing|20',
									},
								},
							},
							layout: {
								type: 'flex',
								orientation: 'vertical',
								verticalAlignment: 'space-between',
								justifyContent: 'stretch',
							},
						},
						[
							[
								'core/group',
								{
									layout: {
										type: 'flex',
										flexWrap: 'nowrap',
										justifyContent: 'space-between',
									},
								},
								[
									[
										'gatherpress/event-date',
										{
											displayType: 'start',
											startDateFormat: 'M j, Y',
											// Without a time, a time zone says nothing.
											showTimezone: 'no',
											style: {
												spacing: {
													margin: {
														right: '0',
														left: '0',
													},
													padding: CARD_TEXT_PADDING,
												},
											},
										},
									],
									[
										'core/post-terms',
										{
											term: 'gatherpress_topic',
											style: {
												typography: {
													textAlign: 'right',
												},
												spacing: {
													margin: CARD_TEXT_PADDING,
												},
											},
										},
									],
								],
							],
							[
								'core/group',
								{
									layout: {
										type: 'flex',
										orientation: 'vertical',
									},
								},
								[
									[
										'core/post-title',
										{
											isLink: true,
											style: {
												spacing: {
													padding: CARD_TEXT_PADDING,
												},
											},
										},
									],
									[
										'gatherpress/venue',
										{ patternPicked: true },
										[
											[
												'core/post-title',
												{
													level: 3,
													fontSize: 'medium',
													style: {
														spacing: {
															padding: CARD_TEXT_PADDING,
														},
													},
												},
											],
										],
									],
								],
							],
						],
					],
				],
			],
		],
	],
	[
		'core/query-pagination',
		{
			...QUERY_PAGINATION_VARIATION[ 1 ],
			layout: {
				type: 'flex',
				justifyContent: 'center',
			},
		},
		QUERY_PAGINATION_VARIATION[ 2 ],
	],
	QUERY_NO_RESULTS_VARIATION,
];

export default EVENT_COVER_GRID_TEMPLATE;
