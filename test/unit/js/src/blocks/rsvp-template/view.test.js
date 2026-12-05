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
import { buildResponses } from '@src/blocks/rsvp-template/view';

// The store as this view leaves it when no other RSVP block has registered yet.
const ownState = { ...store( 'gatherpress' ).state };

describe( 'rsvp-template buildResponses', () => {
	/**
	 * Serializes what `buildResponses()` returns.
	 *
	 * @since TBD
	 *
	 * @param {string} html The rendered RSVP responses.
	 *
	 * @return {string} The built responses as HTML.
	 */
	function built( html ) {
		const container = document.createElement( 'div' );
		container.append( buildResponses( html ) );

		return container.innerHTML;
	}

	it( 'keeps the markup of the responses', () => {
		const html =
			'<div class="response" data-id="rsvp-1"><a href="https://example.test/">Ada</a></div>' +
			'<div class="response" data-id="rsvp-2"><span>Grace</span></div>';

		expect( built( html ) ).toBe( html );
	} );

	it( 'leaves out scripts and event handler attributes', () => {
		expect(
			built(
				'<div data-id="rsvp-1" onclick="track()"><span onmouseover="track()">Ada</span></div><script>track()</script>',
			),
		).toBe( '<div data-id="rsvp-1"><span>Ada</span></div>' );
	} );
} );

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
} );
