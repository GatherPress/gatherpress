/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import { VenueTermsCombobox } from '@src/components/VenueTermsCombobox';
import { editPost, ONLINE_TERM_ID, setEditor } from '../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/components', () => ( {
	ComboboxControl: ( { value, onChange, onFilterValueChange } ) => (
		<>
			<button data-testid="combobox" data-value={ value } onClick={ () => onChange( 8 ) } />
			<button data-testid="clear" onClick={ () => onChange( null ) } />
			<button data-testid="search" onClick={ () => onFilterValueChange( 'Hall' ) } />
		</>
	),
} ) );

describe( 'VenueTermsCombobox', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		setEditor();
	} );

	it( "shows an occurrence's venue, from its event's venue taxonomy", () => {
		render( <VenueTermsCombobox search="" setSearch={ jest.fn() } /> );

		expect( screen.getByTestId( 'combobox' ) ).toHaveAttribute( 'data-value', '7' );
	} );

	it( 'saves the picked venue to the occurrence, keeping its online term', () => {
		setEditor( { venueTerms: [ 7, ONLINE_TERM_ID ] } );
		render( <VenueTermsCombobox search="" setSearch={ jest.fn() } /> );

		screen.getByTestId( 'combobox' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_place: [ 8, ONLINE_TERM_ID ] } );
	} );

	it( 'removes the venue, and only the venue, when it is cleared', () => {
		setEditor( { venueTerms: [ 7, ONLINE_TERM_ID ] } );
		render( <VenueTermsCombobox search="" setSearch={ jest.fn() } /> );

		screen.getByTestId( 'clear' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_place: [ ONLINE_TERM_ID ] } );
	} );

	it( 'shows no venue before the terms load, and searches once typing pauses', () => {
		jest.useFakeTimers();
		setEditor( { postId: 0, venueTerms: undefined } );
		const setSearch = jest.fn();
		render( <VenueTermsCombobox search="" setSearch={ setSearch } context={ { postType: 'post' } } /> );

		expect( screen.getByTestId( 'combobox' ) ).toHaveAttribute( 'data-value', 'loading' );

		screen.getByTestId( 'search' ).click();
		expect( setSearch ).not.toHaveBeenCalled();
		jest.advanceTimersByTime( 300 );
		expect( setSearch ).toHaveBeenCalledWith( 'Hall' );
		jest.useRealTimers();
	} );

	it( "uses a block's explicit context over the editor's", () => {
		render( <VenueTermsCombobox search="" setSearch={ jest.fn() } context={ { postType: 'post' } } /> );

		screen.getByTestId( 'combobox' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 8 ] } );
	} );
} );
