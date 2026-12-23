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
} );
