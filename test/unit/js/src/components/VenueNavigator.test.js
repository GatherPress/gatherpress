/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import VenueNavigator from '@src/components/VenueNavigator';
import { editPost, ONLINE_TERM_ID, setEditor } from '../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/components', () => {
	const Navigator = ( { children } ) => <div>{ children }</div>;

	Navigator.Screen = ( { children } ) => <div>{ children }</div>;
	Navigator.Button = ( { text } ) => <button>{ text }</button>;

	return { Navigator };
} );
jest.mock( '@src/components/VenueComboboxProvider', () => ( { VenueComboboxProvider: () => null } ) );
jest.mock( '@src/components/VenueForm', () => () => null );
jest.mock( '@src/components/PopularVenues', () => ( { onSelect, currentId, venuePostType } ) => (
	<button data-testid="popular" data-current-id={ currentId } data-venue-post-type={ venuePostType } onClick={ () => onSelect( 8 ) } />
) );

describe( 'VenueNavigator', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		setEditor();
	} );

	it( "offers popular venues in an occurrence's editor, for its event's venue post type", () => {
		render( <VenueNavigator /> );

		expect( screen.getByTestId( 'popular' ) ).toHaveAttribute( 'data-venue-post-type', 'gatherpress_place' );
	} );

	it( 'saves a popular venue to the occurrence, keeping its online term', () => {
		setEditor( { venueTerms: [ 7, ONLINE_TERM_ID ] } );
		render( <VenueNavigator /> );

		screen.getByTestId( 'popular' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_place: [ 8, ONLINE_TERM_ID ] } );
	} );

	it( "marks the event's venue as chosen, also when its online term comes first", () => {
		setEditor( { venueTerms: [ ONLINE_TERM_ID, 7 ] } );
		render( <VenueNavigator /> );

		expect( screen.getByTestId( 'popular' ) ).toHaveAttribute( 'data-current-id', '7' );
	} );

	it( 'saves only the popular venue for an event that is not online', () => {
		render( <VenueNavigator /> );

		screen.getByTestId( 'popular' ).click();

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_place: [ 8 ] } );
	} );

	it( 'offers popular venues once the post types load', () => {
		setEditor( { loaded: false } );
		const { rerender } = render( <VenueNavigator /> );

		expect( screen.queryByTestId( 'popular' ) ).not.toBeInTheDocument();

		setEditor();
		rerender( <VenueNavigator /> );

		expect( screen.getByTestId( 'popular' ) ).toBeInTheDocument();
	} );

	it( "follows a block's explicit context over the editor's", () => {
		render( <VenueNavigator context={ { postType: 'post' } } /> );

		expect( screen.queryByTestId( 'popular' ) ).not.toBeInTheDocument();
	} );

	it( 'offers no popular venues outside an event', () => {
		setEditor( { postType: 'page', series: null } );
		render( <VenueNavigator /> );

		expect( screen.queryByTestId( 'popular' ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Add New Venue' } ) ).toBeInTheDocument();
	} );
} );
