/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Mock the Interactivity API with a namespace-merging store so every
 * module contributing to the `gatherpress` namespace shares one registry,
 * mirroring the real runtime.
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
		};
	},
	{ virtual: true },
);

/**
 * WordPress dependencies
 */
import { store, getElement, getContext } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import '@src/blocks/rsvp-response/view';

/**
 * Regression coverage for #2102. When the RSVP response filter collapses to a
 * single selectable option the trigger is disabled, but the disabled state was
 * never exposed to assistive technology. The trigger keeps `role="button"` and
 * `aria-expanded`, so without `aria-disabled` a screen reader announces an
 * operable collapsed button that cannot be operated.
 */
describe( 'rsvp-response processRsvpDropdown trigger disabled state', () => {
	let state;
	let callbacks;

	beforeEach( () => {
		( { state, callbacks } = store( 'gatherpress' ) );

		// Reset shared registry state between tests.
		delete state.posts;
	} );

	/**
	 * Builds the RSVP response dropdown markup in select mode.
	 *
	 * @param {Object} counts Response counts keyed as the block emits them.
	 * @return {Object} The trigger element and the item anchors.
	 */
	function setupDom( counts ) {
		const countsJson = JSON.stringify( counts );

		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp-response" data-counts='${ countsJson }'>
				<div class="wp-block-gatherpress-dropdown" data-dropdown-mode="select">
					<a class="wp-block-gatherpress-dropdown__trigger" href="#" role="button" aria-expanded="false" tabindex="0">Attending (%d)</a>
					<div class="wp-block-gatherpress-dropdown__menu">
						<div class="wp-block-gatherpress-dropdown-item gatherpress--is-attending"><a href="#" data-status="attending">Attending (%d)</a></div>
						<div class="wp-block-gatherpress-dropdown-item gatherpress--is-waiting-list"><a href="#" data-status="waiting_list">Waiting List (%d)</a></div>
						<div class="wp-block-gatherpress-dropdown-item gatherpress--is-not-attending"><a href="#" data-status="not_attending">Not Attending (%d)</a></div>
					</div>
				</div>
			</div>
		`;

		return {
			trigger: document.querySelector(
				'.wp-block-gatherpress-dropdown__trigger',
			),
			items: Array.from(
				document.querySelectorAll(
					'.wp-block-gatherpress-dropdown-item a',
				),
			),
		};
	}

	/**
	 * Runs the callback once per dropdown item, as the runtime does.
	 *
	 * @param {HTMLElement[]} items The item anchors to process.
	 */
	function processItems( items ) {
		getContext.mockReturnValue( { postId: 123 } );

		items.forEach( ( item ) => {
			getElement.mockReturnValue( { ref: item } );
			callbacks.processRsvpDropdown();
		} );
	}

	it( 'marks the trigger aria-disabled when attending is the only option', () => {
		const { trigger, items } = setupDom( {
			attending: 2,
			waiting_list: 0,
			not_attending: 0,
		} );

		processItems( items );

		expect(
			trigger.classList.contains( 'gatherpress--is-disabled' ),
		).toBe( true );
		expect( trigger.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );

	it( 'leaves the trigger operable when another option has responses', () => {
		const { trigger, items } = setupDom( {
			attending: 2,
			waiting_list: 1,
			not_attending: 0,
		} );

		processItems( items );

		expect(
			trigger.classList.contains( 'gatherpress--is-disabled' ),
		).toBe( false );
		expect( trigger.hasAttribute( 'aria-disabled' ) ).toBe( false );
	} );
} );

describe( 'rsvp-response state for one occurrence of a repeating event', () => {
	const key = '55:20990112T190000';
	let state;
	let actions;

	beforeEach( () => {
		( { state, actions } = store( 'gatherpress' ) );
		state.posts = {};
		actions.linkHandler = jest.fn();
		getContext.mockReturnValue( { postId: 55, recurrenceId: '20990112T190000' } );
	} );

	it( 'keeps the selection under the occurrence', () => {
		const link = document.createElement( 'a' );

		link.dataset.status = 'waiting_list';
		getElement.mockReturnValue( { ref: link } );

		actions.processRsvpSelection( { preventDefault: jest.fn() } );

		expect( state.posts[ key ].rsvpSelection ).toBe( 'waiting_list' );
		expect( state.posts[ 55 ] ).toBeUndefined();
	} );
} );

describe( 'The "Show all" link of a limited attendee list', () => {
	const { actions, callbacks } = store( 'gatherpress' );

	/**
	 * Shows an attendee list, with the first two attendees visible.
	 *
	 * @since TBD
	 *
	 * @param {number} count   How many attendees it lists.
	 * @param {string} dataset The block's settings.
	 * @param {string} list    The list's class.
	 *
	 * @return {Object} The link, and which attendees are visible.
	 */
	const showList = (
		count,
		dataset = 'data-limit-enabled="1" data-limit="2"',
		list = 'gatherpress--rsvp-responses',
	) => {
		const attendees = Array.from( { length: count }, ( value, index ) =>
			`<div data-id="${ index }" class="${ 2 > index ? '' : 'gatherpress--is-hidden' }"></div>`,
		);

		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp-response" ${ dataset }>
				<div class="${ list }">${ attendees.join( '' ) }</div>
				<div class="wp-block-gatherpress-rsvp-response-toggle">
					<a href="#" role="button" data-show-all="Show all" data-show-fewer="Show fewer">Show all</a>
				</div>
			</div>
		`;

		const link = document.querySelector( 'a' );

		getElement.mockReturnValue( { ref: link.parentElement } );
		callbacks.showHideToggle();
		getElement.mockReturnValue( { ref: link } );

		return {
			link,
			isLinkShown: () => ! link.parentElement.classList.contains( 'gatherpress--is-hidden' ),
			visible: () => document.querySelectorAll( '[data-id]:not(.gatherpress--is-hidden)' ).length,
		};
	};

	const click = () => {
		const preventDefault = jest.fn();

		actions.toggleRsvpVisibility( { preventDefault } );
		expect( preventDefault ).toHaveBeenCalled();
	};

	it( 'shows only when there are more attendees than the limit', () => {
		expect( showList( 2 ).isLinkShown() ).toBe( false );
		expect( showList( 3 ).isLinkShown() ).toBe( true );
	} );

	it( 'uses a limit of 8 when the block has none', () => {
		expect( showList( 8, 'data-limit-enabled="1"' ).isLinkShown() ).toBe( false );
		expect( showList( 9, 'data-limit-enabled="1"' ).isLinkShown() ).toBe( true );
	} );

	it( 'shows every attendee, and then only the first again', () => {
		const { link, visible } = showList( 4 );

		click();
		expect( visible() ).toBe( 4 );
		expect( link.textContent ).toBe( 'Show fewer' );
		expect( link.getAttribute( 'aria-label' ) ).toBe( 'Show fewer' );

		click();
		expect( visible() ).toBe( 2 );
		expect( link.textContent ).toBe( 'Show all' );
		expect( link.getAttribute( 'aria-label' ) ).toBe( 'Show all' );
	} );

	it( 'still opens and folds up when both labels say the same', () => {
		const { link, visible } = showList( 4 );

		link.dataset.showFewer = link.dataset.showAll;

		click();
		expect( visible() ).toBe( 4 );
		click();
		expect( visible() ).toBe( 2 );
	} );

	it.each( [
		[ 'the list has no limit', 'data-limit-enabled="0"', undefined ],
		[ 'there is no list', undefined, 'other' ],
	] )( 'does nothing when %s', ( reason, dataset, list ) => {
		const { link, visible } = showList( 4, dataset, list );

		click();
		expect( visible() ).toBe( 2 );
		expect( link.textContent ).toBe( 'Show all' );
	} );

	it( 'opens with Space, like a button', () => {
		const { link } = showList( 4 );
		const clicked = jest.fn( ( event ) => event.preventDefault() );

		link.addEventListener( 'click', clicked );
		actions.activateOnSpace( { key: ' ', preventDefault: jest.fn() } );

		expect( clicked ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'The dropdown that filters the attendee list', () => {
	const { state, actions, callbacks } = store( 'gatherpress' );
	const LABELS = {
		attending: 'Attending (%d)',
		'waiting-list': 'Waiting List (%d)',
		'not-attending': 'Not Attending (%d)',
	};
	const trigger = () => document.querySelector( '.wp-block-gatherpress-dropdown__trigger' );
	const item = ( name ) => document.querySelector( `.gatherpress--is-${ name } a` );

	/**
	 * Runs the dropdown's callback for each of its items, as the runtime does.
	 *
	 * @since TBD
	 *
	 * @return {void}
	 */
	const refresh = () =>
		document.querySelectorAll( '[data-status]' ).forEach( ( ref ) => {
			getElement.mockReturnValue( { ref } );
			callbacks.processRsvpDropdown();
		} );

	/**
	 * Shows the dropdown as the page has it.
	 *
	 * @since TBD
	 *
	 * @param {Object|null} counts How many people gave each response.
	 * @param {Object}      labels The items' labels.
	 *
	 * @return {void}
	 */
	const show = ( counts, labels = LABELS ) => {
		const items = Object.entries( labels ).map(
			( [ name, label ] ) =>
				`<div class="wp-block-gatherpress-dropdown-item gatherpress--is-${ name }"><a data-status="${ name.replace( '-', '_' ) }">${ label }</a></div>`,
		);

		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp-response" ${ counts ? `data-counts='${ JSON.stringify( counts ) }'` : '' }>
				<div class="wp-block-gatherpress-dropdown">
					<a class="wp-block-gatherpress-dropdown__trigger"></a>${ items.join( '' ) }
				</div>
			</div>
		`;
		refresh();
	};

	beforeEach( () => {
		state.posts = {};
		actions.linkHandler = jest.fn();
		getContext.mockReturnValue( { postId: 7 } );
	} );

	it( 'keeps the counts of an RSVP saved before the list started', () => {
		state.posts = {
			7: { eventResponses: { attending: 4, waitingList: 0, notAttending: 0 }, rsvpSelection: 'attending', isSaved: true },
		};
		show( { attending: 3 } );

		expect( trigger().textContent ).toBe( 'Attending (4)' );
	} );

	it( 'has each response with its count, and hides those nobody gave', () => {
		show( { attending: 0, waiting_list: 2, not_attending: 0 } );

		expect( trigger().textContent ).toBe( 'Attending (0)' );
		expect( item( 'waiting-list' ).textContent ).toBe( 'Waiting List (2)' );
		expect( item( 'attending' ).parentElement.classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( item( 'waiting-list' ).parentElement.classList ).not.toContain( 'gatherpress--is-hidden' );
		expect( item( 'not-attending' ).parentElement.classList ).toContain( 'gatherpress--is-hidden' );
	} );

	it( 'shows the response picked, and follows the counts as people RSVP', () => {
		show( { attending: 1, waiting_list: 0, not_attending: 1 } );
		getElement.mockReturnValue( { ref: item( 'not-attending' ) } );
		actions.processRsvpSelection( {} );
		refresh();

		expect( actions.linkHandler ).toHaveBeenCalled();
		expect( trigger().textContent ).toBe( 'Not Attending (1)' );
		expect( item( 'not-attending' ).getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( item( 'attending' ).hasAttribute( 'aria-disabled' ) ).toBe( false );

		state.posts[ 7 ].eventResponses = { attending: 2, waitingList: 0, notAttending: 3 };
		refresh();
		expect( trigger().textContent ).toBe( 'Not Attending (3)' );
		expect( item( 'attending' ).textContent ).toBe( 'Attending (2)' );
	} );

	it( 'shows the attendees for someone without a response', () => {
		show( { attending: 1 } );
		state.posts[ 7 ].rsvpSelection = 'no_status';
		refresh();

		expect( trigger().textContent ).toBe( 'Attending (1)' );
	} );

	it( 'counts nobody without counts, and leaves an item without a label or known response alone', () => {
		show( null, { attending: '', other: 'Other (%d)' } );

		expect( item( 'attending' ).textContent ).toBe( '' );
		expect( item( 'other' ).textContent ).toBe( 'Other (0)' );
	} );

	it( 'changes no selection without a response or an event', () => {
		getElement.mockReturnValue( { ref: document.createElement( 'a' ) } );
		actions.processRsvpSelection( {} );

		const link = document.createElement( 'a' );

		link.dataset.status = 'attending';
		getElement.mockReturnValue( { ref: link } );
		getContext.mockReturnValue( undefined );
		actions.processRsvpSelection( {} );

		expect( state.posts ).toEqual( {} );
	} );

	it( "removes the open menu's listeners before it changes", () => {
		show( { attending: 1 } );
		Object.assign( trigger(), { cleanupFocusTrap: jest.fn(), cleanupCloseHandlers: jest.fn() } );
		refresh();

		expect( trigger().cleanupFocusTrap ).toHaveBeenCalled();
		expect( trigger().cleanupCloseHandlers ).toHaveBeenCalled();
	} );
} );
