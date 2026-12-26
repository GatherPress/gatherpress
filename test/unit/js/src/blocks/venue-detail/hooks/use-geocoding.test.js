/**
 * External dependencies
 */
import { renderHook, act } from '@testing-library/react';
import { expect, test, jest, beforeEach } from '@jest/globals';

/**
 * WordPress dependencies
 */
jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
} ) );

jest.mock( '@wordpress/compose', () => ( {
	useDebounce: jest.fn( ( callback ) => callback ),
} ) );

/**
 * Internal dependencies
 */
jest.mock( '@src/helpers/geocoding', () => ( {
	GEOCODE_NOTICE_ID: 'gatherpress_geocode_failed',
	geocodeFailedMessage: ( unavailable, keptCoordinates = true ) =>
		( unavailable ? 'Geocode unavailable.' : 'Geocode failed.' ) +
		( keptCoordinates ? '' : ' No location.' ),
	geocodeAddress: jest.fn( () =>
		Promise.resolve( { latitude: '1', longitude: '2', error: null } ),
	),
} ) );

import { useDispatch } from '@wordpress/data';
import { useDebounce } from '@wordpress/compose';
import { geocodeAddress } from '@src/helpers/geocoding';
import { useGeocoding } from '@src/blocks/venue-detail/hooks/use-geocoding';

const venueStore = {
	updateVenueLatitude: jest.fn(),
	updateVenueLongitude: jest.fn(),
};

const notices = {
	createErrorNotice: jest.fn(),
};

const updateVenueField = jest.fn();

beforeEach( () => {
	jest.clearAllMocks();

	// A test's mockResolvedValue() would otherwise answer every later lookup.
	geocodeAddress.mockReset();
	geocodeAddress.mockImplementation( () =>
		Promise.resolve( { latitude: '1', longitude: '2', error: null } ),
	);

	useDebounce.mockImplementation( ( callback ) => callback );

	useDispatch.mockImplementation( ( store ) =>
		'core/notices' === store ? notices : venueStore,
	);
} );

/**
 * Render the hook with the given props and let any lookup settle.
 *
 * @param {Object} props The initial props.
 *
 * @return {Object} The renderHook result.
 */
const renderGeocoding = async ( props ) => {
	let result;

	await act( async () => {
		result = renderHook(
			( {
				value,
				coordinates,
				enabled = true,
				venue = 1,
				loaded = false,
				anyCoordinate = coordinates,
				values = coordinates ? '1,2' : ',',
			} ) =>
				useGeocoding( 'address', value, updateVenueField, enabled, coordinates, {
					venueId: venue,
					isLoaded: loaded,
					hasAnyCoordinate: anyCoordinate,
					coordinates: values,
				} ),
			{ initialProps: props },
		);
	} );

	return result;
};

test( 'does not geocode a saved address with coordinates once the venue loads', async () => {
	const { rerender } = await renderGeocoding( { value: '', coordinates: false } );

	await act( async () => {
		rerender( { value: '1 Main St', coordinates: true } );
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalledWith( {
		gatherpress_latitude: '1',
		gatherpress_longitude: '2',
	} );
} );

test( 'geocodes a saved address that has no coordinates', async () => {
	await renderGeocoding( { value: '1 Main St', coordinates: false } );

	expect( geocodeAddress ).toHaveBeenCalledWith( '1 Main St' );
	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '1',
		gatherpress_longitude: '2',
	} );
} );

test( 'geocodes a changed address', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '2 Main St' );
	expect( venueStore.updateVenueLatitude ).toHaveBeenCalledWith( '1' );
} );

test( 'removes the coordinates of the earlier address when the lookup fails', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Could not find location.',
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '',
		gatherpress_longitude: '',
	} );
	expect( venueStore.updateVenueLatitude ).toHaveBeenCalledWith( null );
	expect( venueStore.updateVenueLongitude ).toHaveBeenCalledWith( null );
	expect( notices.createErrorNotice ).toHaveBeenCalledWith( 'Geocode failed. No location.', {
		id: 'gatherpress_geocode_failed',
		type: 'snackbar',
	} );
} );

test( 'shows the outage notice when the location service is unavailable', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Geocoding request failed.',
		unavailable: true,
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	expect( notices.createErrorNotice ).toHaveBeenCalledWith( 'Geocode unavailable. No location.', {
		id: 'gatherpress_geocode_failed',
		type: 'snackbar',
	} );
} );

test( 'leaves the meta alone when the lookup for an address without coordinates fails', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Geocoding request failed.',
		unavailable: true,
	} );

	await renderGeocoding( { value: '1 Main St', coordinates: false } );

	expect( geocodeAddress ).toHaveBeenCalledWith( '1 Main St' );
	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( venueStore.updateVenueLatitude ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).toHaveBeenCalledWith( 'Geocode unavailable. No location.', {
		id: 'gatherpress_geocode_failed',
		type: 'snackbar',
	} );
} );

test( 'looks up the earlier address again after its coordinates were removed', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Could not find location.',
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '1 Main St', coordinates: false } );
	} );

	expect( geocodeAddress ).toHaveBeenLastCalledWith( '1 Main St' );
	expect( updateVenueField ).toHaveBeenLastCalledWith( {
		gatherpress_latitude: '1',
		gatherpress_longitude: '2',
	} );
} );

test( 'keeps the coordinates when the lookup fails for the address they were set with', async () => {
	const { rerender } = await renderGeocoding( {
		value: '1 Main St',
		coordinates: true,
		enabled: false,
	} );

	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Geocoding request failed.',
		unavailable: true,
	} );

	// The coordinates were set by hand for a new address while geocoding was off.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: false } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: true } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '2 Main St' );
	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).toHaveBeenCalledWith( 'Geocode unavailable.', {
		id: 'gatherpress_geocode_failed',
		type: 'snackbar',
	} );
} );

test( 'clears the coordinates when the address is emptied', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '', coordinates: true } );
	} );

	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '',
		gatherpress_longitude: '',
	} );
	expect( geocodeAddress ).not.toHaveBeenCalled();
} );

test( 'ignores a lookup that finishes after the address changes back', async () => {
	let resolveGeocode;

	geocodeAddress.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			resolveGeocode = resolve;
		} ),
	);

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '1 Main St', coordinates: true } );
	} );

	await act( async () => {
		resolveGeocode( { latitude: '3', longitude: '4', error: null } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledTimes( 1 );
	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( venueStore.updateVenueLatitude ).not.toHaveBeenCalled();
} );

test( 'ignores a lookup that finishes after geocoding is turned off', async () => {
	let resolveGeocode;

	geocodeAddress.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			resolveGeocode = resolve;
		} ),
	);

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: false } );
	} );

	await act( async () => {
		resolveGeocode( { latitude: '', longitude: '', error: 'Geocoding request failed.' } );
	} );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).not.toHaveBeenCalled();
} );

test( 'ignores a lookup that finishes after geocoding is turned off and on again', async () => {
	let resolveGeocode;

	geocodeAddress.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			resolveGeocode = resolve;
		} ),
	);

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: false } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: true } );
	} );

	await act( async () => {
		resolveGeocode( { latitude: '3', longitude: '4', error: null } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledTimes( 2 );
	expect( venueStore.updateVenueLatitude ).toHaveBeenCalledWith( '1' );
	expect( venueStore.updateVenueLatitude ).not.toHaveBeenCalledWith( '3' );
} );

test( 'skips a delayed lookup once geocoding is turned off', async () => {
	let pendingGeocode = null;

	useDebounce.mockImplementation( ( callback ) => {
		pendingGeocode = callback;

		return () => {};
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: false } );
	} );

	await act( async () => {
		await pendingGeocode();
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalled();
} );

test( 'treats a switched venue\'s address as its own saved address', async () => {
	geocodeAddress.mockResolvedValue( {
		latitude: '',
		longitude: '',
		error: 'Unavailable.',
		unavailable: true,
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, venue: 2 } );
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( venueStore.updateVenueLatitude ).not.toHaveBeenCalled();
} );

test( 'ignores a failed lookup that finishes after the address changes back', async () => {
	let resolveGeocode;

	geocodeAddress.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			resolveGeocode = resolve;
		} ),
	);

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true } );
	} );

	await act( async () => {
		rerender( { value: '1 Main St', coordinates: true } );
	} );

	await act( async () => {
		resolveGeocode( { latitude: '', longitude: '', error: 'Unavailable.', unavailable: true } );
	} );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).not.toHaveBeenCalled();
} );

test( 'keeps coordinates that belong to an address changed while geocoding was off', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Could not find location.',
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, enabled: false } );

	// With manual coordinates on, they are set for the address as it is.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: false } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, enabled: true } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '2 Main St' );
	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).toHaveBeenCalledWith( 'Geocode failed.', {
		id: 'gatherpress_geocode_failed',
		type: 'snackbar',
	} );
} );

test( 'waits for a switched venue to load before treating its address as empty', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	// The new venue's meta hasn't loaded yet.
	await act( async () => {
		rerender( { value: '', coordinates: false, venue: 2 } );
	} );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, venue: 2 } );
	} );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( geocodeAddress ).not.toHaveBeenCalled();
} );

test( 'looks up a switched venue\'s address when it has no coordinates', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: false, venue: 2 } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '9 Other St' );
	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '1',
		gatherpress_longitude: '2',
	} );
} );

test( 'takes a loaded venue\'s empty address as its saved one', async () => {
	// Saved with coordinates and no address.
	const { rerender } = await renderGeocoding( { value: '', coordinates: true, loaded: true } );

	expect( updateVenueField ).not.toHaveBeenCalled();

	// A whole address pasted in at once is looked up, not taken as owning the coordinates.
	await act( async () => {
		rerender( { value: '1 Main St', coordinates: true, loaded: true } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '1 Main St' );
} );

test( 'leaves a loaded venue without an address or coordinates unedited', async () => {
	await renderGeocoding( { value: '', coordinates: false, loaded: true } );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( geocodeAddress ).not.toHaveBeenCalled();
} );

test( 'looks up an address edited on a venue again after switching away and back', async () => {
	// The lookup for the edited address never finishes before the switch.
	geocodeAddress.mockReturnValueOnce( new Promise( () => {} ) );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, venue: 1 } );
	} );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, venue: 2 } );
	} );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, venue: 1 } );
	} );

	// The coordinates still belong to 1 Main St, so 2 Main St is looked up again.
	expect( geocodeAddress ).toHaveBeenCalledTimes( 2 );
	expect( geocodeAddress ).toHaveBeenLastCalledWith( '2 Main St' );
	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '1',
		gatherpress_longitude: '2',
	} );
} );

test( 'clears a lone coordinate when the address is emptied', async () => {
	const { rerender } = await renderGeocoding( {
		value: '1 Main St',
		coordinates: false,
		anyCoordinate: true,
		loaded: true,
	} );

	geocodeAddress.mockClear();
	updateVenueField.mockClear();

	await act( async () => {
		rerender( { value: '', coordinates: false, anyCoordinate: true, loaded: true } );
	} );

	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '',
		gatherpress_longitude: '',
	} );
} );

test.each( [
	[ 'succeeds', { latitude: '3', longitude: '4', error: null } ],
	[ 'fails', { latitude: '', longitude: '', error: 'Unavailable.', unavailable: true } ],
] )( 'ignores a lookup for the earlier venue that %s after a switch', async ( label, response ) => {
	let resolveGeocode;

	geocodeAddress.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			resolveGeocode = resolve;
		} ),
	);

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, venue: 1 } );
	} );

	// Another saved venue at the same address, with its own coordinates.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, venue: 2 } );
	} );

	await act( async () => {
		resolveGeocode( response );
	} );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( venueStore.updateVenueLatitude ).not.toHaveBeenCalled();
	expect( notices.createErrorNotice ).not.toHaveBeenCalled();
} );

test( 'starts over on a revisited venue that has gained coordinates since', async () => {
	geocodeAddress.mockResolvedValue( {
		latitude: '',
		longitude: '',
		error: 'Unavailable.',
		unavailable: true,
	} );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, venue: 1 } );

	// The edited address can't be looked up, so the earlier coordinates go.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: false, venue: 1 } );
	} );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, venue: 2 } );
	} );

	updateVenueField.mockClear();
	geocodeAddress.mockClear();

	// Saving the venue geocoded 2 Main St meanwhile.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, venue: 1 } );
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalled();
} );

test( 'leaves a loaded venue with an empty address and a lone coordinate unedited', async () => {
	await renderGeocoding( { value: '', coordinates: false, anyCoordinate: true, loaded: true } );

	expect( updateVenueField ).not.toHaveBeenCalled();
	expect( geocodeAddress ).not.toHaveBeenCalled();
} );

test( 'keeps a lone coordinate when its saved address can\'t be looked up on load', async () => {
	geocodeAddress.mockResolvedValueOnce( {
		latitude: '',
		longitude: '',
		error: 'Unavailable.',
		unavailable: true,
	} );

	await renderGeocoding( { value: '1 Main St', coordinates: false, anyCoordinate: true, loaded: true } );

	expect( geocodeAddress ).toHaveBeenCalledWith( '1 Main St' );
	expect( updateVenueField ).not.toHaveBeenCalled();
} );

test( 'starts over on a revisited venue whose coordinates were replaced since', async () => {
	geocodeAddress.mockReturnValueOnce( new Promise( () => {} ) );

	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, values: '1,2', venue: 1 } );

	// Edited, with its lookup still running when another venue is shown.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, values: '1,2', venue: 1 } );
	} );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, values: '7,8', venue: 2 } );
	} );

	geocodeAddress.mockClear();

	// Back with coordinates found for 2 Main St meanwhile.
	await act( async () => {
		rerender( { value: '2 Main St', coordinates: true, values: '3,4', venue: 1 } );
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalled();
} );

test( 'looks up a revisited venue\'s address again when its coordinates were lost since', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, values: '1,2', venue: 1 } );

	await act( async () => {
		rerender( { value: '9 Other St', coordinates: true, values: '7,8', venue: 2 } );
	} );

	await act( async () => {
		rerender( { value: '1 Main St', coordinates: false, values: ',', venue: 1 } );
	} );

	expect( geocodeAddress ).toHaveBeenCalledWith( '1 Main St' );
} );

test( 'clears an earlier address\'s lone coordinate when the changed address can\'t be looked up', async () => {
	geocodeAddress.mockResolvedValue( {
		latitude: '',
		longitude: '',
		error: 'Could not find location.',
	} );

	const { rerender } = await renderGeocoding( {
		value: '1 Main St',
		coordinates: false,
		anyCoordinate: true,
		values: '1,',
		loaded: true,
	} );

	updateVenueField.mockClear();

	await act( async () => {
		rerender( { value: '2 Main St', coordinates: false, anyCoordinate: true, values: '1,', loaded: true } );
	} );

	expect( updateVenueField ).toHaveBeenCalledWith( {
		gatherpress_latitude: '',
		gatherpress_longitude: '',
	} );
	expect( venueStore.updateVenueLatitude ).toHaveBeenCalledWith( null );
	expect( venueStore.updateVenueLongitude ).toHaveBeenCalledWith( null );
} );

test( 'removes the coordinates of the earlier address once the address is too short to look up', async () => {
	const { rerender } = await renderGeocoding( { value: '1 Main St', coordinates: true, loaded: true } );

	geocodeAddress.mockResolvedValue( { latitude: '', longitude: '', error: null } );
	await act( async () => rerender( { value: '1', coordinates: true, loaded: true } ) );

	expect( venueStore.updateVenueLatitude ).toHaveBeenLastCalledWith( null );
	expect( venueStore.updateVenueLongitude ).toHaveBeenLastCalledWith( null );
	expect( updateVenueField ).toHaveBeenLastCalledWith( { gatherpress_latitude: '', gatherpress_longitude: '' } );
	expect( notices.createErrorNotice ).not.toHaveBeenCalled();
} );

test( 'looks up nothing for a field that is not the address', async () => {
	await act( async () => {
		renderHook( () =>
			useGeocoding( 'phone', '555 1234', updateVenueField, true, false, {
				venueId: 1,
				isLoaded: true,
				hasAnyCoordinate: false,
				coordinates: ',',
			} ),
		);
	} );

	expect( geocodeAddress ).not.toHaveBeenCalled();
	expect( updateVenueField ).not.toHaveBeenCalled();
} );
