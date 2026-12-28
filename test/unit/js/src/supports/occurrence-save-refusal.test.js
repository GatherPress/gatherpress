/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { OCCURRENCE_SAVE_REFUSAL_CODES, watchOccurrenceSaveRefusal } from '@src/supports/occurrence-save-refusal';

jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
	select: jest.fn(),
	subscribe: jest.fn(),
} ) );
jest.mock( '@src/helpers/event', () => ( { OVERRIDE_POST_TYPE: 'gatherpress_override' } ) );

const GENERIC_ERROR = 'Updating failed. Keep this page open and try updating again.';
const STATUS_REFUSAL = "An occurrence's changes can't be scheduled or made private. Publish them now, or save a draft.";
const PASSWORD_REFUSAL =
	"An occurrence can't have its own password. Its page uses its event's password, so protect the event.";

let notices;
let listener;
let unsubscribe;
let createErrorNotice;

/**
 * Run the notices store subscribers the way a dispatch does.
 *
 * @since TBD
 *
 * @return {void}
 */
const notify = () => {
	listener?.();
};

/**
 * Point the data stores at an occurrence's editor with the given save error.
 *
 * @since TBD
 *
 * @param {Object} options          The editor state.
 * @param {string} options.postType The post type being edited.
 * @param {Object} options.error    The last save error, if any.
 * @param {Object} options.stores   Stand-ins keyed by store name, for the stores a test takes away.
 *
 * @return {void}
 */
const editing = ( { postType = 'gatherpress_override', error = null, stores = {} } = {} ) => {
	const defaults = {
		'core/notices': { getNotices: () => notices },
		'core/editor': { getCurrentPostType: () => postType, getCurrentPostId: () => 55 },
		core: { getLastEntitySaveError: () => error },
	};

	select.mockImplementation( ( storeName ) =>
		storeName in stores ? stores[ storeName ] : defaults[ storeName ],
	);
};

/**
 * Have the editor post its save error notice, as a failed save does.
 *
 * @since TBD
 *
 * @param {Object} error           The last save error, if any.
 * @param {Object} options         The editor state, plus the notice content the editor posted.
 * @param {string} options.content The notice content the editor posted.
 *
 * @return {void}
 */
const saveFailed = ( error, { content = GENERIC_ERROR, ...state } = {} ) => {
	editing( { ...state, error } );
	notices = [ { id: 'editor-save', status: 'error', content } ];
	notify();
};

describe( 'occurrence save refusal', () => {
	beforeEach( () => {
		jest.clearAllMocks();

		notices = [];
		listener = null;
		unsubscribe = jest.fn();

		// Mirror the notices store: a notice with an id already in the store
		// takes its place, and subscribers run before the dispatch returns.
		createErrorNotice = jest.fn( ( content, options ) => {
			notices = [
				...notices.filter( ( { id } ) => id !== options.id ),
				{ id: options.id, status: 'error', content, spokenMessage: content },
			];
			notify();
		} );

		dispatch.mockReturnValue( { createErrorNotice } );
		subscribe.mockImplementation( ( callback ) => {
			listener = callback;

			return unsubscribe;
		} );

		editing();
		watchOccurrenceSaveRefusal();
	} );

	it( 'watches the notices store and returns its unsubscribe function', () => {
		expect( subscribe ).toHaveBeenCalledWith( expect.any( Function ), 'core/notices' );
		expect( watchOccurrenceSaveRefusal() ).toBe( unsubscribe );
	} );

	it( 'lists the refusal codes the occurrence editor refuses a save with', () => {
		expect( OCCURRENCE_SAVE_REFUSAL_CODES ).toEqual( [
			'gatherpress_occurrence_status',
			'gatherpress_occurrence_password',
			'gatherpress_dates_taken',
			'gatherpress_dates_not_saved',
		] );
	} );

	it.each( [
		[ 'gatherpress_occurrence_status', STATUS_REFUSAL ],
		[ 'gatherpress_occurrence_password', PASSWORD_REFUSAL ],
	] )( 'shows the reason for a %s refusal once, in place of the generic notice', ( code, message ) => {
		saveFailed( { code, message } );

		expect( createErrorNotice ).toHaveBeenCalledTimes( 1 );
		expect( createErrorNotice ).toHaveBeenCalledWith( message, { id: 'editor-save' } );
		expect( notices ).toEqual( [ { id: 'editor-save', status: 'error', content: message, spokenMessage: message } ] );
	} );

	it( 'replaces a notice that carries the reason inside HTML details', () => {
		saveFailed(
			{ code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL },
			{
				content: `${ GENERIC_ERROR } <details class="editor-save-error-details"><summary>Show details</summary><span class="editor-save-error-details__message">${ STATUS_REFUSAL }</span></details>`,
			},
		);

		expect( createErrorNotice ).toHaveBeenCalledTimes( 1 );
		expect( notices[ 0 ].content ).toBe( STATUS_REFUSAL );
	} );

	it( 'shows each new refusal, but not an old one again for a later failed save', () => {
		const refusal = { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL };

		saveFailed( refusal );

		// A save that fails before it reaches the server leaves the old
		// refusal as the last save error.
		saveFailed( refusal );

		expect( createErrorNotice ).toHaveBeenCalledTimes( 1 );
		expect( notices[ 0 ].content ).toBe( GENERIC_ERROR );

		// Saving again and being refused again stores a new error object.
		saveFailed( { ...refusal } );

		expect( createErrorNotice ).toHaveBeenCalledTimes( 2 );
		expect( notices[ 0 ].content ).toBe( STATUS_REFUSAL );
	} );

	it( 'leaves other save errors in the occurrence editor as they are', () => {
		saveFailed( { code: 'rest_invalid_param', message: 'Invalid parameter(s): meta' } );

		expect( createErrorNotice ).not.toHaveBeenCalled();
		expect( notices[ 0 ].content ).toBe( GENERIC_ERROR );
	} );

	it( 'leaves the event editor alone', () => {
		saveFailed(
			{ code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL },
			{ postType: 'gatherpress_event' },
		);

		expect( createErrorNotice ).not.toHaveBeenCalled();
		expect( notices[ 0 ].content ).toBe( GENERIC_ERROR );
	} );

	it( 'ignores notices other than the save error', () => {
		editing( { error: { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL } } );
		notices = [
			{ id: 'editor-save', status: 'success', content: 'Post published.' },
			{ id: 'gatherpress-other', status: 'error', content: 'Something else failed.' },
		];

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when there is no save error to read', () => {
		saveFailed( null );

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when the refusal comes without a message', () => {
		saveFailed( { code: 'gatherpress_occurrence_status' } );
		saveFailed( { code: 'gatherpress_occurrence_status', message: '' } );

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does not post the reason again when the notice already gives it', () => {
		editing( { error: { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL } } );
		notices = [ { id: 'editor-save', status: 'error', content: STATUS_REFUSAL } ];

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when the notices store is not there', () => {
		editing( { stores: { 'core/notices': undefined } } );
		notices = [ { id: 'editor-save', status: 'error', content: GENERIC_ERROR } ];

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when the notices store has no notices to give', () => {
		editing( { stores: { 'core/notices': { getNotices: () => undefined } } } );

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();

		editing( { stores: { 'core/notices': {} } } );

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when the editor store cannot say which post is open', () => {
		const error = { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL };

		editing( { error, stores: { 'core/editor': undefined } } );
		notices = [ { id: 'editor-save', status: 'error', content: GENERIC_ERROR } ];

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();

		editing( { error, stores: { 'core/editor': {} } } );

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'does nothing when the core store cannot give the save error', () => {
		const error = { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL };

		editing( { error, stores: { core: undefined } } );
		notices = [ { id: 'editor-save', status: 'error', content: GENERIC_ERROR } ];

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();

		editing( { error, stores: { core: {} } } );

		notify();

		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'reads the save error without a post id when the editor store has none to give', () => {
		const error = { code: 'gatherpress_occurrence_status', message: STATUS_REFUSAL };
		const getLastEntitySaveError = jest.fn( () => error );

		saveFailed( error, {
			stores: {
				'core/editor': { getCurrentPostType: () => 'gatherpress_override' },
				core: { getLastEntitySaveError },
			},
		} );

		expect( getLastEntitySaveError ).toHaveBeenCalledWith( 'postType', 'gatherpress_override', undefined );
		expect( createErrorNotice ).toHaveBeenCalledTimes( 1 );
		expect( createErrorNotice ).toHaveBeenCalledWith( STATUS_REFUSAL, { id: 'editor-save' } );
	} );
} );
