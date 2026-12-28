/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import UnfinishedRsvps, { NOTICE_ID } from '@src/components/RepeatSchedule/UnfinishedRsvps';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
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
			createInfoNotice: create( 'info' ),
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
	let button;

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
					getCurrentPostId: () => registry.select( 'core' ).getEntityRecord().id,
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
		warning().actions[ 0 ].onClick( { currentTarget: button } );
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		speak.mockReset();
		document.body.innerHTML = '<div tabindex="-1"><button>Try again</button></div>';
		button = document.querySelector( 'button' );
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

	it.each( [
		[ 1, '1 RSVP was moved or canceled, but the email about it couldn\'t be sent.' ],
		[ 2, '2 RSVPs were moved or canceled, but the emails about them couldn\'t be sent.' ],
	] )( 'says how many emails could not be sent: %d', async ( unsent, message ) => {
		show( { pattern: PATTERN, unfinished_rsvps: 0, unsent_rsvp_emails: unsent } );
		expect( warning().content ).toBe( message );

		apiFetch.mockResolvedValueOnce( { unfinished_rsvps: 0, unsent_rsvp_emails: unsent } );
		await retry();
		expect( warning().content ).toBe( message );

		apiFetch.mockResolvedValueOnce( { unfinished_rsvps: 0, unsent_rsvp_emails: 0 } );
		await retry();
		expect( warning() ).toBeUndefined();
		expect( snackbars() ).toEqual( [
			[ 'error', 'The emails still couldn\'t be sent. Try again later.' ],
			[ 'success', 'The remaining emails are on their way.' ],
		] );
	} );

	it( 'says both when RSVPs and emails are left', () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1, unsent_rsvp_emails: 1 } );

		expect( warning().content ).toBe(
			'The schedule is saved, but 1 RSVP to a removed occurrence couldn\'t be moved or canceled. ' +
			'1 RSVP was moved or canceled, but the email about it couldn\'t be sent.',
		);
	} );

	it.each( [
		[ 1, '1 RSVP to a removed occurrence is', '1 RSVP is left.' ],
		[ 2, '2 RSVPs to removed occurrences are', '2 RSVPs are left.' ],
	] )( 'says that the server carries on with the rest: %d', async ( unfinished, count, left ) => {
		show( { pattern: PATTERN, unfinished_rsvps: 9, unsent_rsvp_emails: 4, finishing_rsvps: true } );
		expect( warning() ).toMatchObject( {
			status: 'info',
			content: 'The schedule is saved. 9 RSVPs to removed occurrences are still being moved or canceled in the background.',
			actions: [ { label: 'Finish now' } ],
		} );

		let answer;
		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await retry();
		expect( warning().actions[ 0 ] ).toMatchObject( { label: 'Finishing…', disabled: true } );
		expect( speak ).toHaveBeenCalledWith( 'Finishing…' );

		await act( async () =>
			answer( { unfinished_rsvps: unfinished, unsent_rsvp_emails: 5, finishing_rsvps: true } ),
		);
		expect( warning().content ).toBe(
			`The schedule is saved. ${ count } still being moved or canceled in the background.`,
		);
		expect( snackbars() ).toEqual( [ [ 'info', left ] ] );

		apiFetch.mockResolvedValueOnce( { unfinished_rsvps: 0, unsent_rsvp_emails: 0, finishing_rsvps: false } );
		await retry();
		expect( warning() ).toBeUndefined();
	} );

	it( 'says nothing while only the emails are left to the server', () => {
		show( { pattern: PATTERN, unfinished_rsvps: 0, unsent_rsvp_emails: 4, finishing_rsvps: true } );

		expect( notices() ).toEqual( [] );
	} );

	it( 'shows that it is trying again', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );

		let answer;
		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await retry();

		expect( warning().actions[ 0 ] ).toMatchObject( { label: 'Trying again…', disabled: true } );
		expect( speak ).toHaveBeenCalledWith( 'Trying again…' );

		await act( async () => answer( { unfinished_rsvps: 1, unsent_rsvp_emails: 0 } ) );
		expect( warning().actions[ 0 ] ).toMatchObject( { label: 'Try again', disabled: false } );
	} );

	it.each( [
		[ 'moves focus to the editor when the button goes away', true, 0, true ],
		[ 'leaves focus on a button that stays', true, 1, false ],
		[ 'leaves focus that is elsewhere', false, 0, false ],
	] )( '%s', async ( label, focused, left, moves ) => {
		show( { pattern: PATTERN, unfinished_rsvps: 2 } );

		if ( focused ) {
			button.focus();
		}

		const before = document.activeElement;

		apiFetch.mockResolvedValue( { unfinished_rsvps: left, unsent_rsvp_emails: 0 } );
		await retry();

		expect( document.activeElement ).toBe( moves ? button.parentElement : before );
	} );

	it( 'moves focus when a schedule saved meanwhile leaves nothing to do', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );
		button.focus();

		let answer;
		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await retry();
		await act( async () => registry.dispatch( 'core' ).receiveEntityRecords( 'postType', 'gatherpress_event', [
			{ gatherpress_repeat: { pattern: PATTERN, unfinished_rsvps: 0 } },
		] ) );

		expect( warning() ).toBeUndefined();
		expect( document.activeElement ).toBe( button.parentElement );
		await act( async () => answer( { unfinished_rsvps: 0, unsent_rsvp_emails: 0 } ) );
	} );

	it( 'tries another event again while the first is on its way', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );

		const answers = [];
		apiFetch.mockImplementation( () => new Promise( ( resolve ) => {
			answers.push( resolve );
		} ) );
		await retry();
		await act( async () => registry.dispatch( 'core' ).receiveEntityRecords( 'postType', 'gatherpress_event', [
			{ id: 8, gatherpress_repeat: { pattern: PATTERN, unfinished_rsvps: 1 } },
		] ) );
		expect( warning().actions[ 0 ].label ).toBe( 'Try again' );
		await retry();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( { post_id: 8 } );

		// The first one's answer doesn't end the second's.
		await act( async () => answers[ 0 ]( { unfinished_rsvps: 0, unsent_rsvp_emails: 0 } ) );
		expect( warning().actions[ 0 ].label ).toBe( 'Trying again…' );
		await act( async () => answers[ 1 ]( { unfinished_rsvps: 0, unsent_rsvp_emails: 0 } ) );
	} );

	it( 'does without a part of the editor to move focus to', async () => {
		show( { pattern: PATTERN, unfinished_rsvps: 1 } );
		button.parentElement.removeAttribute( 'tabindex' );
		button.focus();

		apiFetch.mockResolvedValue( { unfinished_rsvps: 0, unsent_rsvp_emails: 0 } );
		await retry();

		expect( warning() ).toBeUndefined();
		expect( document.activeElement ).toBe( button );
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
