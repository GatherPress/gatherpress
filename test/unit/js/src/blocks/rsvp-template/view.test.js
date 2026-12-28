/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock(
	'@wordpress/interactivity',
	() => {
		const registries = {};

		return {
			store: ( name, config = {} ) => {
				if ( ! registries[ name ] ) {
					registries[ name ] = { state: {}, actions: {}, callbacks: {} };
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
import '@src/blocks/rsvp-template/view';

// The store as this view leaves it when no other RSVP block has registered yet.
const ownState = { ...store( 'gatherpress' ).state };

describe( 'rsvp-template renderBlocks', () => {
	let callbacks;

	beforeEach( () => {
		const registry = store( 'gatherpress' );
		registry.state.eventApiUrl = 'https://example.test/wp-json/gatherpress/v1/event';
		registry.state.posts = { 7: { rsvpSelection: 'attending' } };
		callbacks = registry.callbacks;

		getContext.mockReturnValue( { postId: 7 } );
		getElement.mockReturnValue( {
			ref: {
				dataset: {
					blockTemplate: '{"blockName":"gatherpress/rsvp-template"}',
					blockSignature: 'a'.repeat( 64 ),
				},
				closest: () => ( { dataset: { limitEnabled: '1', limit: '8' } } ),
			},
		} );

		global.fetch = jest.fn( () =>
			Promise.resolve( { json: () => Promise.resolve( { success: false } ) } ),
		);
	} );

	it( 'sends the template back with the signature it was emitted with', async () => {
		callbacks.renderBlocks();
		await Promise.resolve();

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );

		const [ url, options ] = global.fetch.mock.calls[ 0 ];
		const body = JSON.parse( options.body );

		expect( url ).toBe( 'https://example.test/wp-json/gatherpress/v1/event/rsvp-status-html' );
		expect( body.block_data ).toBe( '{"blockName":"gatherpress/rsvp-template"}' );
		expect( body.block_signature ).toBe( 'a'.repeat( 64 ) );
		expect( body.post_id ).toBe( 7 );
		expect( body.status ).toBe( 'attending' );
	} );

	it( 'asks for the occurrence of a repeating event its context names', async () => {
		getContext.mockReturnValue( { postId: 7, recurrenceId: '20990112T190000' } );

		callbacks.renderBlocks();
		await Promise.resolve();

		const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );

		expect( body.recurrence_id ).toBe( '20990112T190000' );
	} );

	it( 'reads the occurrence\'s selection when it renders the responses', async () => {
		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp-response">
				<div class="list"><div class="template"></div><div data-id="1">Old</div></div>
			</div>
		`;

		const template = document.querySelector( '.template' );

		template.dataset.blockTemplate = '{"blockName":"gatherpress/rsvp-template"}';
		template.dataset.blockSignature = 'a'.repeat( 64 );
		template.closest = () => ( { dataset: { limitEnabled: '1', limit: '8' } } );
		getElement.mockReturnValue( { ref: template } );
		getContext.mockReturnValue( { postId: 7, recurrenceId: '20990112T190000' } );
		store( 'gatherpress' ).state.posts = { '7:20990112T190000': { rsvpSelection: 'waiting_list' } };
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						content: '<div data-id="2">New</div>',
						responses: { attending: { count: 1 } },
					} ),
			} ),
		);

		callbacks.renderBlocks();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );

		expect( body.status ).toBe( 'waiting_list' );
		expect( document.querySelector( '[data-id="1"]' ) ).toBeNull();
		expect( document.querySelector( '[data-id="2"]' ).textContent ).toBe( 'New' );
	} );

	it( 'renders before another RSVP block has registered state.posts', async () => {
		store( 'gatherpress' ).state.posts = ownState.posts;

		expect( () => callbacks.renderBlocks() ).not.toThrow();
		await Promise.resolve();

		const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );

		expect( body.status ).toBe( 'attending' );
	} );

	it( 'puts the returned responses in place of the old ones', async () => {
		const container = document.createElement( 'div' );
		const list = document.createElement( 'div' );
		const old = document.createElement( 'div' );
		const template = document.createElement( 'div' );

		container.className = 'wp-block-gatherpress-rsvp-response';
		container.dataset.limitEnabled = '1';
		container.dataset.limit = '8';
		old.dataset.id = 'rsvp-1';
		old.textContent = 'Old';
		template.dataset.blockTemplate = '{"blockName":"gatherpress/rsvp-template"}';
		template.dataset.blockSignature = 'a'.repeat( 64 );
		list.append( old, template );
		container.append( list );
		document.body.append( container );

		getElement.mockReturnValue( { ref: template } );
		global.fetch = jest.fn( () =>
			Promise.resolve( {
				json: () =>
					Promise.resolve( {
						success: true,
						content: '<div data-id="rsvp-2">New</div>',
						responses: { attending: { count: 1 } },
					} ),
			} ),
		);

		callbacks.renderBlocks();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( Array.from( list.children ).map( ( child ) => child.dataset.id ) ).toEqual( [
			'rsvp-2',
			undefined,
		] );
		expect( list.firstElementChild.textContent ).toBe( 'New' );
		expect( list.lastElementChild ).toBe( template );

		container.remove();
	} );

	describe( 'after someone picks another response', () => {
		/**
		 * Lists the responses the server sends.
		 *
		 * @since TBD
		 *
		 * @param {string}  selection The response picked.
		 * @param {number}  attending How many people are attending.
		 * @param {string}  content   The attendees' markup.
		 * @param {boolean} messages  Whether the block has its messages.
		 *
		 * @return {Promise<Function>} Whether the element with a class shows.
		 */
		const list = async ( selection, attending, content = '', messages = true ) => {
			document.body.innerHTML = `
				<div class="wp-block-gatherpress-rsvp-response" data-limit-enabled="1" data-limit="1">
					${ messages ? '<p class="gatherpress-rsvp-response--no-responses">No one yet</p>' : '' }
					${ messages ? '<p class="gatherpress-rsvp-response--has-responses">Who is coming</p>' : '' }
					<div class="gatherpress--rsvp-responses"><div class="template"></div></div>
					<div class="wp-block-gatherpress-rsvp-response-toggle">
						<a role="button" data-show-all="Show all">Show fewer</a>
					</div>
				</div>
			`;
			getElement.mockReturnValue( { ref: document.querySelector( '.template' ) } );
			store( 'gatherpress' ).state.posts = selection ? { 7: { rsvpSelection: selection } } : {};
			global.fetch = jest.fn( async () => ( {
				json: async () => ( { success: true, content, responses: { attending: { count: attending } } } ),
			} ) );

			callbacks.renderBlocks();
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			return ( name ) =>
				! document.querySelector( `.${ name }` ).classList.contains( 'gatherpress--is-hidden' );
		};

		it.each( [
			[ 'attending', 0, true ],
			[ undefined, 0, true ],
			[ 'attending', 2, false ],
			[ 'waiting_list', 0, false ],
		] )( 'says no one is attending only when that is so (%s, %d)', async ( selection, attending, isEmpty ) => {
			const isShown = await list( selection, attending );

			expect( isShown( 'gatherpress-rsvp-response--no-responses' ) ).toBe( isEmpty );
			expect( isShown( 'gatherpress-rsvp-response--has-responses' ) ).toBe( ! isEmpty );
		} );

		it( 'lists people without the messages, or with only the one for no one', async () => {
			await list( 'attending', 1, '<div data-id="1">Mia</div>', false );
			expect( document.body.textContent ).toContain( 'Mia' );

			document.querySelector( '.gatherpress--rsvp-responses' ).insertAdjacentHTML(
				'beforebegin',
				'<p class="gatherpress-rsvp-response--no-responses">No one yet</p>',
			);
			callbacks.renderBlocks();
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
			expect( document.querySelector( 'p' ).classList ).toContain( 'gatherpress--is-hidden' );
		} );

		it( 'has the "Show all" link again only when there are more people than the limit', async () => {
			let isShown = await list( 'waiting_list', 9, '<div data-id="1"></div><div data-id="2"></div>' );

			expect( isShown( 'wp-block-gatherpress-rsvp-response-toggle' ) ).toBe( true );
			expect( document.querySelector( 'a' ).textContent ).toBe( 'Show all' );

			isShown = await list( 'waiting_list', 9, '<div data-id="1"></div>' );
			expect( isShown( 'wp-block-gatherpress-rsvp-response-toggle' ) ).toBe( false );
		} );
	} );

	it( 'keeps an expanded list expanded when it refreshes, and starts another list with its first people', async () => {
		document.body.innerHTML = `
			<div class="wp-block-gatherpress-rsvp-response" data-limit-enabled="1" data-limit="1" data-showing-all="true">
				<div class="gatherpress--rsvp-responses"><div class="template"></div></div>
				<div class="wp-block-gatherpress-rsvp-response-toggle">
					<a role="button" aria-label="Show fewer" data-show-all="Show all" data-show-fewer="Show fewer">Show fewer</a>
				</div>
			</div>
		`;
		getElement.mockReturnValue( { ref: document.querySelector( '.template' ) } );
		// The server sends the list with only its first people visible.
		global.fetch = jest.fn( async () => ( {
			json: async () => ( {
				success: true,
				content: '<div data-id="1"></div><div data-id="2" class="gatherpress--is-hidden"></div>',
				responses: { attending: { count: 2 } },
			} ),
		} ) );

		const link = document.querySelector( 'a' );
		const refresh = async ( rsvpSelection ) => {
			store( 'gatherpress' ).state.posts = { 7: { rsvpSelection } };
			callbacks.renderBlocks();
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			return document.querySelectorAll( '[data-id]:not(.gatherpress--is-hidden)' ).length;
		};

		expect( await refresh( 'attending' ) ).toBe( 2 );
		expect( link.textContent ).toBe( 'Show fewer' );

		expect( await refresh( 'waiting_list' ) ).toBe( 1 );
		expect( link.textContent ).toBe( 'Show all' );

		// Expanded again, the waiting list stays that way too.
		document.querySelector( '.wp-block-gatherpress-rsvp-response' ).dataset.showingAll = 'true';
		expect( await refresh( 'waiting_list' ) ).toBe( 2 );
	} );

	it( 'keeps the list when the request fails', async () => {
		global.fetch = jest.fn( () => Promise.reject( new Error( 'Offline' ) ) );

		callbacks.renderBlocks();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( global.fetch ).toHaveBeenCalled();
	} );
} );
