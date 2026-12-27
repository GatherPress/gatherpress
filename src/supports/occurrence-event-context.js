/**
 * WordPress dependencies
 */
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { getOccurrenceSeries } from '../helpers/event';

/**
 * The context an event block gets in one occurrence's editor: its repeating event, showing that occurrence.
 *
 * The post being edited is the occurrence's override, which isn't an event, so
 * event blocks would read it as a post outside an event. Given the event
 * and the occurrence instead, they show the occurrence as its page does.
 *
 * @since TBD
 *
 * @param {Object}           context The block's context.
 * @param {Object}           series  The override's `gatherpress_series` field.
 * @param {string|undefined} status  The status the occurrence sets, as edited.
 * @param {Object|undefined} dates   The `start` and `end` the occurrence sets, as edited, both empty for the schedule's.
 *
 * @return {Object} The context.
 */
export function occurrenceEventContext( context, series, status, dates ) {
	const { start, end } = dates?.start ? dates : series.scheduled ?? series.occurrence;

	return {
		...context,
		postId: series.id,
		postType: series.post_type,
		'gatherpress/occurrence': { ...series.occurrence, start, end, post_id: series.id, status },
	};
}

/**
 * Give event blocks in one occurrence's editor its repeating event and occurrence as their context.
 *
 * These are GatherPress's blocks and WordPress's Date block, which can show an event's date.
 *
 * Only a block whose context is the occurrence being edited: one in a Query Loop
 * in the occurrence's content keeps the post the loop gives it.
 *
 * @since TBD
 */
export const withOccurrenceEventContext = createHigherOrderComponent(
	( BlockEdit ) =>
		function OccurrenceEventContextEdit( props ) {
			const isEventBlock = 'core/post-date' === props.name || props.name?.startsWith( 'gatherpress/' );
			const postId = props.context?.postId;
			const series = useSelect(
				( select ) =>
					isEventBlock && postId && postId === select( 'core/editor' )?.getCurrentPostId()
						? getOccurrenceSeries( select )
						: null,
				[ isEventBlock, postId ],
			);
			// The edited status and dates, so the Event Date block follows the controls before a save.
			const status = useSelect(
				( select ) =>
					series ? select( 'core/editor' ).getEditedPostAttribute( 'gatherpress_status' ) : undefined,
				[ series ],
			);
			const dates = useSelect(
				( select ) =>
					series ? select( 'core/editor' ).getEditedPostAttribute( 'gatherpress_dates' ) : undefined,
				[ series ],
			);
			const context = useMemo(
				() => ( series?.occurrence ? occurrenceEventContext( props.context, series, status, dates ) : null ),
				[ props.context, series, status, dates ],
			);

			return context ? <BlockEdit { ...props } context={ context } /> : <BlockEdit { ...props } />;
		},
	'withOccurrenceEventContext',
);

addFilter( 'editor.BlockEdit', 'gatherpress/occurrence-event-context', withOccurrenceEventContext );
