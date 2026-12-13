/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/venue-detail/edit';
import { useGeocoding, useVenueData } from '@src/blocks/venue-detail/hooks';

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: () => null,
	useBlockProps: () => ( {} ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	PanelBody: () => null,
	SelectControl: () => null,
} ) );

jest.mock( '@src/blocks/venue-detail/hooks', () => ( {
	useVenueData: jest.fn(),
	useGeocoding: jest.fn(),
	useBlockInsertion: () => ( { handleKeyDown: jest.fn() } ),
} ) );

jest.mock( '@src/blocks/venue-detail/fields', () => ( {
	AddressField: () => null,
	PhoneField: () => null,
	UrlField: () => null,
	TextField: () => null,
} ) );

/**
 * Venue data as useVenueData returns it.
 *
 * @since TBD
 *
 * @param {number} venuePostId The venue's post ID.
 * @param {Object} venueMeta   The venue's meta.
 *
 * @return {Object} The data.
 */
const venueData = ( venuePostId, venueMeta ) => ( {
	venuePostId,
	isEditingCurrentPost: false,
	venueMeta,
	fieldValue: venueMeta.gatherpress_address ?? '',
	updateFieldValue: jest.fn(),
	updateWebsiteUrl: jest.fn(),
	updateVenueField: jest.fn(),
} );

const edit = () => (
	<Edit
		attributes={ { fieldType: 'address' } }
		setAttributes={ jest.fn() }
		context={ {} }
		clientId="block-1"
		insertBlocksAfter={ jest.fn() }
	/>
);

describe( 'Venue Detail edit', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'passes the venue, whether it has loaded, and its coordinates to the geocoding hook', () => {
		// Still loading: no address key yet.
		useVenueData.mockReturnValue( venueData( 12, {} ) );
		const { rerender } = render( edit() );

		expect( useGeocoding ).toHaveBeenLastCalledWith( 'address', '', expect.any( Function ), true, false, {
			venueId: 12,
			isLoaded: false,
			hasAnyCoordinate: false,
			coordinates: ',',
		} );

		// Loaded, with an empty saved address and only a latitude.
		useVenueData.mockReturnValue(
			venueData( 12, { gatherpress_address: '', gatherpress_latitude: '1' } ),
		);
		rerender( edit() );

		expect( useGeocoding ).toHaveBeenLastCalledWith( 'address', '', expect.any( Function ), true, false, {
			venueId: 12,
			isLoaded: true,
			hasAnyCoordinate: true,
			coordinates: '1,',
		} );

		// Another venue, with both coordinates and coordinates set by hand.
		useVenueData.mockReturnValue(
			venueData( 34, {
				gatherpress_address: '9 Other St',
				gatherpress_latitude: '1',
				gatherpress_longitude: '2',
				gatherpress_manual_coordinates: true,
			} ),
		);
		rerender( edit() );

		expect( useGeocoding ).toHaveBeenLastCalledWith( 'address', '9 Other St', expect.any( Function ), false, true, {
			venueId: 34,
			isLoaded: true,
			hasAnyCoordinate: true,
			coordinates: '1,2',
		} );
	} );

	it( 'counts a lone longitude as a coordinate, but not as a pair', () => {
		useVenueData.mockReturnValue(
			venueData( 12, { gatherpress_address: '1 Main St', gatherpress_longitude: '2' } ),
		);
		render( edit() );

		expect( useGeocoding ).toHaveBeenLastCalledWith( 'address', '1 Main St', expect.any( Function ), true, false, {
			venueId: 12,
			isLoaded: true,
			hasAnyCoordinate: true,
			coordinates: ',2',
		} );
	} );
} );
