/**
 * Internal dependencies
 */
import { buildTaxQueryArgs } from '../../../blocks/calendar/utils/calendar-utils';

/**
 * Whether a Post Template belongs to an Event Query that lists its own events.
 *
 * An inherited query takes the template's query, which core's Post Template previews.
 *
 * @since TBD
 *
 * @param {Object|undefined} query The Post Template's `query` context.
 *
 * @return {boolean} True to list each date.
 */
export function listsEventDates( query ) {
	return Boolean( query?.gatherpress_event_query ) && ! query?.inherit;
}

/**
 * The REST arguments that list an Event Query's events once for each date.
 *
 * Mirrors the arguments core's Post Template sends, and passes the query's
 * other arguments, such as `gatherpress_event_query`, through as it does.
 *
 * @since TBD
 *
 * @param {Object}        query      The Post Template's `query` context.
 * @param {number|null}   postId     The post being edited, for `excludeCurrent`.
 * @param {Array<Object>} taxonomies Taxonomy records with slug and rest_base.
 *
 * @return {Object} The REST arguments.
 */
export function buildEventDatesArgs( query, postId, taxonomies = [] ) {
	const {
		perPage,
		offset = 0,
		postType,
		order,
		orderBy,
		author,
		search,
		exclude,
		taxQuery,
		excludeCurrent,
		inherit,
		pages,
		sticky,
		parents,
		format,
		...restQueryArgs
	} = query;
	const excluded = [ ...( exclude ?? [] ), ...( excludeCurrent && postId ? [ postId ] : [] ) ];
	const stickyArgs = {
		...( [ 'exclude', 'only' ].includes( sticky ) ? { sticky: 'only' === sticky } : {} ),
		...( [ '', 'ignore' ].includes( sticky ) ? { ignore_sticky: 'ignore' === sticky } : {} ),
	};

	return {
		offset,
		order,
		orderby: orderBy,
		...buildTaxQueryArgs( taxQuery, taxonomies ),
		...( perPage ? { per_page: perPage } : {} ),
		...( author ? { author } : {} ),
		...( search ? { search } : {} ),
		...( excluded.length ? { exclude: excluded } : {} ),
		...( parents?.length ? { parent: parents } : {} ),
		...( format?.length ? { format } : {} ),
		...stickyArgs,
		...restQueryArgs,
		gatherpress_occurrences: true,
		_fields: 'id,type,class_list,gatherpress_occurrence',
	};
}

/**
 * The key of a row, which is a date of its event when the list has one per date.
 *
 * @since TBD
 *
 * @param {Object} post A REST record.
 *
 * @return {string} The key.
 */
export function rowKey( post ) {
	return `${ post.id }:${ post.gatherpress_occurrence?.recurrence_id ?? '' }`;
}

/**
 * The rows of a list with a row for each date, each with the context its blocks get.
 *
 * Each row gives its blocks its date in `gatherpress/occurrence`, with the event it belongs to.
 *
 * @since TBD
 *
 * @param {Array<Object>} posts REST records.
 *
 * @return {Array<Object>} The rows: `key` and `context`.
 */
export function buildRows( posts ) {
	return posts.map( ( post ) => ( {
		key: rowKey( post ),
		context: {
			postType: post.type,
			postId: post.id,
			classList: post.class_list ?? '',
			'gatherpress/occurrence': post.gatherpress_occurrence && { ...post.gatherpress_occurrence, post_id: post.id },
		},
	} ) );
}
