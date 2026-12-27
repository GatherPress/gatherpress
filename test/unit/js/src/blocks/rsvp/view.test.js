/**
 * External dependencies
 */
import {
	describe,
	expect,
	it,
	jest,
	beforeEach,
	afterEach,
} from '@jest/globals';
import { waitFor } from '@testing-library/react';

/**
 * Mock the Interactivity API with a namespace-merging store so every
 * module contributing to the `gatherpress` namespace (rsvp view,
 * modal-manager view, helpers) shares one registry, mirroring the
 * real runtime.
 */
jest.mock(
	'@wordpress/interactivity',
	() => {
		const registries = {};

		return {
			store: ( name, config = {} ) => {
				if ( ! registries[ name ] ) {
					registries[ name ] = {
						state: {},
						actions: {},
						callbacks: {},
					};
				}

				const registry = registries[ name ];

				Object.assign( registry.state, config.state );
				Object.assign( registry.actions, config.actions );
				Object.assign( registry.callbacks, config.callbacks );

				return registry;
			},
			getElement: jest.fn(),
			getContext: jest.fn(),
			withSyncEvent: jest.fn( ( fn ) => {
				fn.sync = true;
				return fn;
			} ),
		};
	},
	{ virtual: true },
);

/**
 * Mock the a11y module so the guest count tests can count announcements.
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
import { store, getElement, getContext } from '@wordpress/interactivity';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { getNonce, sendRsvpApiRequest } from '@src/helpers/interactivity';
// Import the actual modules so their actions register on the shared store.
import '@src/blocks/rsvp/view';
import '@src/blocks/modal-manager/view';

// The real modal actions, kept before any test swaps in a spy.
const { openModal: realOpenModal, closeModal: realCloseModal } =
	store( 'gatherpress' ).actions;

/**
 * Regression coverage for #1719 — after a successful RSVP from the
 * `no_status` state, updateRsvp switches to the attending state's modal.
 * When the attending state markup is missing (malformed or partial block
 * content), it used to call `openModal( null, null )` and throw, which
 * surfaced a bogus "RSVP API request failed" alert even though the RSVP
 * was saved.
 */
describe( 'rsvp updateRsvp post-success modal switch', () => {
	let state;
	let actions;

	beforeEach( () => {
		( { state, actions } = store( 'gatherpress' ) );

		// Reset shared registry state between tests.
		delete state.posts;
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';

		// The modal actions' own behavior is covered in the modal-manager
		// tests; here only the call routing matters.
		actions.openModal = jest.fn();
		actions.closeModal = jest.fn();

		getNonce.clearCache();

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
				json: () =>
					Promise.resolve( {
						success: true,
						status: 'attending',
						guests: 0,
						anonymous: false,
					} ),
			} );
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
	} );

	/**
	 * Builds the RSVP block DOM and wires getElement/getContext to the
	 * `no_status` trigger button.
	 *
	 * @param {boolean} withAttendingState - Whether to include the attending
	 *                                     state's container in the markup.
	 * @return {Object} The trigger button and (possibly null) attending button.
	 */
	function setupDom( withAttendingState ) {
		const attendingMarkup = withAttendingState
			? `<div data-rsvp-status="attending">
					<button type="button" class="gatherpress-rsvp--trigger-update">Edit RSVP</button>
				</div>`
			: '';

		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp">
				<div data-rsvp-status="no_status">
					<button type="button" class="gatherpress-rsvp--trigger-update">Attend</button>
				</div>
				${ attendingMarkup }
			</div>
		`;

		const trigger = document.querySelector(
			'[data-rsvp-status="no_status"] button',
		);

		getElement.mockReturnValue( { ref: trigger } );
		getContext.mockReturnValue( { postId: 123 } );

		return {
			trigger,
			attendingButton: document.querySelector(
				'[data-rsvp-status="attending"] button',
			),
		};
	}

	it( 'switches to the attending modal when its markup is present', async () => {
		const { trigger, attendingButton } = setupDom( true );

		actions.updateRsvp( { preventDefault: jest.fn() } );

		// closeModal is the last step of the flow, so waiting on it means the
		// whole chain has settled without racing a fixed sleep against it.
		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( actions.openModal ).toHaveBeenCalledWith(
			null,
			attendingButton,
		);
		expect( actions.closeModal ).toHaveBeenCalledWith(
			null,
			trigger,
			false,
		);
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'sends the occurrence of a repeating event its context names', async () => {
		setupDom( true );
		getContext.mockReturnValue( { postId: 123, recurrenceId: '20990112T190000' } );

		actions.updateRsvp( { preventDefault: jest.fn() } );

		await waitFor( () => expect( global.fetch ).toHaveBeenCalled() );

		const body = JSON.parse( global.fetch.mock.calls.at( -1 )[ 1 ].body );

		expect( body.post_id ).toBe( 123 );
		expect( body.recurrence_id ).toBe( '20990112T190000' );
	} );

	it( 'keeps each occurrence of a repeating event in its own state', async () => {
		setupDom( true );
		getContext.mockReturnValue( { postId: 123, recurrenceId: '20990112T190000' } );

		actions.updateRsvp( { preventDefault: jest.fn() } );

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( state.posts[ '123:20990112T190000' ].currentUser.status ).toBe( 'attending' );
		expect( state.posts[ '123:20990119T190000' ] ).toBeUndefined();
		expect( state.posts[ 123 ] ).toBeUndefined();
	} );

	it( 'fully closes the modal instead of throwing when the attending markup is missing (#1719)', async () => {
		const { trigger } = setupDom( false );

		actions.updateRsvp( { preventDefault: jest.fn() } );

		// openModal is decided synchronously before closeModal is scheduled,
		// so once closeModal has fired the negative assertion below is settled.
		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( actions.openModal ).not.toHaveBeenCalled();
		expect( actions.closeModal ).toHaveBeenCalledWith(
			null,
			trigger,
			true,
		);
		// The RSVP succeeded; no failure alert may fire.
		expect( window.alert ).not.toHaveBeenCalled();
	} );
} );

/**
 * Focus after an RSVP change (#2428). The `renderRsvpBlock` watch shows the
 * container of the new status some time after the request resolves, so the
 * post-success modal switch must wait for that, and must follow the status
 * the server returned rather than the one requested.
 */
describe( 'rsvp updateRsvp focus after the status changes (#2428)', () => {
	const STATUSES = [ 'no_status', 'attending', 'waiting_list', 'not_attending' ];
	// How long the simulated watch takes to show the new state. Longer than
	// the 10 ms the old code waited, so a fixed-delay switch loses the race.
	const WATCH_DELAY = 40;

	let state;
	let actions;
	let calls;

	/**
	 * Whether an element sits in a visible RSVP status container.
	 *
	 * @param {HTMLElement} el The element.
	 * @return {boolean} True when no ancestor carries the hidden class.
	 */
	const isShown = ( el ) => ! el.closest( '.gatherpress--is-hidden' );

	/**
	 * Mirrors what the `renderRsvpBlock` watch does with the status classes,
	 * including its fallback to no_status when the block has no container
	 * for the status (#1719).
	 *
	 * @param {string} status The status to show.
	 */
	const applyStatus = ( status ) => {
		const shown = document.querySelector( `[data-rsvp-status="${ status }"]` )
			? status
			: 'no_status';

		document.querySelectorAll( '[data-rsvp-status]' ).forEach( ( el ) => {
			el.classList.toggle(
				'gatherpress--is-hidden',
				el.dataset.rsvpStatus !== shown,
			);
		} );
	};

	/**
	 * Builds an RSVP block with one container per status, each with the
	 * update button its modal holds, and shows `current`.
	 *
	 * @param {string}   current The status shown on load.
	 * @param {string[]} omit    Statuses to leave out (partial block markup).
	 */
	const setupDom = ( current, omit = [] ) => {
		const containers = STATUSES.filter(
			( status ) => ! omit.includes( status ),
		).map( ( status ) => {
			// The no_status modal's button is Attend, the not_attending one
			// is Attending, and the others are Not Attending.
			const setStatus = {
				no_status: '',
				not_attending: 'attending',
			}[ status ] ?? 'not_attending';

			return `<div data-rsvp-status="${ status }">
				<button type="button" class="gatherpress-rsvp--trigger-update" data-set-status="${ setStatus }">${ status }</button>
			</div>`;
		} );

		document.body.innerHTML = `<div class="wp-block-gatherpress-rsvp">${ containers.join( '' ) }</div>`;

		applyStatus( current );
	};

	const button = ( status ) =>
		document.querySelector( `[data-rsvp-status="${ status }"] button` );

	/**
	 * Clicks the update button of `from`; the server answers `to`, and the
	 * simulated watch shows `to` after WATCH_DELAY (or never, if `show` is false).
	 *
	 * @param {string}  from The status whose button is pressed.
	 * @param {string}  to   The status the server returns.
	 * @param {boolean} show Whether the watch shows the new status.
	 * @return {HTMLElement} The pressed button.
	 */
	const respond = ( from, to, show = true ) => {
		global.fetch = jest.fn( ( url ) => {
			if ( url.endsWith( '/nonce' ) ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { nonce: 'test-nonce' } ),
				} );
			}

			if ( show ) {
				setTimeout( () => applyStatus( to ), WATCH_DELAY );
			}

			return Promise.resolve( {
				status: 200,
				json: () =>
					Promise.resolve( {
						success: true,
						status: to,
						guests: 0,
						anonymous: false,
					} ),
			} );
		} );

		const trigger = button( from );

		getElement.mockReturnValue( { ref: trigger } );
		getContext.mockReturnValue( { postId: 321 } );
		actions.updateRsvp( { preventDefault: jest.fn() } );

		return trigger;
	};

	beforeEach( () => {
		( { state, actions } = store( 'gatherpress' ) );

		delete state.posts;
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';

		// Record each modal call with whether its element was visible at
		// that moment: a focus() aimed at a hidden element is lost.
		calls = [];
		actions.openModal = jest.fn( ( event, el ) => {
			calls.push( { action: 'open', el, shown: isShown( el ) } );
		} );
		actions.closeModal = jest.fn( ( event, el, findActiveSibling ) => {
			calls.push( {
				action: 'close',
				el,
				findActiveSibling,
				shown: isShown( el ),
			} );
		} );

		getNonce.clearCache();

		window.alert = jest.fn();
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
	} );

	it( 'opens the waiting list modal when Attend puts the person on the waiting list', async () => {
		setupDom( 'no_status' );
		const trigger = respond( 'no_status', 'waiting_list' );

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		const open = calls.find( ( call ) => 'open' === call.action );

		expect( open?.el ).toBe( button( 'waiting_list' ) );
		expect( open?.shown ).toBe( true );
		expect( actions.closeModal ).toHaveBeenCalledWith( null, trigger, false );
	} );

	it( 'opens the attending modal only after the attending state is shown', async () => {
		setupDom( 'no_status' );
		respond( 'no_status', 'attending' );

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		const open = calls.find( ( call ) => 'open' === call.action );

		expect( open?.el ).toBe( button( 'attending' ) );
		expect( open?.shown ).toBe( true );
	} );

	it( 'fully closes after Not Attending only once the old state is hidden', async () => {
		setupDom( 'attending' );
		const trigger = respond( 'attending', 'not_attending' );

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( actions.openModal ).not.toHaveBeenCalled();
		expect( actions.closeModal ).toHaveBeenCalledWith( null, trigger, true );
		// closeModal finds the visible sibling to focus only when the
		// pressed button's container is already hidden.
		expect( calls[ 0 ].shown ).toBe( false );
	} );

	it( 'changes the answer without an error on a page without modals, which has no modal actions', async () => {
		const onError = jest.fn( ( event ) => event.preventDefault() );

		window.addEventListener( 'error', onError );
		Object.assign( actions, { openModal: undefined, closeModal: undefined } );
		setupDom( 'no_status' );
		respond( 'no_status', 'attending' );

		await waitFor( () => expect( isShown( button( 'attending' ) ) ).toBe( true ) );
		// The modal would close a moment later.
		await new Promise( ( resolve ) => setTimeout( resolve, 50 ) );

		window.removeEventListener( 'error', onError );
		expect( onError ).not.toHaveBeenCalled();
	} );

	it( 'waits for the no_status fallback when the block has no container for the new status', async () => {
		// Someone who declined presses Attend on a full event, and the block
		// markup has no waiting_list container (#1719 partial markup).
		setupDom( 'not_attending', [ 'waiting_list' ] );
		const trigger = respond( 'not_attending', 'waiting_list' );

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( actions.openModal ).not.toHaveBeenCalled();
		expect( actions.closeModal ).toHaveBeenCalledWith( null, trigger, true );
		// The watch has hidden not_attending and shown no_status, so
		// closeModal moves focus to the visible no_status trigger.
		expect( calls[ 0 ].shown ).toBe( false );
		expect( isShown( button( 'no_status' ) ) ).toBe( true );
	} );

	it( 'fully closes the modal when the block has neither the new status nor a no_status container', async () => {
		// Partial markup with nothing to wait for: whenStatusShown() gets no
		// container and gives up at once, so updateRsvp() closes the modal.
		setupDom( 'not_attending', [ 'attending', 'no_status' ] );
		const trigger = respond( 'not_attending', 'attending', false );

		expect( actions.closeModal ).not.toHaveBeenCalled();

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );

		expect( actions.openModal ).not.toHaveBeenCalled();
		expect( actions.closeModal ).toHaveBeenCalledWith( null, trigger, true );
		expect( window.alert ).not.toHaveBeenCalled();
	} );

	it( 'still closes the modal when the new state never shows', async () => {
		setupDom( 'no_status' );
		const trigger = respond( 'no_status', 'attending', false );

		await waitFor(
			() => expect( actions.closeModal ).toHaveBeenCalled(),
			{ timeout: 3000 },
		);

		expect( actions.openModal ).not.toHaveBeenCalled();
		expect( actions.closeModal ).toHaveBeenCalledWith( null, trigger, true );
		expect( window.alert ).not.toHaveBeenCalled();
	} );
} );

/**
 * Someone who gives up their place before RSVPs open can't take it back until
 * then, so the block warns them, and then says when RSVPs open.
 */
describe( 'rsvp canceling before RSVPs open', () => {
	let state;
	let actions;
	let callbacks;

	beforeEach( () => {
		( { state, actions, callbacks } = store( 'gatherpress' ) );
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';
		state.posts = { 77: { currentUser: { status: 'attending', guests: 0, anonymous: 0 } } };
		actions.closeModal = jest.fn();
		getNonce.clearCache();
		getContext.mockReturnValue( { postId: 77 } );

		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp">
				<div data-rsvp-status="no_status" class="gatherpress--is-hidden"></div>
				<div data-rsvp-status="attending"><button type="button" data-set-status="not_attending"></button></div>
				<div data-rsvp-status="not_attending" class="gatherpress--is-hidden"></div>
				<div data-rsvp-status="not_open_yet" class="gatherpress--is-hidden" data-cancel-warning="Not until May 1.">
					<p>RSVPs open on May 1.</p>
				</div>
			</div>
		`;

		global.fetch = jest.fn( ( url ) =>
			Promise.resolve( {
				status: 200,
				json: () =>
					Promise.resolve(
						url.endsWith( '/nonce' )
							? { nonce: 'test-nonce' }
							: { success: true, status: 'not_attending', guests: 0, anonymous: 0 },
					),
			} ),
		);
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
	} );

	const container = ( status ) => document.querySelector( `[data-rsvp-status="${ status }"]` );
	const render = () => {
		getElement.mockReturnValue( { ref: document.querySelector( '.wp-block-gatherpress-rsvp' ) } );
		callbacks.renderRsvpBlock();
	};
	const cancel = () => {
		getElement.mockReturnValue( { ref: document.querySelector( 'button' ) } );
		actions.updateRsvp( { preventDefault: jest.fn() } );
	};

	it( 'keeps the place when the person changes their mind', () => {
		window.confirm = jest.fn( () => false );
		cancel();

		expect( window.confirm ).toHaveBeenCalledWith( 'Not until May 1.' );
		expect( global.fetch ).not.toHaveBeenCalled();
		expect( state.posts[ 77 ].currentUser.status ).toBe( 'attending' );
	} );

	it( 'says when RSVPs open once the place is given up, and focuses it', async () => {
		window.confirm = jest.fn( () => true );
		cancel();

		await waitFor( () => expect( state.posts[ 77 ].currentUser.status ).toBe( 'not_attending' ) );
		render();

		expect( container( 'not_open_yet' ).classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( container( 'not_attending' ).classList ).toContain( 'gatherpress--is-hidden' );

		await waitFor( () => expect( document.activeElement ).toBe( container( 'not_open_yet' ) ) );
		expect( actions.closeModal ).toHaveBeenCalled();
	} );

	it( 'focuses the message when the button is not in a modal', async () => {
		window.confirm = jest.fn( () => true );
		actions.closeModal = realCloseModal;
		cancel();

		await waitFor( () => expect( state.posts[ 77 ].currentUser.status ).toBe( 'not_attending' ) );
		render();

		await waitFor( () => expect( document.activeElement ).toBe( container( 'not_open_yet' ) ) );
	} );

	it( 'keeps the message away while the person has a place', () => {
		render();

		expect( container( 'attending' ).classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( container( 'not_open_yet' ).classList ).toContain( 'gatherpress--is-hidden' );
	} );

	it( 'cancels without a warning when the button is outside its block', async () => {
		window.confirm = jest.fn();
		document.querySelector( '.wp-block-gatherpress-rsvp' ).className = '';
		cancel();

		await waitFor( () => expect( state.posts[ 77 ].currentUser.status ).toBe( 'not_attending' ) );
		expect( window.confirm ).not.toHaveBeenCalled();
	} );

	it( 'works the same once RSVPs close', () => {
		container( 'not_open_yet' ).dataset.rsvpStatus = 'closed';
		state.posts[ 77 ].currentUser.status = 'not_attending';
		render();

		expect( container( 'closed' ).classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( container( 'not_attending' ).classList ).toContain( 'gatherpress--is-hidden' );
	} );

	it( 'cancels without a warning when RSVPs are open', async () => {
		window.confirm = jest.fn();
		container( 'not_open_yet' ).remove();
		cancel();

		await waitFor( () => expect( state.posts[ 77 ].currentUser.status ).toBe( 'not_attending' ) );
		render();

		await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );
		expect( window.confirm ).not.toHaveBeenCalled();
		expect( container( 'not_attending' ).classList ).not.toContain( 'gatherpress--is-hidden' );
	} );
} );

/**
 * Where focus lands after an RSVP change, with the real modal actions (#2428).
 * Each status container holds a modal manager, as on the front end. jsdom has
 * no layout, so it cannot show focus dropping to the page body; these tests
 * pin which control receives focus instead.
 */
describe( 'rsvp updateRsvp focus target with the real modal actions (#2428)', () => {
	// The first control in each status's modal, which openModal focuses.
	const FIRST_CONTROL = {
		no_status: '<button type="button" class="gatherpress-rsvp--trigger-update" data-set-status="">Attend</button>',
		attending: '<input type="number" class="guests" /><button type="button" class="gatherpress-rsvp--trigger-update" data-set-status="not_attending">Not Attending</button>',
		waiting_list: '<input type="checkbox" class="anonymous" /><button type="button" class="gatherpress-rsvp--trigger-update" data-set-status="not_attending">Not Attending</button>',
		not_attending: '<button type="button" class="gatherpress-rsvp--trigger-update" data-set-status="attending">Attending</button>',
	};

	let state;
	let actions;

	const container = ( status ) =>
		document.querySelector( `[data-rsvp-status="${ status }"]` );
	const modal = ( status ) =>
		container( status ).querySelector( '.wp-block-gatherpress-modal' );

	/**
	 * Builds the RSVP block with a modal manager per status, shows `current`
	 * and opens its modal with focus on its update button.
	 *
	 * @param {string} current The status shown on load.
	 * @return {HTMLElement} The focused update button.
	 */
	const setupDom = ( current ) => {
		document.body.innerHTML = `<div class="wp-block-gatherpress-rsvp">${ Object.keys(
			FIRST_CONTROL,
		)
			.map(
				( status ) => `<div data-rsvp-status="${ status }" class="${
					status === current ? '' : 'gatherpress--is-hidden'
				}">
					<div class="wp-block-gatherpress-modal-manager">
						<div class="gatherpress-modal--trigger-open"><button type="button">Edit RSVP</button></div>
						<dialog class="wp-block-gatherpress-modal"${ status === current ? ' open' : '' }>
							<div class="wp-block-gatherpress-modal-content">${ FIRST_CONTROL[ status ] }</div>
						</dialog>
					</div>
				</div>`,
			)
			.join( '' ) }</div>`;

		const trigger = modal( current ).querySelector(
			'.gatherpress-rsvp--trigger-update',
		);

		trigger.focus();

		return trigger;
	};

	/**
	 * Presses `trigger`; the server answers `to`, and the simulated
	 * renderRsvpBlock watch shows `to` 40 ms later.
	 *
	 * @param {HTMLElement} trigger The pressed update button.
	 * @param {string}      to      The status the server returns.
	 */
	const respond = ( trigger, to ) => {
		global.fetch = jest.fn( ( url ) => {
			if ( url.endsWith( '/nonce' ) ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { nonce: 'test-nonce' } ),
				} );
			}

			setTimeout( () => {
				document.querySelectorAll( '[data-rsvp-status]' ).forEach( ( el ) => {
					el.classList.toggle(
						'gatherpress--is-hidden',
						el.dataset.rsvpStatus !== to,
					);
				} );
			}, 40 );

			return Promise.resolve( {
				status: 200,
				json: () =>
					Promise.resolve( {
						success: true,
						status: to,
						guests: 0,
						anonymous: false,
					} ),
			} );
		} );

		getElement.mockReturnValue( { ref: trigger } );
		getContext.mockReturnValue( { postId: 654 } );
		actions.updateRsvp( { preventDefault: jest.fn() } );
	};

	beforeEach( () => {
		( { state, actions } = store( 'gatherpress' ) );

		delete state.posts;
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';

		actions.openModal = realOpenModal;
		actions.closeModal = realCloseModal;

		getNonce.clearCache();

		window.alert = jest.fn();
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		delete global.fetch;
		document.body.innerHTML = '';
	} );

	it( 'focuses the first control of the waiting list modal when Attend lands on the waiting list', async () => {
		respond( setupDom( 'no_status' ), 'waiting_list' );

		// The starting modal closes on its own timer, just after focus moves.
		await waitFor( () => {
			expect( document.activeElement ).toBe(
				modal( 'waiting_list' ).querySelector( '.anonymous' ),
			);
			expect( modal( 'no_status' ).open ).toBe( false );
		} );

		expect( modal( 'waiting_list' ).open ).toBe( true );
	} );

	it( 'focuses the number of guests in the attending modal after Attend', async () => {
		respond( setupDom( 'no_status' ), 'attending' );

		// The starting modal closes on its own timer, just after focus moves.
		await waitFor( () => {
			expect( document.activeElement ).toBe(
				modal( 'attending' ).querySelector( '.guests' ),
			);
			expect( modal( 'no_status' ).open ).toBe( false );
		} );
	} );

	it( 'focuses the Edit RSVP trigger of the not attending state after Not Attending', async () => {
		respond( setupDom( 'attending' ), 'not_attending' );

		await waitFor( () =>
			expect( document.activeElement ).toBe(
				container( 'not_attending' ).querySelector(
					'.gatherpress-modal--trigger-open button',
				),
			),
		);

		// The attending modal closes even though its state is now hidden: an
		// open modal dialog there would leave the rest of the page inert.
		expect( modal( 'attending' ).open ).toBe( false );
	} );
} );

describe( 'rsvp updateRsvp without JavaScript (#2039)', () => {
	it( 'is synchronous, so preventDefault() keeps the no-JavaScript form from submitting', () => {
		expect( store( 'gatherpress' ).actions.updateRsvp.sync ).toBe( true );
	} );
} );

describe( 'rsvp updateRsvp without JavaScript (#2039)', () => {
	it( 'is synchronous, so preventDefault() keeps the no-JavaScript form from submitting', () => {
		expect( store( 'gatherpress' ).actions.updateRsvp.sync ).toBe( true );
	} );

	it( 'takes the guest count and anonymity fields out of the no-JavaScript form, so Enter does not submit it', () => {
		const { callbacks } = store( 'gatherpress' );
		const guests = document.createElement( 'input' );
		const anonymous = document.createElement( 'input' );

		anonymous.type = 'checkbox';
		guests.setAttribute( 'form', 'gatherpress-rsvp-form-987-1' );
		anonymous.setAttribute( 'form', 'gatherpress-rsvp-form-987-1' );
		getContext.mockReturnValue( { postId: 987 } );

		getElement.mockReturnValue( { ref: guests } );
		callbacks.setGuestCount();
		getElement.mockReturnValue( { ref: anonymous } );
		callbacks.monitorAnonymousStatus();

		expect( guests.hasAttribute( 'form' ) ).toBe( false );
		expect( anonymous.hasAttribute( 'form' ) ).toBe( false );
	} );
} );

/**
 * Each arrow key step in "Number of guests?" is a change. The count is saved
 * and announced once, a moment after the last change, or at once when the
 * field loses focus or the page is left.
 */
describe( 'rsvp guest count saves once after the last change', () => {
	const POST_ID = 555;
	let state;
	let actions;
	let input;
	let rsvpResponse;

	const rsvpPosts = () =>
		global.fetch.mock.calls.filter( ( [ url ] ) => url.endsWith( '/rsvp' ) );
	const sentGuests = () =>
		rsvpPosts().map( ( [ , options ] ) => JSON.parse( options.body ).guests );

	/**
	 * Sets the field to a value and runs the change action, as one arrow key step does.
	 *
	 * @since 0.37.0
	 *
	 * @param {number} value The new guest count.
	 *
	 * @return {void}
	 */
	function step( value ) {
		input.value = String( value );
		getElement.mockReturnValue( { ref: input } );
		actions.updateGuestCount();
	}

	beforeEach( () => {
		jest.useFakeTimers();
		( { state, actions } = store( 'gatherpress' ) );

		delete state.posts;
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';
		state.i18n = {
			rsvpAttending: 'Your RSVP was updated. You are attending.',
			attendeeCountPlural: '%d attendees.',
		};
		state.posts = {
			[ POST_ID ]: {
				currentUser: { status: 'attending', guests: 0, anonymous: 0 },
			},
		};

		getNonce.clearCache();
		speak.mockClear();
		window.alert = jest.fn();
		jest.spyOn( console, 'warn' ).mockImplementation( () => {} );

		document.body.innerHTML =
			'<input type="number" name="gatherpress_rsvp_guests" value="0" />';
		input = document.querySelector( 'input' );
		jest.spyOn( input, 'focus' );
		getContext.mockReturnValue( { postId: POST_ID } );

		rsvpResponse = ( body ) => ( {
			success: true,
			status: 'attending',
			guests: body.guests,
			anonymous: 0,
			responses: { attending: { count: 5 + body.guests } },
		} );

		global.fetch = jest.fn( ( url, options ) => {
			if ( url.endsWith( '/nonce' ) ) {
				return Promise.resolve( {
					json: () => Promise.resolve( { nonce: 'test-nonce' } ),
				} );
			}

			return Promise.resolve( {
				status: 200,
				json: () =>
					Promise.resolve( rsvpResponse( JSON.parse( options.body ) ) ),
			} );
		} );
	} );

	afterEach( () => {
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete global.fetch;
		delete state.i18n;
	} );

	it( 'sends one request and one announcement for the last of several steps', async () => {
		step( 1 );
		step( 2 );
		await jest.advanceTimersByTimeAsync( 499 );

		expect( rsvpPosts() ).toHaveLength( 0 );
		// The count shown in the block follows each step at once.
		expect( state.posts[ POST_ID ].currentUser.guests ).toBe( 2 );

		step( 3 );
		await jest.advanceTimersByTimeAsync( 499 );

		expect( rsvpPosts() ).toHaveLength( 0 );

		await jest.advanceTimersByTimeAsync( 1 );
		await jest.advanceTimersByTimeAsync( 20 );

		expect( sentGuests() ).toEqual( [ 3 ] );
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			'Your RSVP was updated. You are attending. 8 attendees.',
			'polite',
		);
		// Focus is still on the field, so it goes back there after the update.
		expect( input.focus ).toHaveBeenCalled();
	} );

	it( 'saves the waiting count at once when the field loses focus, without taking focus back', async () => {
		step( 1 );
		step( 2 );
		actions.saveGuestCount();
		await jest.advanceTimersByTimeAsync( 0 );

		expect( sentGuests() ).toEqual( [ 2 ] );

		await jest.advanceTimersByTimeAsync( 1000 );

		expect( sentGuests() ).toEqual( [ 2 ] );
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( input.focus ).not.toHaveBeenCalled();
	} );

	it( 'does nothing on blur when no count is waiting', async () => {
		actions.saveGuestCount();
		getContext.mockReturnValue( {} );
		actions.saveGuestCount();
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( rsvpPosts() ).toHaveLength( 0 );
	} );

	it( 'saves the waiting count when the page is left', async () => {
		step( 4 );
		window.dispatchEvent( new Event( 'pagehide' ) );
		await jest.advanceTimersByTimeAsync( 0 );

		expect( sentGuests() ).toEqual( [ 4 ] );
		expect( rsvpPosts()[ 0 ][ 1 ].keepalive ).toBe( true );

		await jest.advanceTimersByTimeAsync( 1000 );

		expect( rsvpPosts() ).toHaveLength( 1 );
	} );

	it( 'drops the waiting save when an RSVP button sends the latest count first', async () => {
		step( 2 );

		const button = document.createElement( 'button' );

		button.dataset.setStatus = 'not_attending';
		document.body.append( button );
		getElement.mockReturnValue( { ref: button } );
		actions.updateRsvp( { preventDefault: jest.fn() } );
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( rsvpPosts() ).toHaveLength( 1 );
		expect( JSON.parse( rsvpPosts()[ 0 ][ 1 ].body ) ).toMatchObject( {
			status: 'not_attending',
			guests: 2,
		} );
	} );

	it( 'shows one error when the save fails', async () => {
		rsvpResponse = () => ( { success: false } );

		step( 1 );
		step( 2 );
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( rsvpPosts() ).toHaveLength( 1 );
		expect( window.alert ).toHaveBeenCalledTimes( 1 );
		expect( console ).toHaveWarned();
		expect( speak ).not.toHaveBeenCalled();
	} );

	/**
	 * Makes the next RSVP request wait until the returned function is called.
	 *
	 * @since 0.37.0
	 *
	 * @return {Function} Lets the held request answer.
	 */
	function holdNextSave() {
		const answer = rsvpResponse;
		let release;
		const gate = new Promise( ( resolve ) => {
			release = resolve;
		} );

		rsvpResponse = ( body ) => {
			rsvpResponse = answer;
			return gate.then( () => answer( body ) );
		};

		return release;
	}

	it( 'sends the count entered last when an RSVP button follows an older answer', async () => {
		const release = holdNextSave();

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );
		step( 2 );

		// The answer to the save of 1 puts 1 back in state while 2 waits.
		release();
		await jest.advanceTimersByTimeAsync( 0 );

		expect( state.posts[ POST_ID ].currentUser.guests ).toBe( 1 );

		const button = document.createElement( 'button' );

		button.dataset.setStatus = 'attending';
		document.body.append( button );
		getElement.mockReturnValue( { ref: button } );
		actions.updateRsvp( { preventDefault: jest.fn() } );
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );
		expect( JSON.parse( rsvpPosts()[ 1 ][ 1 ].body ).status ).toBe( 'attending' );
	} );

	it( 'sends a newer count only after the save on its way has answered', async () => {
		const release = holdNextSave();

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );

		expect( sentGuests() ).toEqual( [ 1 ] );

		step( 2 );
		await jest.advanceTimersByTimeAsync( 1000 );

		// The first save has not answered, so the newer count waits.
		expect( sentGuests() ).toEqual( [ 1 ] );

		release();
		await jest.advanceTimersByTimeAsync( 0 );
		await jest.advanceTimersByTimeAsync( 20 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );
		expect( state.posts[ POST_ID ].currentUser.guests ).toBe( 2 );
	} );

	it( 'keeps the newer count in the field when the answer to an older save arrives', async () => {
		const release = holdNextSave();
		const { callbacks } = store( 'gatherpress' );

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );
		step( 2 );
		release();
		await jest.advanceTimersByTimeAsync( 0 );

		// The answer for 1 is in the state, but 2 still waits to be saved.
		expect( state.posts[ POST_ID ].currentUser.guests ).toBe( 1 );
		getElement.mockReturnValue( { ref: input } );
		callbacks.setGuestCount();
		expect( input.value ).toBe( '2' );

		await jest.advanceTimersByTimeAsync( 1000 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );
		callbacks.setGuestCount();
		expect( input.value ).toBe( '2' );
	} );

	it( 'lowers the most guests to the saved count only once RSVPs close', () => {
		const { callbacks } = store( 'gatherpress' );

		state.posts[ POST_ID ].currentUser.guests = 1;
		input.max = '5';
		getElement.mockReturnValue( { ref: input } );
		callbacks.setGuestCount();
		expect( input.max ).toBe( '5' );

		input.dataset.closedGuestLimit = '2';
		callbacks.setGuestCount();
		expect( input.max ).toBe( '1' );

		// The organizer lowered the limit below what this attendee brings.
		state.posts[ POST_ID ].currentUser.guests = 4;
		callbacks.setGuestCount();
		expect( input.max ).toBe( '2' );
	} );

	it( 'keeps the newer count in the field while it is on its way', async () => {
		const releaseFirst = holdNextSave();
		const { callbacks } = store( 'gatherpress' );

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );
		step( 2 );
		await jest.advanceTimersByTimeAsync( 500 );

		const releaseSecond = holdNextSave();

		releaseFirst();
		await jest.advanceTimersByTimeAsync( 0 );

		// The answer for 1 is in the state, and the save of 2 is on its way.
		expect( sentGuests() ).toEqual( [ 1, 2 ] );
		expect( state.posts[ POST_ID ].currentUser.guests ).toBe( 1 );
		getElement.mockReturnValue( { ref: input } );
		callbacks.setGuestCount();
		expect( input.value ).toBe( '2' );

		releaseSecond();
		await jest.advanceTimersByTimeAsync( 20 );

		// Nothing newer is left, so the field follows the saved count again.
		input.value = '9';
		callbacks.setGuestCount();
		expect( input.value ).toBe( '2' );
	} );

	it( 'on blur, queues the count behind the save on its way without taking focus back', async () => {
		const release = holdNextSave();

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );
		step( 2 );
		actions.saveGuestCount();
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( sentGuests() ).toEqual( [ 1 ] );

		// Focus has moved on to the next control.
		const next = document.createElement( 'button' );

		document.body.append( next );
		next.focus();
		release();
		await jest.advanceTimersByTimeAsync( 0 );
		await jest.advanceTimersByTimeAsync( 20 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );
		// Neither the first save nor the queued one takes focus back.
		expect( input.focus ).not.toHaveBeenCalled();
		expect( document.activeElement ).toBe( next );
	} );

	it( 'sends the waiting count at once when the page is left, even while a save is on its way', async () => {
		const release = holdNextSave();

		step( 1 );
		await jest.advanceTimersByTimeAsync( 500 );
		step( 2 );
		window.dispatchEvent( new Event( 'pagehide' ) );
		await jest.advanceTimersByTimeAsync( 0 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );

		release();
		await jest.advanceTimersByTimeAsync( 1000 );

		expect( sentGuests() ).toEqual( [ 1, 2 ] );

		// Both saves name the same page, and the newer one has the higher order,
		// so the server can ignore the older one if it arrives last (#2641).
		const [ first, second ] = rsvpPosts().map( ( [ , options ] ) =>
			JSON.parse( options.body ),
		);

		expect( typeof first.save_page ).toBe( 'string' );
		expect( first.save_page ).not.toBe( '' );
		expect( second.save_page ).toBe( first.save_page );
		expect( second.save_order ).toBeGreaterThan( first.save_order );
	} );

	it( 'fetches the nonce when the field gets focus', async () => {
		actions.prepareGuestCount();
		await jest.advanceTimersByTimeAsync( 0 );

		expect( global.fetch ).toHaveBeenCalledWith(
			'https://example.test/wp-json/gatherpress/v1/nonce',
			expect.anything(),
		);
		expect( rsvpPosts() ).toHaveLength( 0 );
	} );
} );

describe( 'rsvp state for one occurrence of a repeating event', () => {
	const context = { postId: 55, recurrenceId: '20990112T190000' };
	const key = '55:20990112T190000';
	let state;
	let actions;
	let callbacks;

	beforeEach( () => {
		( { state, actions, callbacks } = store( 'gatherpress' ) );
		state.posts = {};
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';
		getNonce.clearCache();
		getContext.mockReturnValue( context );

		global.fetch = jest.fn( ( url ) =>
			Promise.resolve( {
				status: 200,
				json: () =>
					Promise.resolve(
						url.endsWith( '/nonce' )
							? { nonce: 'test-nonce' }
							: { success: true, status: 'attending', guests: 0, anonymous: 1 },
					),
			} ),
		);
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'reads and saves anonymity under the occurrence', async () => {
		const checkbox = document.createElement( 'input' );

		checkbox.type = 'checkbox';
		checkbox.checked = true;
		getElement.mockReturnValue( { ref: checkbox } );

		// Only an existing RSVP's anonymity is saved.
		state.posts[ key ] = { currentUser: { status: 'attending', guests: 0, anonymous: 0 } };

		actions.updateAnonymous();

		expect( state.posts[ key ].currentUser.anonymous ).toBe( 1 );

		await waitFor( () => expect( global.fetch ).toHaveBeenCalledTimes( 2 ) );

		const body = JSON.parse( global.fetch.mock.calls.at( -1 )[ 1 ].body );

		expect( body.recurrence_id ).toBe( '20990112T190000' );
		expect( state.posts[ 55 ] ).toBeUndefined();
	} );

	it( 'renders the block from the occurrence\'s state', () => {
		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp" data-user-details='{"status":"attending","guests":2,"anonymous":0}'>
				<div data-rsvp-status="no_status"></div>
				<div data-rsvp-status="attending" class="gatherpress--is-hidden"></div>
			</div>
		`;

		const block = document.querySelector( '.wp-block-gatherpress-rsvp' );

		getElement.mockReturnValue( { ref: block } );
		callbacks.renderRsvpBlock();

		expect( state.posts[ key ].currentUser ).toEqual( { status: 'attending', guests: 2, anonymous: 0 } );
		expect( block.querySelector( '[data-rsvp-status="attending"]' ).classList ).not.toContain( 'gatherpress--is-hidden' );
	} );

	it( 'shows the occurrence\'s guest count', () => {
		const display = document.createElement( 'span' );

		display.dataset.guestSingular = '+%d guest';
		display.dataset.guestPlural = '+%d guests';
		getElement.mockReturnValue( { ref: display } );
		state.posts[ key ] = { currentUser: { guests: 3 } };

		callbacks.updateGuestCountDisplay();

		expect( display.textContent ).toBe( '+3 guests' );
	} );
} );

describe( 'rsvp state on a page that lacks some of it', () => {
	let state;
	let actions;
	let callbacks;
	let answer;

	beforeEach( () => {
		( { state, actions, callbacks } = store( 'gatherpress' ) );
		state.posts = {};
		state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1';
		actions.closeModal = jest.fn();
		actions.openModal = jest.fn();
		getNonce.clearCache();
		getContext.mockReturnValue( { postId: 88 } );
		answer = { success: true, status: 'attending', guests: 0, anonymous: 0 };
		global.fetch = jest.fn( ( url ) =>
			Promise.resolve( {
				status: 200,
				json: () => Promise.resolve( url.endsWith( '/nonce' ) ? { nonce: 'test-nonce' } : answer ),
			} ),
		);
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	/**
	 * Renders a block with the given statuses.
	 *
	 * @param {string[]} statuses    The statuses the block has blocks for.
	 * @param {string}   userDetails The person's RSVP, as JSON.
	 *
	 * @return {string[]} The statuses in order, the shown ones with a star.
	 */
	const renderBlock = ( statuses, userDetails = '' ) => {
		document.body.innerHTML = `<div class="wp-block-gatherpress-rsvp">${ statuses
			.map( ( status ) => `<div data-rsvp-status="${ status }"><button></button></div>` )
			.join( '' ) }</div>`;

		const block = document.querySelector( '.wp-block-gatherpress-rsvp' );

		block.dataset.userDetails = userDetails;
		getElement.mockReturnValue( { ref: block } );
		callbacks.renderRsvpBlock();

		return Array.from(
			block.children,
			( { dataset, classList } ) => dataset.rsvpStatus + ( classList.contains( 'gatherpress--is-hidden' ) ? '' : '*' ),
		);
	};

	it( 'treats a person without details as not having answered', () => {
		expect( renderBlock( [ 'no_status', 'attending' ], '{}' ) ).toEqual( [ 'no_status*', 'attending' ] );
		expect( state.posts[ 88 ].currentUser ).toEqual( { status: 'no_status', guests: 0, anonymous: 0 } );
	} );

	it( 'shows the RSVP button when the block has nothing for the status', () => {
		const details = '{"status":"attending"}';

		expect( renderBlock( [ 'past', 'no_status' ], details ) ).toEqual( [ 'no_status*', 'past' ] );
		expect( renderBlock( [ 'no_status', 'past' ], details ) ).toEqual( [ 'no_status*', 'past' ] );
		expect( renderBlock( [ 'past' ], details ) ).toEqual( [ 'past' ] );
	} );

	it( 'names one guest, and hides the count without any', () => {
		const display = document.createElement( 'span' );

		display.dataset.guestSingular = '+%d guest';
		display.dataset.guestPlural = '+%d guests';
		getElement.mockReturnValue( { ref: display } );

		callbacks.updateGuestCountDisplay();
		expect( display.textContent ).toBe( '' );
		expect( display.classList ).toContain( 'gatherpress--is-hidden' );

		state.posts[ 88 ].currentUser.guests = 1;
		callbacks.updateGuestCountDisplay();
		expect( display.textContent ).toBe( '+1 guest' );
		expect( display.classList ).not.toContain( 'gatherpress--is-hidden' );
	} );

	it( 'attends with a button that names no status, and leaves with it once attending', async () => {
		renderBlock( [ 'no_status' ] );
		getElement.mockReturnValue( { ref: document.querySelector( 'button' ) } );

		const sentStatus = async () => {
			await waitFor( () => expect( global.fetch.mock.lastCall[ 1 ]?.body ).toBeDefined() );

			const { status } = JSON.parse( global.fetch.mock.lastCall[ 1 ].body );

			await waitFor( () => expect( actions.closeModal ).toHaveBeenCalled() );
			actions.closeModal.mockClear();
			global.fetch.mockClear();

			return status;
		};

		actions.updateRsvp( { preventDefault: jest.fn() } );
		expect( await sentStatus() ).toBe( 'attending' );

		// Without an event, the RSVP is sent again as it is.
		actions.updateRsvp();
		expect( await sentStatus() ).toBe( 'attending' );

		// An answer without a status leaves the one there was.
		answer = { success: true, guests: 0, anonymous: 0 };
		actions.updateRsvp( { preventDefault: jest.fn() } );
		expect( await sentStatus() ).toBe( 'not_attending' );
	} );

	it( 'saves nothing outside an event', () => {
		const checkbox = document.createElement( 'input' );

		getContext.mockReturnValue( {} );
		getElement.mockReturnValue( { ref: checkbox } );
		state.posts[ 0 ] = { currentUser: { status: 'no_status', guests: 0, anonymous: 1 } };

		actions.updateAnonymous();
		expect( state.posts[ 0 ].currentUser.anonymous ).toBe( 0 );

		checkbox.value = '2';
		actions.updateGuestCount();
		actions.saveGuestCount();
		expect( state.posts[ 0 ].currentUser.guests ).toBe( 2 );

		actions.updateRsvp( { preventDefault: jest.fn() } );
		expect( global.fetch.mock.calls.filter( ( [ , request ] ) => request?.body ) ).toHaveLength( 0 );
	} );
} );

describe( 'rsvp confirmation after a magic link', () => {
	afterEach( () => {
		window.history.replaceState( null, '', '/' );
		document.body.innerHTML = '';
	} );

	it( 'moves focus to the confirmation and takes only its query argument off the URL', async () => {
		window.history.replaceState(
			null,
			'',
			'/event/qa/?gatherpress_rsvp_confirmed=123&other=1#rsvp',
		);
		document.body.innerHTML =
			'<p class="gatherpress-rsvp__confirmation" tabindex="-1">Your RSVP is confirmed. You are attending.</p>';

		const confirmation = document.querySelector( 'p' );

		getElement.mockReturnValue( { ref: confirmation } );
		store( 'gatherpress' ).callbacks.focusRsvpConfirmation();

		// Focus waits a frame, so moving the status container first does not drop it.
		expect( document.activeElement ).not.toBe( confirmation );

		await new Promise( ( resolve ) => window.requestAnimationFrame( resolve ) );

		expect( document.activeElement ).toBe( confirmation );
		expect( window.location.pathname ).toBe( '/event/qa/' );
		expect( window.location.search ).toBe( '?other=1' );
		expect( window.location.hash ).toBe( '#rsvp' );
	} );

	it( 'focuses the first confirmation when the event has two RSVP blocks', async () => {
		document.body.innerHTML = `
			<p class="gatherpress-rsvp__confirmation" tabindex="-1">First</p>
			<p class="gatherpress-rsvp__confirmation" tabindex="-1">Second</p>
		`;

		const [ first, second ] = document.querySelectorAll( 'p' );
		const { callbacks } = store( 'gatherpress' );

		getElement.mockReturnValue( { ref: first } );
		callbacks.focusRsvpConfirmation();
		getElement.mockReturnValue( { ref: second } );
		callbacks.focusRsvpConfirmation();

		await new Promise( ( resolve ) => window.requestAnimationFrame( resolve ) );

		expect( document.activeElement ).toBe( first );
	} );

	it( 'does not show the confirmation again when the person changes the RSVP back', () => {
		const { state, callbacks } = store( 'gatherpress' );

		state.posts = {};
		getContext.mockReturnValue( { postId: 77 } );
		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp" data-user-details='{"status":"attending","guests":0,"anonymous":0}'>
				<div data-rsvp-status="attending"><p class="gatherpress-rsvp__confirmation">Confirmed</p>Attending</div>
				<div data-rsvp-status="not_attending" class="gatherpress--is-hidden">Not attending</div>
			</div>
		`;

		const block = document.querySelector( '.wp-block-gatherpress-rsvp' );
		const attending = block.querySelector( '[data-rsvp-status="attending"]' );

		getElement.mockReturnValue( { ref: block } );
		callbacks.renderRsvpBlock();

		expect( attending.textContent ).toBe( 'ConfirmedAttending' );

		for ( const status of [ 'not_attending', 'attending' ] ) {
			state.posts[ 77 ].currentUser.status = status;
			callbacks.renderRsvpBlock();
		}

		expect( attending.classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( attending.textContent ).toBe( 'Attending' );
	} );
} );

describe( 'rsvp starting data', () => {
	const { state, actions, callbacks } = store( 'gatherpress' );
	const block = () => document.querySelector( '.wp-block-gatherpress-rsvp' );
	const shown = () =>
		document.querySelector( '[data-rsvp-status]:not(.gatherpress--is-hidden)' ).dataset.rsvpStatus;

	beforeEach( () => {
		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp" data-user-details='{"status":"no_status"}'>
				<div data-rsvp-status="no_status"></div>
				<div data-rsvp-status="attending" class="gatherpress--is-hidden"></div>
			</div>
		`;
		state.posts = {};
		getContext.mockReturnValue( { postId: 77 } );
		getElement.mockReturnValue( { ref: block() } );
		global.fetch = jest.fn( async () => ( {
			status: 200,
			json: async () => ( { nonce: 'nonce', success: true, status: 'attending', guests: 1, anonymous: 0 } ),
		} ) );
	} );

	afterEach( () => {
		delete global.fetch;
	} );

	it( 'starts from the status the page came with', () => {
		block().dataset.userDetails = '{"status":"attending","guests":2}';
		callbacks.renderRsvpBlock();

		expect( shown() ).toBe( 'attending' );
		expect( state.posts[ 77 ].currentUser.guests ).toBe( 2 );
		expect( block().dataset.userDetails ).toBeUndefined();
	} );

	it( 'keeps an RSVP saved before the block started', async () => {
		await sendRsvpApiRequest( 77, { status: 'attending', guests: 1, anonymous: 0 }, state );
		callbacks.renderRsvpBlock();

		expect( shown() ).toBe( 'attending' );
		expect( state.posts[ 77 ].currentUser.guests ).toBe( 1 );
	} );

	it.each( [
		[ 'attends', 'updateRsvp', { guests: 2, anonymous: 1 } ],
		[ 'changes the guest count', 'updateGuestCount', { guests: 3, anonymous: 1 } ],
		[ 'stops being anonymous', 'updateAnonymous', { guests: 2, anonymous: 0 } ],
	] )( 'keeps the rest of the RSVP when someone %s before the block started', ( reason, action, expected ) => {
		const field = document.createElement( 'input' );

		field.dataset.setStatus = 'attending';
		field.value = '3';
		block().append( field );
		block().dataset.userDetails = '{"status":"waiting_list","guests":2,"anonymous":1}';
		getElement.mockReturnValue( { ref: field } );

		actions[ action ]( { preventDefault: jest.fn() } );
		// A guest count is saved after a delay, or as the field loses focus.
		actions.saveGuestCount();

		return waitFor( () => {
			const [ , request ] = global.fetch.mock.calls.find( ( [ url ] ) => url.endsWith( '/rsvp' ) );

			// A place in line is kept by asking to attend.
			expect( JSON.parse( request.body ) ).toMatchObject( { ...expected, status: 'attending' } );
		} );
	} );

	it( 'shows the RSVP the page came with when someone changes it before the block started', () => {
		const field = document.createElement( 'input' );

		field.type = 'checkbox';
		block().append( field );
		block().dataset.userDetails = '{"status":"attending","guests":2,"anonymous":1}';
		getElement.mockReturnValue( { ref: field } );
		actions.updateAnonymous();

		getElement.mockReturnValue( { ref: block() } );
		callbacks.renderRsvpBlock();

		expect( shown() ).toBe( 'attending' );
		expect( state.posts[ 77 ].currentUser ).toEqual( { status: 'attending', guests: 2, anonymous: 0 } );
	} );

	it( 'starts from the defaults outside an RSVP block', () => {
		getElement.mockReturnValue( { ref: document.createElement( 'input' ) } );
		actions.updateAnonymous();

		expect( state.posts[ 77 ].currentUser ).toEqual( { status: 'no_status', guests: 0, anonymous: 0 } );
	} );
} );
