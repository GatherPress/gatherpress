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
import { getDateSeries } from '../helpers/event';

/**
 * The context an event block gets in one date's editor: its repeating event, showing that date.
 *
 * The post being edited is the date's override, which isn't an event, so
 * event blocks would read it as a post outside an event. Given the event
 * and the date instead, they show the date as its page does.
 *
 * @since TBD
 *
 * @param {Object} context The block's context.
 * @param {Object} series  The override's `gatherpress_series` field.
 *
 * @return {Object} The context.
 */
export function dateEventContext( context, series ) {
	return {
		...context,
		postId: series.id,
		postType: series.post_type,
		'gatherpress/occurrence': { ...series.occurrence, post_id: series.id },
	};
}

/**
 * Give GatherPress blocks in one date's editor its repeating event and date as their context.
 *
 * Only a block whose context is the date being edited: one in a Query Loop
 * in the date's content keeps the post the loop gives it.
 *
 * @since TBD
 */
export const withDateEventContext = createHigherOrderComponent(
	( BlockEdit ) =>
		function DateEventContextEdit( props ) {
			const isGatherPressBlock = props.name?.startsWith( 'gatherpress/' );
			const postId = props.context?.postId;
			const series = useSelect(
				( select ) =>
					isGatherPressBlock && postId && postId === select( 'core/editor' )?.getCurrentPostId()
						? getDateSeries( select )
						: null,
				[ isGatherPressBlock, postId ],
			);
			const context = useMemo(
				() => ( series?.occurrence ? dateEventContext( props.context, series ) : null ),
				[ props.context, series ],
			);

			return context ? <BlockEdit { ...props } context={ context } /> : <BlockEdit { ...props } />;
		},
	'withDateEventContext',
);

addFilter( 'editor.BlockEdit', 'gatherpress/date-event-context', withDateEventContext );
