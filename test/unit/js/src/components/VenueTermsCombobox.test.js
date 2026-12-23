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
	ComboboxControl: ( { value, onChange } ) => (
		<button data-testid="combobox" data-value={ value } onClick={ () => onChange( 8 ) } />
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

	it( "uses a block's explicit context over the editor's", () => {
		render( <VenueTermsCombobox search="" setSearch={ jest.fn() } context={ { postType: 'post' } } /> );

		screen.getByTestId( 'combobox' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 8 ] } );
	} );
} );
