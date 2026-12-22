/**
 * What a list row's date sets for itself, for a block showing the row's event.
 *
 * A row of a list of each date carries its date in the `gatherpress/occurrence`
 * context, with the date's own values in `override`. A block showing another
 * post, such as one inside a Venue block, has none.
 *
 * @since TBD
 *
 * @param {Object|undefined} context The block's context.
 * @param {number|null}      postId  The post the block shows, when it isn't its context's.
 *
 * @return {Object|null} The date's own values, or null when the block shows the event's.
 */
export function getDateOverride( context, postId = context?.postId ) {
	const occurrence = context?.[ 'gatherpress/occurrence' ];

	return occurrence?.override && occurrence.post_id === postId ? occurrence.override : null;
}
