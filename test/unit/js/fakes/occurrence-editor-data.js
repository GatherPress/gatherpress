/**
 * A fake of `@wordpress/data` for one occurrence's editor, for tests of the controls it shares with an event's editor.
 *
 * Use it as `jest.mock( '@wordpress/data', () => require( '<path>/fakes/occurrence-editor-data' ) )`.
 * Events map to the `gatherpress_place` venue post type, so a control that reads the occurrence's
 * own post type instead of its event's gets the default venue taxonomy and fails.
 */

/**
 * External dependencies
 */
import { jest } from '@jest/globals';

/**
 * The online event term's ID.
 *
 * @since TBD
 * @type {number}
 */
export const ONLINE_TERM_ID = 99;

/**
 * The supports of each post type.
 *
 * @since TBD
 * @type {Object<string, Object>}
 */
const SUPPORTS = {
	gatherpress_event: {
		'gatherpress-venue': true,
		'gatherpress-online-event': true,
		'gatherpress-rsvp': true,
	},
};

/**
 * The editor's state, which `setEditor()` sets.
 *
 * @since TBD
 * @type {Object}
 */
let state = {};

/**
 * Edits the post being edited.
 *
 * @since TBD
 * @type {Function}
 */
export const editPost = jest.fn();

/**
 * Sets what the editor is editing.
 *
 * @since TBD
 *
 * @param {Object}      editor            The editor's state.
 * @param {string}      editor.postType   The post type being edited.
 * @param {number}      editor.postId     The post being edited.
 * @param {Object|null} editor.series     An occurrence's event, as `gatherpress_series`.
 * @param {Array}       editor.venueTerms The edited post's venue term IDs.
 * @param {boolean}     editor.loaded     Whether the post types have loaded.
 * @param {Object}      editor.savedTerms Saved venue term IDs, by post ID.
 *
 * @return {void}
 */
export function setEditor( editor = {} ) {
	state = {
		postType: 'gatherpress_override',
		postId: 55,
		series: { id: 10, post_type: 'gatherpress_event' },
		venueTerms: [ 7 ],
		loaded: true,
		...editor,
	};
}

/**
 * The selectors of a store.
 *
 * @since TBD
 *
 * @param {string} store The store's name.
 *
 * @return {Object} The selectors.
 */
export function select( store ) {
	if ( 'core/editor' === store ) {
		return {
			getCurrentPostType: () => state.postType,
			getCurrentPostId: () => state.postId,
			getCurrentPostAttribute: ( key ) => ( 'gatherpress_series' === key ? state.series : undefined ),
			getEditedPostAttribute: ( key ) => ( '_gatherpress_place' === key ? state.venueTerms : undefined ),
			getEditorSettings: () => ( {
				gatherpress: {
					config: {
						venuePostTypes: { gatherpress_event: 'gatherpress_place' },
						onlineEventTermIds: { gatherpress_place: ONLINE_TERM_ID },
					},
				},
			} ),
		};
	}

	if ( 'gatherpress/datetime' === store ) {
		return {
			getDateTimeStart: () => '2099-01-05 19:00:00',
			getTimezone: () => 'America/New_York',
		};
	}

	return {
		getPostType: ( postType ) => ( state.loaded ? { slug: postType, supports: SUPPORTS[ postType ] ?? {} } : undefined ),
		getEntityRecord: () => undefined,
		getEntityRecords: ( kind, name, query ) =>
			( state.savedTerms?.[ query?.post ] ?? [] ).map( ( id ) => ( { id } ) ),
		canUser: () => true,
	};
}

export const useSelect = ( callback ) => callback( select );
export const useDispatch = () => ( { editPost } );
export const dispatch = () => ( { editPost } );
export const subscribe = jest.fn();

setEditor();
