/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PopularVenues from '@src/components/PopularVenues';
import { usePopularVenues } from '@src/helpers/venue';

jest.mock( '@src/helpers/editor', () => ( { usePostTypeLabel: () => 'Locations' } ) );
jest.mock( '@src/helpers/venue', () => ( {
	getVenueTitle: ( venue ) => venue.name,
	usePopularVenues: jest.fn(),
} ) );

describe( 'PopularVenues', () => {
	const onSelect = jest.fn();
	const renderVenues = () => render( <PopularVenues onSelect={ onSelect } currentId={ 7 } venuePostType="gatherpress_venue" /> );

	beforeEach( () => {
		onSelect.mockClear();
		usePopularVenues.mockReturnValue( [ { id: 7, name: 'Hall' }, { id: 8, name: 'Smith &amp; Sons' } ] );
	} );

	it( 'offers the popular venues, with the chosen one marked', () => {
		renderVenues();

		expect( screen.getByText( 'Popular Locations:', { exact: false } ) ).toBeTruthy();

		const chosen = screen.getByRole( 'button', { name: 'Hall (currently selected)' } );

		expect( chosen.disabled ).toBe( true );
		expect( chosen.getAttribute( 'aria-current' ) ).toBe( 'true' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Select Smith & Sons' } ) );
		expect( onSelect ).toHaveBeenCalledWith( 8 );
	} );

	it( 'shows nothing when no venue is popular', () => {
		usePopularVenues.mockReturnValue( [] );

		expect( renderVenues().container.innerHTML ).toBe( '' );
	} );
} );
