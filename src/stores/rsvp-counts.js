/**
 * WordPress dependencies
 */
import { createReduxStore, register } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { RSVP_COUNTS_STORE } from '../helpers/namespace';
import { getRsvpResponsesPath } from '../helpers/event';

const DEFAULT_STATE = {
	counts: {},
};

/**
 * The key an event's counts are kept under, one per date of a repeating event.
 *
 * @since TBD
 *
 * @param {number}      postId The event post ID.
 * @param {string|null} date   The date's recurrence ID, or null for the event's usual date.
 *
 * @return {number|string} The key.
 */
const countsKey = ( postId, date ) => ( date ? `${ postId }:${ date }` : postId );

const actions = {
	/**
	 * Store the counts of an event, or of one of its dates.
	 *
	 * @since 0.36.0
	 * @since TBD    Takes the date.
	 *
	 * @param {number}      postId The event post ID.
	 * @param {Object}      counts Counts keyed by status.
	 * @param {string|null} date   The date's recurrence ID, or null for the event's usual date.
	 *
	 * @return {Object} The action.
	 */
	receiveCounts( postId, counts, date = null ) {
		return {
			type: 'RECEIVE_RSVP_COUNTS',
			key: countsKey( postId, date ),
			counts,
		};
	},
};

const reducer = ( state = DEFAULT_STATE, action ) => {
	switch ( action.type ) {
		case 'RECEIVE_RSVP_COUNTS':
			return {
				...state,
				counts: {
					...state.counts,
					[ action.key ]: action.counts,
				},
			};
		default:
			return state;
	}
};

const selectors = {
	/**
	 * Response counts for one post, keyed by status.
	 *
	 * @since 0.36.0
	 * @since TBD    Takes the date.
	 *
	 * @param {Object}      state  Store state.
	 * @param {number}      postId The event post ID.
	 * @param {string|null} date   The date's recurrence ID, or null for the event's usual date.
	 *
	 * @return {Object|null} Counts keyed by status, or null before they resolve.
	 */
	getCounts( state, postId, date = null ) {
		return state.counts[ countsKey( postId, date ) ] ?? null;
	},

	/**
	 * Count for a single status on one post.
	 *
	 * @since 0.36.0
	 * @since TBD    Takes the date.
	 *
	 * @param {Object}      state  Store state.
	 * @param {number}      postId The event post ID.
	 * @param {string}      status The response status key.
	 * @param {string|null} date   The date's recurrence ID, or null for the event's usual date.
	 *
	 * @return {number|null} The count, or null before it resolves.
	 */
	getCount( state, postId, status, date = null ) {
		return state.counts[ countsKey( postId, date ) ]?.[ status ]?.count ?? null;
	},
};

const resolvers = {
	// Both selectors resolve from the same request, so getCount delegates
	// rather than fetching the same endpoint once per status.
	*getCounts( postId, date = null ) {
		if ( ! postId ) {
			return;
		}

		try {
			const response = yield {
				type: 'FETCH_RSVP_COUNTS',
				postId,
				date,
			};

			yield actions.receiveCounts( postId, response?.data ?? {}, date );
		} catch {
			// An unreachable endpoint leaves the counts unresolved, which
			// callers render as an unsubstituted placeholder.
			yield actions.receiveCounts( postId, {}, date );
		}
	},

	getCount:
		( postId, status, date = null ) =>
			async ( { resolveSelect } ) => {
				await resolveSelect.getCounts( postId, date );
			},
};

const controls = {
	FETCH_RSVP_COUNTS( action ) {
		return apiFetch( {
			path: getRsvpResponsesPath( action.postId, action.date ),
		} );
	},
};

export const store = createReduxStore( RSVP_COUNTS_STORE, {
	reducer,
	actions,
	selectors,
	resolvers,
	controls,
} );

register( store );
