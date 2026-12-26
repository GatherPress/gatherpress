/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { VenuePostsCombobox } from '@src/components/VenuePostsCombobox';

jest.mock( '@wordpress/components', () => ( {
	ComboboxControl: ( { label, value, options, onChange, onFilterValueChange } ) => (
		<>
			<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( Number( event.target.value ) ) }>
				{ [ { value: 'loading', label: '' }, ...options ].map( ( option ) => (
					<option key={ option.value } value={ option.value }>{ option.label }</option>
				) ) }
			</select>
			<button onClick={ () => onFilterValueChange( 'Hall' ) }>Search</button>
		</>
	),
} ) );
jest.mock( '@src/helpers/editor', () => ( { usePostTypeLabel: () => 'Location' } ) );
jest.mock( '@src/helpers/venue', () => ( {
	getVenuePostType: () => 'gatherpress_venue',
	useVenueOptions: () => ( { venueOptions: [ { value: 7, label: 'Hall' } ] } ),
} ) );

describe( 'VenuePostsCombobox', () => {
	const setAttributes = jest.fn();
	const setSearch = jest.fn();
	const renderCombobox = ( attributes ) =>
		render( <VenuePostsCombobox search="" setSearch={ setSearch } attributes={ attributes } setAttributes={ setAttributes } /> );

	beforeEach( () => jest.clearAllMocks() );

	it( "saves the picked venue in the block's attributes", () => {
		renderCombobox( { align: 'wide' } );
		const picker = screen.getByLabelText( 'Choose a Location' );

		expect( picker.value ).toBe( 'loading' );

		fireEvent.change( picker, { target: { value: '7' } } );
		expect( setAttributes ).toHaveBeenCalledWith( { align: 'wide', selectedPostId: 7, selectedPostType: 'gatherpress_venue' } );
	} );

	it( 'shows the picked venue, and searches once typing pauses', () => {
		jest.useFakeTimers();
		renderCombobox( { selectedPostId: 7 } );
		expect( screen.getByLabelText( 'Choose a Location' ).value ).toBe( '7' );

		fireEvent.click( screen.getByText( 'Search' ) );
		expect( setSearch ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 300 );
		expect( setSearch ).toHaveBeenCalledWith( 'Hall' );
		jest.useRealTimers();
	} );
} );
