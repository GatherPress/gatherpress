/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import RuleVenue from '@src/components/RepeatSchedule/RuleVenue';
import { usePostTypeSupports } from '@src/helpers/event';
import { useVenueTerm } from '@src/helpers/venue';

jest.mock( '@wordpress/data', () => ( { useSelect: ( callback ) => callback( () => ( {} ) ) } ) );
jest.mock( '@src/helpers/editor', () => ( { usePostTypeLabel: ( key, postType, fallback ) => fallback } ) );
jest.mock( '@src/helpers/event', () => ( {
	getEventPostType: () => 'my_event',
	usePostTypeSupports: jest.fn(),
} ) );
jest.mock( '@src/helpers/venue', () => ( {
	getVenuePostType: ( postType ) => ( 'my_event' === postType ? 'my_place' : 'gatherpress_venue' ),
	useVenueTerm: jest.fn(),
} ) );
jest.mock( '@src/components/VenueCombobox', () => ( { label, help, venueId, venuePostType, onChange } ) => (
	<>
		<output data-testid="venue">{ JSON.stringify( { label, help, venueId, venuePostType } ) }</output>
		<button type="button" onClick={ () => onChange( 8 ) }>Park</button>
		<button type="button" onClick={ () => onChange( null ) }>Clear</button>
	</>
) );

describe( 'RuleVenue component', () => {
	beforeEach( () => {
		usePostTypeSupports.mockReturnValue( true );
		useVenueTerm.mockReturnValue( undefined );
	} );

	it( "shows the chosen venue, of the event type's venue type", () => {
		useVenueTerm.mockReturnValue( { id: 7 } );
		render( <RuleVenue venue={ 7 } onChange={ jest.fn() } /> );

		expect( useVenueTerm ).toHaveBeenCalledWith( 7, 'my_place' );
		expect( JSON.parse( screen.getByTestId( 'venue' ).textContent ) ).toEqual( {
			label: 'Venue',
			help: "Leave it empty to follow the event's own.",
			venueId: 7,
			venuePostType: 'my_place',
		} );
	} );

	it( 'says when the chosen venue was deleted', () => {
		useVenueTerm.mockReturnValue( null );
		render( <RuleVenue venue={ 7 } onChange={ jest.fn() } /> );

		expect( screen.getByTestId( 'venue' ) ).toHaveTextContent( 'The one chosen before was deleted, so these dates have none.' );
		expect( JSON.parse( screen.getByTestId( 'venue' ).textContent ) ).not.toHaveProperty( 'venueId' );
	} );

	it( "gives the ID of the venue picked, and none for the event's", () => {
		const onChange = jest.fn();

		render( <RuleVenue venue={ 0 } onChange={ onChange } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Park' } ) );
		expect( onChange ).toHaveBeenLastCalledWith( 8 );
		fireEvent.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( onChange ).toHaveBeenLastCalledWith( 0 );
	} );

	it( 'shows nothing for an event type without venues', () => {
		usePostTypeSupports.mockReturnValue( false );

		const { container } = render( <RuleVenue venue={ 0 } onChange={ jest.fn() } /> );

		expect( usePostTypeSupports ).toHaveBeenCalledWith( 'gatherpress-venue', 'my_event' );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
