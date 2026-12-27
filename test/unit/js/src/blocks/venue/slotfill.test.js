/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import '@testing-library/jest-dom';

/**
 * Mock WordPress components.
 */
jest.mock( '@wordpress/components', () => ( {
	Fill: ( { children, name } ) => (
		<div data-testid="fill" data-name={ name }>
			{ children }
		</div>
	),
} ) );

/**
 * Mock internal dependencies
 */
jest.mock( '@src/components/VenueNavigator', () => {
	return function MockVenueNavigator() {
		return <div data-testid="venue-navigator">VenueNavigator</div>;
	};
} );

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn( ( callback ) => callback( 'select' ) ),
} ) );

jest.mock( '@src/helpers/event', () => ( {
	getEventPostType: jest.fn( () => 'gatherpress_event' ),
	usePostTypeSupports: jest.fn(),
} ) );

jest.mock( '@src/helpers/venue', () => ( {
	getVenuePostType: ( postType ) => `venue-for-${ postType }`,
	useRefreshPopularVenues: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import VenueBlockPluginFill from '@src/blocks/venue/slotfill';
import { getEventPostType, usePostTypeSupports } from '@src/helpers/event';
import { useRefreshPopularVenues } from '@src/helpers/venue';

describe( 'VenueBlockPluginFill', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'should render Fill with VenueNavigator when usePostTypeSupports returns true', () => {
		usePostTypeSupports.mockReturnValue( true );

		const { getByTestId } = render( <VenueBlockPluginFill /> );

		// Check that Fill is rendered with correct name.
		const fill = getByTestId( 'fill' );
		expect( fill ).toBeInTheDocument();
		expect( fill ).toHaveAttribute( 'data-name', 'VenuePluginDocumentSettings' );

		// Check that VenueNavigator is rendered inside Fill.
		const venueNavigator = getByTestId( 'venue-navigator' );
		expect( venueNavigator ).toBeInTheDocument();
		expect( fill ).toContainElement( venueNavigator );
	} );

	it( 'keeps the popular venues up to date while their panel is closed', () => {
		usePostTypeSupports.mockReturnValue( true );

		render( <VenueBlockPluginFill /> );

		expect( useRefreshPopularVenues ).toHaveBeenCalledWith( 'venue-for-gatherpress_event' );
	} );

	it( 'should return null when usePostTypeSupports returns false', () => {
		usePostTypeSupports.mockReturnValue( false );

		const { container } = render( <VenueBlockPluginFill /> );

		// Component should render nothing.
		expect( container.firstChild ).toBeNull();
	} );

	it( "should check gatherpress-venue support on the editor's event post type", () => {
		usePostTypeSupports.mockReturnValue( true );

		render( <VenueBlockPluginFill /> );

		expect( getEventPostType ).toHaveBeenCalledWith( 'select' );
		expect( usePostTypeSupports ).toHaveBeenCalledWith( 'gatherpress-venue', 'gatherpress_event' );
	} );
} );
