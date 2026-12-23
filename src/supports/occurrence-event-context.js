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
 * @param {Object} context The block's context.
 * @param {Object} series  The override's `gatherpress_series` field.
 *
 * @return {Object} The context.
 */
export function occurrenceEventContext( context, series ) {
	return {
		...context,
		postId: series.id,
		postType: series.post_type,
		'gatherpress/occurrence': { ...series.occurrence, post_id: series.id },
	};
}

/**
 * Give GatherPress blocks in one occurrence's editor its repeating event and occurrence as their context.
 *
 * Only a block whose context is the occurrence being edited: one in a Query Loop
 * in the occurrence's content keeps the post the loop gives it.
 *
 * @since TBD
 */
export const withOccurrenceEventContext = createHigherOrderComponent(
	( BlockEdit ) =>
		function OccurrenceEventContextEdit( props ) {
			const isGatherPressBlock = props.name?.startsWith( 'gatherpress/' );
			const postId = props.context?.postId;
			const series = useSelect(
				( select ) =>
					isGatherPressBlock && postId && postId === select( 'core/editor' )?.getCurrentPostId()
						? getOccurrenceSeries( select )
						: null,
				[ isGatherPressBlock, postId ],
			);
			const context = useMemo(
				() => ( series?.occurrence ? occurrenceEventContext( props.context, series ) : null ),
				[ props.context, series ],
			);

			return context ? <BlockEdit { ...props } context={ context } /> : <BlockEdit { ...props } />;
		},
	'withOccurrenceEventContext',
);

addFilter( 'editor.BlockEdit', 'gatherpress/occurrence-event-context', withOccurrenceEventContext );
