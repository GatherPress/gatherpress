/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach, afterEach } from '@jest/globals';

/**
 * Mock the Interactivity API store so the module can read
 * `gatherPressState.eventApiUrl` at import time without a real store. The
 * state object is created inside the factory (jest.mock is hoisted above
 * any const in this file) and re-exported as `__mockState` so individual
 * tests can mutate it (e.g. remove `i18n` to cover the missing-strings
 * guard in announceRsvpSuccess()).
 */
jest.mock(
	'@wordpress/interactivity',
	() => {
		const state = {
			eventApiUrl: 'https://example.test/wp-json/gatherpress/v1',
		};

		return {
			store: jest.fn( () => ( { state } ) ),
			__mockState: state,
		};
	},
	{ virtual: true },
);

/**
 * Mock the a11y script module so announcement tests can assert on `speak()`
 * without a DOM live region.
 */
jest.mock(
	'@wordpress/a11y',
	() => ( {
		speak: jest.fn(),
	} ),
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
// `__mockState` only exists on the virtual mock above.
import { __mockState as mockInteractivityState } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import {
	activateOnSpace,
	manageFocusTrap,
	postKey,
	sendRsvpApiRequest,
	getNonce,
	setupCloseHandlers,
} from '@src/helpers/interactivity';

/**
 * English source strings mirroring Assets::add_interactivity_state(), so the
 * announcement tests assert the fully assembled message.
 */
const I18N_FIXTURE = {
	rsvpAttending: 'Your RSVP was updated. You are attending.',
	rsvpWaitingList: 'Your RSVP was updated. You are on the waiting list.',
	rsvpNotAttending: 'Your RSVP was updated. You are not attending.',
	rsvpAttendingOn: 'Your RSVP for %s was updated. You are attending.',
	rsvpWaitingListOn: 'Your RSVP for %s was updated. You are on the waiting list.',
	rsvpNotAttendingOn: 'Your RSVP for %s was updated. You are not attending.',
	attendeeCountSingular: '%d attendee.',
	attendeeCountPlural: '%d attendees.',
	onlineLinkReady: 'The event link is now available on this page.',
	rsvpFailed: 'Sorry, there was an issue processing your RSVP. Please try again.',
};

/**
 * Regression coverage for #1769 — sendRsvpApiRequest must not throw when a
 * success-shaped response is missing some or all of `res.responses`. A partial
 * payload (server error, proxy/WAF rewrite) used to read `.count` off undefined
 * and leave the interactivity state inconsistent.
 */
describe( 'sendRsvpApiRequest', () => {
	let state;
	let rsvpPayload;

	beforeEach( () => {
		// Reset the module-level nonce cache so each test fetches fresh.
		getNonce.clearCache();

		state = { posts: { 123: {} } };

		// alert() is not implemented in jsdom; stub it so the failure path
		// (if reached) doesn't throw a "not implemented" error.
		window.alert = jest.fn();
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );

		global.fetch = jest.fn( ( url ) => {
			if ( url.endsWith( '/nonce' ) ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { nonce: 'test-nonce' } ),
				} );
			}

			// POST /rsvp.
			return Promise.resolve( {
				status: 200,
				json: () => Promise.resolve( rsvpPayload ),
			} );
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
	} );

	it( 'keeps each occurrence of a series apart', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			online_link: '',
			responses: {
				attending: { count: 4 },
				waiting_list: { count: 0 },
				not_attending: { count: 0 },
			},
		};
		state.posts[ '123:20990112T190000' ] = { eventResponses: { attending: 9 } };

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', recurrenceId: '20990105T190000' },
			state,
		);

		expect( state.posts[ '123:20990105T190000' ].eventResponses.attending ).toBe( 4 );
		expect( state.posts[ '123:20990105T190000' ].currentUser.status ).toBe( 'attending' );
		expect( state.posts[ '123:20990112T190000' ].eventResponses.attending ).toBe( 9 );
		expect( state.posts[ 123 ] ).toEqual( {} );
	} );

	it( 'reads counts from a well-formed responses object', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 2,
			anonymous: false,
			online_link: '',
			responses: {
				attending: { count: 7 },
				waiting_list: { count: 3 },
				not_attending: { count: 1 },
			},
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 2, anonymous: false },
			state,
		);

		expect( state.posts[ 123 ].eventResponses ).toEqual( {
			attending: 7,
			waitingList: 3,
			notAttending: 1,
		} );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'sends every save with this page and the next order', async () => {
		rsvpPayload = { success: true, status: 'attending', guests: 1, anonymous: false };

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 1, anonymous: false },
			state,
		);
		await sendRsvpApiRequest(
			123,
			{ status: 'not_attending', guests: 0, anonymous: true },
			state,
		);

		const [ first, second ] = global.fetch.mock.calls
			.filter( ( [ url ] ) => url.endsWith( '/rsvp' ) )
			.map( ( [ , options ] ) => JSON.parse( options.body ) );

		expect( typeof first.save_page ).toBe( 'string' );
		expect( first.save_page ).not.toBe( '' );
		expect( second.save_page ).toBe( first.save_page );
		expect( second.save_order ).toBe( first.save_order + 1 );
	} );

	it( 'sends the occurrence of a repeating event, and leaves it out otherwise', async () => {
		rsvpPayload = { success: true, status: 'attending', guests: 0, anonymous: false };

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false, recurrenceId: '20990112T190000' },
			state,
		);
		await sendRsvpApiRequest( 123, { status: 'attending', guests: 0, anonymous: false }, state );

		const [ dated, plain ] = global.fetch.mock.calls
			.filter( ( [ url ] ) => url.endsWith( '/rsvp' ) )
			.map( ( [ , options ] ) => JSON.parse( options.body ) );

		expect( dated.recurrence_id ).toBe( '20990112T190000' );
		expect( plain ).not.toHaveProperty( 'recurrence_id' );
	} );

	it( 'falls back to 0 for every count when responses is missing entirely', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		// The key assertion: no throw, and the state is still updated with
		// safe zeroed counts rather than left half-written.
		expect( state.posts[ 123 ].eventResponses ).toEqual( {
			attending: 0,
			waitingList: 0,
			notAttending: 0,
		} );
		expect( state.posts[ 123 ].currentUser.status ).toBe( 'attending' );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'attending', 0 ],
		[ 'no_status', 1 ],
	] )( 'says why an anonymous RSVP was refused (%s)', async ( status, anonymous ) => {
		rsvpPayload = {
			success: false,
			code: 'anonymous_not_allowed',
			message: 'This event doesn’t allow anonymous RSVPs.',
		};
		state.posts[ 123 ].currentUser = { status, guests: 0, anonymous: 1 };

		await sendRsvpApiRequest( 123, { status: 'attending', anonymous: 1 }, state );

		expect( window.alert ).toHaveBeenCalledWith( rsvpPayload.message );
		expect( console ).toHaveWarned();
		// A saved RSVP shows the name. Before a first one the choice stays.
		expect( state.posts[ 123 ].currentUser.anonymous ).toBe( anonymous );
	} );

	it( 'keeps the anonymous choice when a save fails for another reason', async () => {
		rsvpPayload = { success: false };
		state.posts[ 123 ].currentUser = { status: 'attending', guests: 0, anonymous: 1 };

		await sendRsvpApiRequest( 123, { status: 'attending', anonymous: 1 }, state );

		expect( window.alert ).toHaveBeenCalledWith( I18N_FIXTURE.rsvpFailed );
		expect( state.posts[ 123 ].currentUser.anonymous ).toBe( 1 );
		expect( console ).toHaveWarned();
	} );

	it( 'says why an anonymous RSVP was refused without a state object', async () => {
		rsvpPayload = { success: false, code: 'anonymous_not_allowed', message: 'Refused.' };

		await sendRsvpApiRequest( 123, { status: 'attending', anonymous: 1 } );

		expect( window.alert ).toHaveBeenCalledWith( 'Refused.' );
		expect( console ).toHaveWarned();
	} );

	const sentBodies = () =>
		global.fetch.mock.calls
			.filter( ( [ url ] ) => url.endsWith( '/rsvp' ) )
			.map( ( [ , request ] ) => JSON.parse( request.body ) );

	it( 'saves a change by someone on the waiting list, asking to attend so they keep their place', async () => {
		rsvpPayload = { success: true, status: 'waiting_list', guests: 2, anonymous: 1 };

		await sendRsvpApiRequest( 123, { status: 'waiting_list', guests: 2, anonymous: 1 }, state );

		expect( sentBodies() ).toEqual( [
			expect.objectContaining( { status: 'attending', guests: 2, anonymous: 1 } ),
		] );
		expect( state.posts[ 123 ].currentUser ).toEqual( { status: 'waiting_list', guests: 2, anonymous: 1 } );
	} );

	it( 'saves and says so without a state to update', async () => {
		rsvpPayload = { success: true, status: 'attending' };
		const onSuccess = jest.fn();

		await sendRsvpApiRequest( 123, { status: 'attending' }, undefined, onSuccess );

		expect( onSuccess ).toHaveBeenCalledWith( rsvpPayload );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'saves nothing without an RSVP', async () => {
		await sendRsvpApiRequest( 123, { status: 'no_status', anonymous: 1 }, state );

		expect( global.fetch ).not.toHaveBeenCalled();
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'gets a new nonce and tries once more when the page was open too long', async () => {
		const statuses = [ 403, 200 ];

		rsvpPayload = { success: true, status: 'attending' };
		global.fetch = jest.fn( ( url ) =>
			Promise.resolve( {
				status: url.endsWith( '/nonce' ) ? 200 : statuses.shift(),
				json: () => Promise.resolve( url.endsWith( '/nonce' ) ? { nonce: 'test-nonce' } : rsvpPayload ),
			} ),
		);

		await sendRsvpApiRequest( 123, { status: 'attending' }, state );

		expect( global.fetch.mock.calls.map( ( [ url ] ) => url.split( '/' ).pop() ) ).toEqual( [
			'nonce',
			'rsvp',
			'nonce',
			'rsvp',
		] );
		// The same save, so the server can't take the second for an older or newer one.
		expect( sentBodies()[ 1 ] ).toEqual( sentBodies()[ 0 ] );
		expect( state.posts[ 123 ].currentUser.status ).toBe( 'attending' );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it.each( [
		[
			'the server refuses it twice',
			( url ) =>
				Promise.resolve( {
					status: 403,
					json: () => Promise.resolve( url.endsWith( '/nonce' ) ? { nonce: 'test-nonce' } : { code: 'forbidden' } ),
				} ),
			4,
		],
		[
			'there is no connection',
			( url ) =>
				url.endsWith( '/nonce' )
					? Promise.resolve( { json: () => Promise.resolve( { nonce: 'test-nonce' } ) } )
					: Promise.reject( new TypeError( 'Failed to fetch' ) ),
			2,
		],
		[ 'there is no connection for the nonce', () => Promise.reject( new TypeError( 'Failed to fetch' ) ), 1 ],
	] )( 'says the RSVP was not saved, and stops loading, when %s', async ( description, respond, requests ) => {
		const button = document.createElement( 'button' );
		const onSuccess = jest.fn();
		let wasLoading = false;

		global.fetch = jest.fn( ( url ) => {
			wasLoading = button.classList.contains( 'gatherpress--is-loading' );

			return respond( url );
		} );

		await sendRsvpApiRequest( 123, { status: 'attending' }, state, onSuccess, button );

		expect( global.fetch ).toHaveBeenCalledTimes( requests );
		expect( window.alert ).toHaveBeenCalledTimes( 1 );
		expect( window.alert ).toHaveBeenCalledWith( I18N_FIXTURE.rsvpFailed );
		expect( console ).toHaveWarned();
		expect( onSuccess ).not.toHaveBeenCalled();
		expect( state.posts[ 123 ] ).toEqual( {} );
		expect( wasLoading ).toBe( true );
		expect( button.classList.contains( 'gatherpress--is-loading' ) ).toBe( false );
	} );

	it( 'invokes onSuccess with the response payload on success', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
		};

		const onSuccess = jest.fn();

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
			onSuccess,
		);

		expect( onSuccess ).toHaveBeenCalledWith( rsvpPayload );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'does not report a successful request as failed when onSuccess throws (#1719)', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
		};

		const onSuccess = jest.fn( () => {
			throw new TypeError( 'UI update failed' );
		} );

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
			onSuccess,
		);

		// The request succeeded, so the user-facing failure alert must not
		// fire; the UI error is only logged for debugging.
		expect( window.alert ).not.toHaveBeenCalled();
		// @wordpress/jest-console fails a test on any console call it was not
		// told to expect, and its own matcher is what declares the warning.
		expect( console ).toHaveWarnedWith(
			'RSVP post-success UI update failed:',
			new TypeError( 'UI update failed' ),
		);
		// State was still updated before the callback threw.
		expect( state.posts[ 123 ].currentUser.status ).toBe( 'attending' );
	} );

	it( 'falls back to 0 only for the missing sub-keys of a partial responses object', async () => {
		rsvpPayload = {
			success: true,
			status: 'not_attending',
			guests: 0,
			anonymous: false,
			responses: {
				// attending present, the other two missing.
				attending: { count: 4 },
			},
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'not_attending', guests: 0, anonymous: false },
			state,
		);

		expect( state.posts[ 123 ].eventResponses ).toEqual( {
			attending: 4,
			waitingList: 0,
			notAttending: 0,
		} );
	} );
} );

/**
 * Screen-reader announcements for successful RSVP updates (WCAG 4.1.3).
 * The message is assembled from the API response inside
 * announceRsvpSuccess() and spoken via the core a11y module's polite
 * live region.
 */
describe( 'sendRsvpApiRequest announcements', () => {
	let state;
	let rsvpPayload;

	beforeEach( () => {
		getNonce.clearCache();

		// Clear any speak() history from other suites so an earlier
		// matching call can't produce a false positive here.
		speak.mockClear();

		state = { posts: { 123: {} } };
		mockInteractivityState.i18n = { ...I18N_FIXTURE };

		window.alert = jest.fn();
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );

		global.fetch = jest.fn( ( url ) => {
			if ( url.endsWith( '/nonce' ) ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { nonce: 'test-nonce' } ),
				} );
			}

			return Promise.resolve( {
				status: 200,
				json: () => Promise.resolve( rsvpPayload ),
			} );
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
		delete mockInteractivityState.i18n;
	} );

	it( 'announces the attending status with a singular attendee count', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			responses: { attending: { count: 1 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 1 attendee.',
			'polite',
		);
	} );

	it( 'names the occurrence of a repeating event', async () => {
		const send = async ( status, label ) => {
			rsvpPayload = {
				success: true,
				status,
				guests: 0,
				anonymous: false,
				occurrence_label: label,
				responses: { attending: { count: 2 } },
			};

			await sendRsvpApiRequest(
				123,
				{ status: 'attending', guests: 0, anonymous: false, recurrenceId: '20991211T190000' },
				state,
			);
		};

		await send( 'attending', 'December 11, 2099' );
		expect( speak ).toHaveBeenLastCalledWith(
			'Your RSVP for December 11, 2099 was updated. You are attending. 2 attendees.',
			'polite',
		);

		await send( 'waiting_list', 'December 18, 2099' );
		expect( speak ).toHaveBeenLastCalledWith(
			'Your RSVP for December 18, 2099 was updated. You are on the waiting list. 2 attendees.',
			'polite',
		);

		// An occurrence with a replacement pattern in it is kept as is.
		await send( 'not_attending', '$& 25' );
		expect( speak ).toHaveBeenLastCalledWith(
			'Your RSVP for $& 25 was updated. You are not attending. 2 attendees.',
			'polite',
		);

		// A translation that numbers its placeholder.
		mockInteractivityState.i18n.rsvpAttendingOn = 'Le %1$s : vous participez.';
		await send( 'attending', '11 décembre 2099' );
		expect( speak ).toHaveBeenLastCalledWith( 'Le 11 décembre 2099 : vous participez. 2 attendees.', 'polite' );

		// Without the dated strings, as from a page cached before they existed, the message leaves the occurrence out.
		delete mockInteractivityState.i18n.rsvpAttendingOn;
		await send( 'attending', 'December 11, 2099' );
		expect( speak ).toHaveBeenLastCalledWith(
			'Your RSVP was updated. You are attending. 2 attendees.',
			'polite',
		);
	} );

	it( 'uses the plural template when more than one attendee', async () => {
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			responses: { attending: { count: 7 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 7 attendees.',
			'polite',
		);
	} );

	it( 'announces the response status when the server bumps to the waiting list', async () => {
		// The user requested attending, but the event is full and the
		// server answered with waiting_list — the announcement must
		// reflect the actual resulting status.
		rsvpPayload = {
			success: true,
			status: 'waiting_list',
			guests: 0,
			anonymous: false,
			responses: { attending: { count: 5 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are on the waiting list. 5 attendees.',
			'polite',
		);
	} );

	it( 'appends the online-link sentence when the link is revealed by this update', async () => {
		// The online-event-link block initialized with no visible link:
		// this response transitions it from unavailable to available.
		state.posts[ 123 ].onlineEventLink = '';

		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			online_link: 'https://meet.example.test/room',
			responses: { attending: { count: 1 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 1 attendee. The event link is now available on this page.',
			'polite',
		);
	} );

	it( 'does not re-announce a link that was already visible', async () => {
		// e.g. a guest-count update while attending: the response still
		// carries online_link, but the link did not just appear.
		state.posts[ 123 ].onlineEventLink = 'https://meet.example.test/room';

		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 1,
			anonymous: false,
			online_link: 'https://meet.example.test/room',
			responses: { attending: { count: 1 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 1, anonymous: false },
			state,
		);

		// toHaveBeenCalledWith only proves *some* call matched, and the
		// expected string here is identical to the one the singular-count
		// test produces. Pinning the call count makes this assert the
		// absence of the link sentence rather than leaning on the
		// mockClear() in beforeEach to keep history empty.
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 1 attendee.',
			'polite',
		);
	} );

	it( 'does not mention the link when the online-event-link block never initialized', async () => {
		// No onlineEventLink key in state: the block is not on this page,
		// so "available on this page" would be false.
		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			online_link: 'https://meet.example.test/room',
			responses: { attending: { count: 1 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		// Same reasoning as the already-visible case above: the count pins
		// that no second, link-bearing announcement was made.
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 1 attendee.',
			'polite',
		);
	} );

	it( 'replaces positional placeholders that translations may use', async () => {
		mockInteractivityState.i18n.attendeeCountPlural = '%1$d attendees.';

		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			responses: { attending: { count: 3 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 3 attendees.',
			'polite',
		);
	} );

	it( 'announces nothing when i18n strings are unavailable', async () => {
		// No strings — announcing hardcoded English on a localized site
		// would be worse than staying silent.
		delete mockInteractivityState.i18n;

		rsvpPayload = {
			success: true,
			status: 'attending',
			guests: 0,
			anonymous: false,
			responses: { attending: { count: 1 } },
		};

		await sendRsvpApiRequest(
			123,
			{ status: 'attending', guests: 0, anonymous: false },
			state,
		);

		expect( speak ).not.toHaveBeenCalled();
		// The request itself still succeeded.
		expect( state.posts[ 123 ].currentUser.status ).toBe( 'attending' );
	} );
} );

/**
 * The Space half of the button keyboard contract for role="button" anchors
 * (dropdown and RSVP-response-toggle triggers). Space must become a click —
 * and must not scroll the page; every other key must pass through untouched
 * so anchors keep their native Enter behavior.
 */
describe( 'activateOnSpace', () => {
	const makeEvent = ( key, repeat = false ) => ( {
		key,
		repeat,
		preventDefault: jest.fn(),
	} );

	it( 'turns Space into a click and prevents the scroll default', () => {
		const ref = { click: jest.fn() };
		const event = makeEvent( ' ' );

		activateOnSpace( event, ref );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( ref.click ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'still prevents scrolling on key repeat but only clicks once', () => {
		// Holding Space fires repeat keydowns; a native button suppresses
		// the scroll default for the whole hold while activating only once.
		const ref = { click: jest.fn() };
		const event = makeEvent( ' ', true );

		activateOnSpace( event, ref );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( ref.click ).not.toHaveBeenCalled();
	} );

	it( 'leaves Enter alone (anchors handle it natively)', () => {
		const ref = { click: jest.fn() };
		const event = makeEvent( 'Enter' );

		activateOnSpace( event, ref );

		expect( event.preventDefault ).not.toHaveBeenCalled();
		expect( ref.click ).not.toHaveBeenCalled();
	} );

	it( 'leaves Tab alone so focus can move away from the trigger', () => {
		const ref = { click: jest.fn() };
		const event = makeEvent( 'Tab' );

		activateOnSpace( event, ref );

		expect( event.preventDefault ).not.toHaveBeenCalled();
		expect( ref.click ).not.toHaveBeenCalled();
	} );
} );

/**
 * Escape closes only the top-most open element. A calendar event modal can
 * hold an RSVP block that opens a second modal; one Escape must close the
 * inner modal and leave the outer one open, with its focus trap.
 */
describe( 'setupCloseHandlers Escape with nested elements', () => {
	const escape = () =>
		document.dispatchEvent(
			new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } ),
		);
	let cleanups;

	beforeEach( () => {
		cleanups = [];
		document.body.innerHTML = `
			<div class="modal gatherpress--is-visible" id="outer">
				<div class="content">
					<div class="modal gatherpress--is-visible" id="inner">
						<div class="content">
							<div class="menu gatherpress--is-visible" id="menu"></div>
						</div>
					</div>
				</div>
			</div>
		`;
	} );

	afterEach( () => {
		cleanups.forEach( ( cleanup ) => cleanup() );
	} );

	it( 'closes only the inner modal, then the outer one', () => {
		document.getElementById( 'menu' ).classList.remove( 'gatherpress--is-visible' );
		const onClose = jest.fn();
		// One handler per open modal, as modal-manager registers them.
		cleanups.push( setupCloseHandlers( '.modal', '.content', onClose ) );
		cleanups.push( setupCloseHandlers( '.modal', '.content', onClose ) );

		escape();

		expect( onClose ).toHaveBeenCalledTimes( 1 );
		expect( onClose ).toHaveBeenCalledWith( document.getElementById( 'inner' ) );
		expect(
			document.getElementById( 'inner' ).classList.contains( 'gatherpress--is-visible' ),
		).toBe( false );
		expect(
			document.getElementById( 'outer' ).classList.contains( 'gatherpress--is-visible' ),
		).toBe( true );

		escape();

		expect( onClose ).toHaveBeenCalledTimes( 2 );
		expect( onClose ).toHaveBeenLastCalledWith( document.getElementById( 'outer' ) );
	} );

	it( 'closes a dropdown inside a modal before the modal', () => {
		const onModalClose = jest.fn();
		const onMenuClose = jest.fn();
		cleanups.push( setupCloseHandlers( '.modal', '.content', onModalClose ) );
		cleanups.push( setupCloseHandlers( '.menu', null, onMenuClose ) );

		escape();

		expect( onMenuClose ).toHaveBeenCalledTimes( 1 );
		expect( onModalClose ).not.toHaveBeenCalled();
	} );

	it( 'cancels Escape once it closes something, so a dialog around it stays open', () => {
		const onMenuClose = jest.fn();
		cleanups.push( setupCloseHandlers( '.menu', null, onMenuClose ) );

		const handled = new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true, cancelable: true } );

		document.dispatchEvent( handled );

		expect( onMenuClose ).toHaveBeenCalledTimes( 1 );
		expect( handled.defaultPrevented ).toBe( true );

		const unhandled = new KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true, cancelable: true } );

		document.dispatchEvent( unhandled );

		expect( onMenuClose ).toHaveBeenCalledTimes( 1 );
		expect( unhandled.defaultPrevented ).toBe( false );
	} );

	it( 'stops handling Escape after cleanup, even when cleanup runs twice', () => {
		const onClose = jest.fn();
		const cleanup = setupCloseHandlers( '.modal', '.content', onClose );

		cleanup();
		cleanup();
		escape();

		expect( onClose ).not.toHaveBeenCalled();
	} );
} );

describe( 'setupCloseHandlers clicks', () => {
	const isOpen = ( id ) => document.getElementById( id ).classList.contains( 'gatherpress--is-visible' );
	const click = ( id ) => document.getElementById( id ).click();
	let cleanup;

	beforeEach( () => {
		document.body.innerHTML = `
			<div class="modal gatherpress--is-visible" id="modal">
				<div class="content"><button id="in-modal"></button></div>
			</div>
			<div id="dropdown">
				<button id="trigger"></button>
				<div class="menu gatherpress--is-visible" id="menu"><a id="item"></a></div>
			</div>
			<button id="outside"></button>
		`;
	} );

	afterEach( () => cleanup() );

	it( 'closes a modal on its backdrop, not on its content or the page', () => {
		const onClose = jest.fn();

		cleanup = setupCloseHandlers( '.modal', '.content', onClose );

		click( 'in-modal' );
		click( 'outside' );
		expect( isOpen( 'modal' ) ).toBe( true );
		expect( onClose ).not.toHaveBeenCalled();

		click( 'modal' );
		expect( isOpen( 'modal' ) ).toBe( false );
		expect( onClose ).toHaveBeenCalledWith( document.getElementById( 'modal' ) );
	} );

	it( 'closes a dropdown on a click anywhere else, also without a callback', () => {
		cleanup = setupCloseHandlers( '.menu', null );

		click( 'item' );
		click( 'trigger' );
		expect( isOpen( 'menu' ) ).toBe( true );

		click( 'outside' );
		expect( isOpen( 'menu' ) ).toBe( false );
	} );

	it( 'leaves everything alone after cleanup', () => {
		cleanup = setupCloseHandlers( '.menu', null );
		cleanup();

		click( 'outside' );
		expect( isOpen( 'menu' ) ).toBe( true );
	} );
} );

/**
 * The focus trap stays in place on Escape; its owner removes it when its
 * element closes. Otherwise closing an inner modal would drop the trap of the
 * outer modal that is still open.
 */
describe( 'manageFocusTrap', () => {
	let cleanup;

	const byId = ( id ) => document.getElementById( id );
	const press = ( key, options = {} ) => {
		const event = new KeyboardEvent( 'keydown', { key, bubbles: true, cancelable: true, ...options } );

		document.dispatchEvent( event );

		return event;
	};
	const trap = () => {
		cleanup = manageFocusTrap( Array.from( document.querySelectorAll( 'button' ) ) );
	};

	beforeEach( () => {
		document.body.innerHTML =
			'<button id="first">First</button><button id="middle">Middle</button><button id="last">Last</button>';
		// jsdom has no layout, so give the buttons an offsetParent, as an element that shows has.
		Object.defineProperty( HTMLElement.prototype, 'offsetParent', {
			configurable: true,
			get() {
				return 'none' === this.style.display ? null : this.parentNode;
			},
		} );
	} );

	afterEach( () => {
		cleanup();
		delete HTMLElement.prototype.offsetParent;
	} );

	it( 'keeps trapping Tab after Escape until cleanup is called', () => {
		trap();
		press( 'Escape' );
		byId( 'last' ).focus();
		press( 'Tab' );
		expect( byId( 'first' ) ).toBe( document.activeElement );

		cleanup();
		byId( 'last' ).focus();
		press( 'Tab' );
		expect( byId( 'last' ) ).toBe( document.activeElement );
	} );

	it( 'goes from the first control to the last with Shift+Tab', () => {
		trap();
		byId( 'first' ).focus();

		expect( press( 'Tab', { shiftKey: true } ).defaultPrevented ).toBe( true );
		expect( byId( 'last' ) ).toBe( document.activeElement );
	} );

	it.each( [
		[ 'Tab from a control in between', 'middle', 'Tab', {} ],
		[ 'Shift+Tab from a control in between', 'middle', 'Tab', { shiftKey: true } ],
		[ 'another key on the last control', 'last', 'Enter', {} ],
	] )( 'leaves %s to the browser', ( description, id, key, options ) => {
		trap();
		byId( id ).focus();

		expect( press( key, options ).defaultPrevented ).toBe( false );
		expect( byId( id ) ).toBe( document.activeElement );
	} );

	it.each( [
		[ 'display', 'none' ],
		[ 'visibility', 'hidden' ],
		[ 'opacity', '0' ],
	] )( 'skips a control hidden with %s', ( property, value ) => {
		byId( 'last' ).style[ property ] = value;
		trap();
		byId( 'middle' ).focus();
		press( 'Tab' );

		expect( byId( 'first' ) ).toBe( document.activeElement );
	} );

	it.each( [
		[ 'no list of controls', () => undefined ],
		[ 'an empty list', () => [] ],
		[
			'only hidden controls',
			() => {
				byId( 'last' ).style.display = 'none';

				return [ byId( 'last' ) ];
			},
		],
	] )( 'traps nothing with %s', ( description, getControls ) => {
		cleanup = manageFocusTrap( getControls() );
		byId( 'last' ).focus();

		expect( press( 'Tab' ).defaultPrevented ).toBe( false );
	} );
} );

describe( 'postKey', () => {
	it( 'is the post ID, with the occurrence for a repeating event', () => {
		expect( postKey( { postId: 123 } ) ).toBe( 123 );
		expect( postKey( { postId: 123, recurrenceId: '20990105T190000' } ) ).toBe( '123:20990105T190000' );
		expect( postKey( { recurrenceId: '20990105T190000' } ) ).toBe( 0 );
		expect( postKey() ).toBe( 0 );
		expect( postKey( null ) ).toBe( 0 );
	} );
} );

describe( 'getNonce', () => {
	beforeEach( () => {
		getNonce.clearCache();

		global.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () => Promise.resolve( { nonce: 'test-nonce' } ),
			} ),
		);
	} );

	it( 'asks for the nonce with POST, once per page', async () => {
		expect( await getNonce() ).toBe( 'test-nonce' );
		expect( await getNonce() ).toBe( 'test-nonce' );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( global.fetch ).toHaveBeenCalledWith(
			'https://example.test/wp-json/gatherpress/v1/nonce',
			expect.objectContaining( {
				method: 'POST',
				credentials: 'same-origin',
			} ),
		);
	} );

	it( 'asks once when two controls need it at the same time', async () => {
		expect( await Promise.all( [ getNonce(), getNonce() ] ) ).toEqual( [ 'test-nonce', 'test-nonce' ] );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks again after a request that failed', async () => {
		global.fetch.mockImplementationOnce( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) );

		expect( await getNonce() ).toBeNull();
		expect( await getNonce() ).toBe( 'test-nonce' );
	} );
} );
