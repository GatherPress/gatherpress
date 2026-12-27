/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import VenueCombobox from '@src/components/VenueCombobox';
import { useVenueOptions } from '@src/helpers/venue';

jest.mock( '@src/helpers/venue', () => ( {
	getVenueTaxonomy: ( postType ) => `_${ postType }`,
	useVenueOptions: jest.fn( () => ( { venueOptions: [ { value: 8, label: 'Park', slug: '_park' } ] } ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	ComboboxControl: ( { label, help, value, onChange } ) => (
		<>
			<output data-testid="control">{ [ label, help, value ].join( '|' ) }</output>
			<button type="button" onClick={ () => onChange( 8 ) }>Park</button>
			<button type="button" onClick={ () => onChange( null ) }>Clear</button>
		</>
	),
} ) );

describe( 'VenueCombobox component', () => {
	it( "gives the picked venue's term ID and slug, and neither once it's cleared", () => {
		const onChange = jest.fn();

		render(
			<VenueCombobox
				label="Venue"
				help="Help"
				venueId={ 7 }
				venuePostType="my_place"
				search="Pa"
				setSearch={ jest.fn() }
				onChange={ onChange }
			/>,
		);

		expect( screen.getByTestId( 'control' ) ).toHaveTextContent( 'Venue|Help|7' );
		expect( useVenueOptions ).toHaveBeenCalledWith( 'Pa', 7, '_my_place', 'my_place' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Park' } ) );
		expect( onChange ).toHaveBeenLastCalledWith( 8, '_park' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( onChange ).toHaveBeenLastCalledWith( null, undefined );
	} );
} );
