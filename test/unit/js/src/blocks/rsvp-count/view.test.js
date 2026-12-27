/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Mock the Interactivity API with a namespace-merging store, mirroring the real runtime.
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
import '@src/blocks/rsvp-count/view';

/**
 * A count element, as render.php prints it.
 *
 * @param {Object} dataset Its data attributes.
 *
 * @return {HTMLElement} The element.
 */
function countElement( dataset = {} ) {
	const element = document.createElement( 'div' );
	const text = document.createElement( 'span' );

	text.className = 'gatherpress-rsvp-count__text';
	element.appendChild( text );
	Object.assign( element.dataset, dataset );

	return element;
}

describe( 'RSVP count view', () => {
	let state;
	let callbacks;

	beforeEach( () => {
		( { state, callbacks } = store( 'gatherpress' ) );
		state.posts = {};
	} );

	it( 'keeps the counts of an RSVP saved before the block started', () => {
		const eventResponses = { attending: 4, waitingList: 0, notAttending: 0 };

		state.posts = { 7: { eventResponses, isSaved: true } };
		getElement.mockReturnValue( { ref: countElement( { counts: JSON.stringify( { attending: 3 } ) } ) } );
		getContext.mockReturnValue( { postId: 7 } );
		callbacks.initRsvpCount();

		expect( state.posts[ 7 ].eventResponses ).toEqual( eventResponses );
	} );

	it( 'keeps each occurrence of a repeating event under its own key', () => {
		const element = countElement( { counts: JSON.stringify( { attending: 3, waiting_list: 1 } ) } );

		getElement.mockReturnValue( { ref: element } );
		getContext.mockReturnValue( { postId: 7, recurrenceId: '20990112T190000' } );
		callbacks.initRsvpCount();

		expect( state.posts[ '7:20990112T190000' ].eventResponses ).toEqual( {
			attending: 3,
			waitingList: 1,
			notAttending: 0,
		} );
		expect( state.posts[ 7 ] ).toBeUndefined();
		expect( element.dataset.counts ).toBeUndefined();

		element.dataset.status = 'waitingList';
		callbacks.updateRsvpCount();
		expect( element.querySelector( 'span' ).textContent ).toBe( '1 attendee' );

		element.dataset.status = 'attending';
		element.dataset.pluralLabel = '%d people';
		callbacks.updateRsvpCount();
		expect( element.querySelector( 'span' ).textContent ).toBe( '3 people' );
	} );

	it( 'starts from empty counts and the default labels', () => {
		const element = countElement();

		getElement.mockReturnValue( { ref: element } );
		getContext.mockReturnValue( { postId: 8 } );
		callbacks.initRsvpCount();
		callbacks.updateRsvpCount();

		expect( element.querySelector( 'span' ).textContent ).toBe( '0 attendees' );

		state.posts[ 8 ].eventResponses = { attending: 1 };
		element.dataset.singularLabel = '%d person';
		element.removeChild( element.querySelector( 'span' ) );

		expect( () => callbacks.updateRsvpCount() ).not.toThrow();
	} );

	it( 'reads missing counts as zero', () => {
		getElement.mockReturnValue( { ref: countElement( { counts: JSON.stringify( { not_attending: 2 } ) } ) } );
		getContext.mockReturnValue( { postId: 11 } );
		callbacks.initRsvpCount();

		expect( state.posts[ 11 ].eventResponses ).toEqual( {
			attending: 0,
			waitingList: 0,
			notAttending: 2,
		} );
	} );

	it( 'does nothing without an event, an element, or counts', () => {
		getElement.mockReturnValue( { ref: null } );
		getContext.mockReturnValue( { postId: 9 } );
		callbacks.initRsvpCount();
		callbacks.updateRsvpCount();

		getElement.mockReturnValue( { ref: countElement() } );
		getContext.mockReturnValue( {} );
		callbacks.initRsvpCount();
		callbacks.updateRsvpCount();

		getContext.mockReturnValue( { postId: 10 } );
		callbacks.updateRsvpCount();

		expect( state.posts ).toEqual( {} );
	} );
} );
