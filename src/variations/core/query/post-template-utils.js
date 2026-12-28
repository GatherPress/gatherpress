/**
 * Internal dependencies
 */
import { buildTaxQueryArgs } from '../../../blocks/calendar/utils/calendar-utils';
import { showsEachEventOnce } from './show-once';

/**
 * Whether a Post Template belongs to an Event Query that lists its own events.
 *
 * An Event Query saved before `gatherpress_event_query` existed is known by its Query block's namespace and
 * an event post type, as on the site; the namespace alone also marks venue loops. An inherited query takes
 * the template's query, which core's Post Template previews.
 *
 * @since TBD
 *
 * @param {Object|undefined} query       The Post Template's `query` context.
 * @param {string|undefined} namespace   The namespace of the Query block around it.
 * @param {boolean}          isEventType Whether the queried post type has event dates.
 *
 * @return {boolean} True to list each occurrence.
 */
export function listsEventOccurrences( query, namespace, isEventType = false ) {
	const isEventQuery =
		Boolean( query?.gatherpress_event_query ) || ( 'gatherpress-event-query' === namespace && isEventType );

	return isEventQuery && ! query?.inherit;
}

/**
 * Whether a date is a real Y-m-d date, as `Event_Query::get_custom_date_query()` accepts.
 *
 * @since TBD
 *
 * @param {*} value The value.
 *
 * @return {boolean} True for a real date.
 */
function isDate( value ) {
	if ( 'string' !== typeof value || ! /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return false;
	}

	const date = new Date( `${ value }T00:00:00Z` );

	// The round trip rejects overflowing dates such as 2026-02-31.
	return ! Number.isNaN( date.getTime() ) && date.toISOString().slice( 0, 10 ) === value;
}

/**
 * Whether the site lists an Event Query's repeating events once per occurrence.
 *
 * It does when the query filters by date: upcoming or past, which an Event
 * Query without the setting defaults to, or a date range. Any other type with
 * no range lists each event once, and so does a block set to show each
 * repeating event once. A block that saves `gatherpress_event_per_occurrence` as
 * on lists each occurrence whatever it filters by, as the server does.
 *
 * @since TBD
 *
 * @param {Object} query The Post Template's `query` context.
 *
 * @return {boolean} True for a row per occurrence.
 */
export function listsEachOccurrence( query ) {
	if ( showsEachEventOnce( query ) ) {
		return false;
	}

	const range = query.gatherpress_date_range;
	const hasRange =
		[ 'this_month', 'next_month', 'this_year', 'last_year' ].includes( range ) ||
		( 'custom' === range && ( isDate( query.gatherpress_date_after ) || isDate( query.gatherpress_date_before ) ) );

	return (
		[ 1, '1', true ].includes( query.gatherpress_event_per_occurrence ) ||
		[ 'upcoming', 'past' ].includes( query.gatherpress_event_query ?? 'upcoming' ) ||
		hasRange
	);
}

/**
 * The REST arguments that list an Event Query's events as the site does, once for each occurrence where it does.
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
export function buildEventOccurrencesArgs( query, postId, taxonomies = [] ) {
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
		// Always sent, since REST requests otherwise list each event once.
		gatherpress_event_per_occurrence: listsEachOccurrence( query ) ? 1 : 0,
		_fields: 'id,type,class_list,gatherpress_occurrence',
	};
}

/**
 * The key of a row, which is an occurrence of its event when the list has one per occurrence.
 *
 * @since TBD
 *
 * @param {Object} post A REST record.
 *
 * @return {string} The key.
 */
export function rowKey( post ) {
	const occurrence = post.gatherpress_occurrence;

	// Two rules in different timezones can give one recurrence ID, so the timezone tells those occurrences apart.
	return `${ post.id }:${ occurrence?.recurrence_id ?? '' }:${ occurrence?.timezone ?? '' }`;
}

/**
 * The rows of a list with a row for each occurrence, each with the context its blocks get.
 *
 * Each row gives its blocks its occurrence in `gatherpress/occurrence`, with the event it belongs to.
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

/**
 * The row whose blocks are edited: the one picked, or else the first whose occurrence sets nothing of its own.
 *
 * A row showing an occurrence's own values shows them in place of the blocks that
 * edit the event, so the first row that shows the event as it is comes first.
 *
 * @since TBD
 *
 * @param {Array<Object>}    rows   The rows, from `buildRows()`.
 * @param {string|undefined} picked The key of the row picked.
 *
 * @return {string|undefined} The row's key, or undefined without rows.
 */
export function editableRowKey( rows, picked ) {
	const row =
		rows.find( ( { key } ) => key === picked ) ??
		rows.find( ( { context } ) => ! context[ 'gatherpress/occurrence' ]?.override ) ??
		rows[ 0 ];

	return row?.key;
}
