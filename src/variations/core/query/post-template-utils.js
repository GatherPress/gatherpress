/**
 * Internal dependencies
 */
import { buildTaxQueryArgs } from '../../../blocks/calendar/utils/calendar-utils';

/**
 * Whether a Post Template belongs to an Event Query that lists its own events.
 *
 * An Event Query saved before `gatherpress_event_query` existed is known by its Query block's namespace, as
 * on the site. An inherited query takes the template's query, which core's Post Template previews.
 *
 * @since TBD
 *
 * @param {Object|undefined} query     The Post Template's `query` context.
 * @param {string|undefined} namespace The namespace of the Query block around it.
 *
 * @return {boolean} True to list each date.
 */
export function listsEventDates( query, namespace ) {
	const isEventQuery = Boolean( query?.gatherpress_event_query ) || 'gatherpress-event-query' === namespace;

	return isEventQuery && ! query?.inherit;
}

/**
 * Whether the site lists an Event Query's repeating events once per date.
 *
 * It does when the query filters by date: upcoming or past, which an Event Query without the setting
 * defaults to, or a date range. All events with no range lists each event once.
 *
 * @since TBD
 *
 * @param {Object} query The Post Template's `query` context.
 *
 * @return {boolean} True for a row per date.
 */
export function listsEachDate( query ) {
	const range = query.gatherpress_date_range;
	const hasRange = Boolean( range ) && ( 'custom' !== range || Boolean( query.gatherpress_date_after || query.gatherpress_date_before ) );

	return 'all' !== ( query.gatherpress_event_query ?? 'upcoming' ) || hasRange;
}

/**
 * The REST arguments that list an Event Query's events as the site does, once for each date where it does.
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
		...( listsEachDate( query ) ? { gatherpress_occurrences: true } : {} ),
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
	const occurrence = post.gatherpress_occurrence;

	// Two rules can give one key in different timezones, so the timezone tells those dates apart.
	return `${ post.id }:${ occurrence?.recurrence_id ?? '' }:${ occurrence?.timezone ?? '' }`;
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
