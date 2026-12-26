/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import UnfinishedRsvps, { NOTICE_ID } from '@src/components/RepeatSchedule/UnfinishedRsvps';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const PATTERN = { frequency: 'WEEKLY' };

/**
 * A store that keeps notices as `core/notices` does, one for each id.
 *
 * @return {Object} The store.
 */
const noticesStore = () => {
	const create = ( status ) => ( content, options = {} ) => ( { type: 'CREATE', notice: { status, content, ...options } } );

	return createReduxStore( 'core/notices', {
		reducer: ( state = [], { type, notice, id = notice?.id } ) => {
			const others = 'CREATE' === type || 'REMOVE' === type
				? state.filter( ( other ) => ! id || id !== other.id )
				: state;

			return 'CREATE' === type ? [ ...others, notice ] : others;
		},
		actions: {
			createErrorNotice: create( 'error' ),
			createSuccessNotice: create( 'success' ),
			createWarningNotice: create( 'warning' ),
			removeNotice: ( id ) => ( { type: 'REMOVE', id } ),
		},
		selectors: { getNotices: ( state ) => state },
	} );
};

describe( 'UnfinishedRsvps', () => {
	let registry;
	let view;

	/**
	 * Show the component for an event with a saved field.
	 *
	 * @param {Object|undefined} field The field.
	 */
	const show = ( field ) => {
		registry = createRegistry();
		registry.register( noticesStore() );
		registry.register(
			createReduxStore( 'core', {
				reducer: ( state = { id: 7, gatherpress_repeat: field }, action ) =>
					'RECEIVE' === action.type ? { ...state, ...action.records[ 0 ] } : state,
				actions: {
					receiveEntityRecords: ( kind, name, records ) => ( { type: 'RECEIVE', kind, name, records } ),
				},
				selectors: { getEntityRecord: ( state ) => state },
			} ),
		);
		registry.register(
			createReduxStore( 'core/editor', {
				reducer: ( state = {} ) => state,
				selectors: {
					getCurrentPostAttribute: ( state, name ) => registry.select( 'core' ).getEntityRecord()[ name ],
					getCurrentPostId: () => 7,
					getCurrentPostType: () => 'gatherpress_event',
				},
			} ),
		);
		view = render(
			<RegistryProvider value={ registry }>
				<UnfinishedRsvps />
			</RegistryProvider>,
		);
	};

	const notices = () => registry.select( 'core/notices' ).getNotices();
	const warning = () => notices().find( ( { id } ) => NOTICE_ID === id );
	const snackbars = () =>
		notices()
			.filter( ( { type } ) => 'snackbar' === type )
			.map( ( { status, content } ) => [ status, content ] );
	const retry = () => act( async () => {
		// Not awaited, since a test can leave the request unanswered.
		warning().actions[ 0 ].onClick();
	} );

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	afterEach( () => view.unmount() );

	it.each( [
		[ 'without the field', undefined ],
		[ 'with none left', { pattern: PATTERN, unfinished_rsvps: 0 } ],
	] )( 'says nothing %s', ( label, field ) => {
		show( field );

		expect( notices() ).toEqual( [] );
	} );

	it( 'says how many are left, and stops once they are changed', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 2 } );

		expect( warning() ).toMatchObject( {
			status: 'warning',
			content: 'The schedule is saved, but 2 RSVPs to removed occurrences couldn\'t be moved or canceled.',
		} );

		apiFetch.mockResolvedValue( { unfinished_rsvps: 0 } );
		await retry();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/gatherpress/v1/event/repeat-rsvps-retry',
			method: 'POST',
			data: { post_id: 7 },
		} );
		expect( warning() ).toBeUndefined();
		expect( snackbars() ).toEqual( [ [ 'success', 'The remaining RSVPs were moved or canceled.' ] ] );
		// The rest of the field stays as it was.
		expect( registry.select( 'core' ).getEntityRecord().gatherpress_repeat ).toEqual( {
			pattern: PATTERN,
			unfinished_rsvps: 0,
		} );
	} );

	it( 'says how many still could not be changed', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 2 } );
		apiFetch.mockResolvedValue( { unfinished_rsvps: 1 } );
		await retry();

		expect( warning().content ).toBe(
			'The schedule is saved, but 1 RSVP to a removed occurrence couldn\'t be moved or canceled.',
		);
		expect( snackbars() ).toEqual( [ [ 'error', '1 RSVP still couldn\'t be moved or canceled. Try again later.' ] ] );
	} );

	it( 'asks once for a double click, and can ask again after an error', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );

		let fail;
		apiFetch.mockReturnValueOnce( new Promise( ( resolve, reject ) => {
			fail = reject;
		} ) );
		await retry();
		await retry();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => fail( { message: 'Another save is in progress.' } ) );
		apiFetch.mockRejectedValueOnce( undefined );
		await retry();

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( warning() ).toBeDefined();
		expect( snackbars() ).toEqual( [
			[ 'error', 'Another save is in progress.' ],
			[ 'error', 'The RSVPs couldn\'t be changed. Try again.' ],
		] );
	} );

	it( 'keeps the count of a schedule saved meanwhile', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );

		let answer;
		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await retry();

		const newer = { pattern: { frequency: 'DAILY' }, unfinished_rsvps: 3 };

		await act( async () => registry.dispatch( 'core' ).receiveEntityRecords( 'postType', 'gatherpress_event', [
			{ gatherpress_repeat: newer },
		] ) );
		await act( async () => answer( { unfinished_rsvps: 0 } ) );

		expect( registry.select( 'core' ).getEntityRecord().gatherpress_repeat ).toEqual( newer );
		expect( warning().content ).toContain( '3 RSVPs' );
	} );

	it( 'takes the notice away with the editor', () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );
		view.unmount();

		expect( notices() ).toEqual( [] );
	} );
} );
