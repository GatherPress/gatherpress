/**
 * WordPress dependencies
 */
import { useDispatch } from '@wordpress/data';
import { useCallback, useEffect, useRef } from '@wordpress/element';
import { useDebounce } from '@wordpress/compose';

/**
 * Internal dependencies
 */
import {
	geocodeAddress,
	geocodeFailedMessage,
	GEOCODE_NOTICE_ID,
} from '../../../helpers/geocoding';

/**
 * Custom hook for geocoding address fields.
 *
 * Handles geocoding of address input with debouncing,
 * updates the venue store for live map preview,
 * and saves lat/long to venue meta.
 *
 * Note: this hook only fires when editing a venue-detail block whose venue
 * is *not* the current post being edited (e.g. a venue block embedded in an
 * event editor). It deliberately does **not** lock the current post's save —
 * the geocode writes to the venue entity, not the host post, so locking the
 * host post's Save button would block legitimate event edits while the venue
 * geocodes in the background. The matching `VenueInformation` sidebar panel
 * locks saving when the venue itself is the current post, which is the only
 * context where the lock-and-unlock pairing is correct.
 *
 * @since 0.34.0
 * @since TBD Takes the venue's ID, whether it has loaded, and whether it has any coordinate.
 *
 * @param {string}   fieldType                  - The type of field (only 'address' triggers geocoding).
 * @param {string}   fieldValue                 - The current field value.
 * @param {Function} updateVenueField           - Function to update venue meta fields.
 * @param {boolean}  [enabled=true]             - When false, the hook skips firing geocode requests. Callers pass false in contexts where another component (e.g. the VenueInformation sidebar panel) already geocodes the same address, to avoid double requests, and when the venue sets its coordinates by hand.
 * @param {boolean}  [hasCoordinates]           - Whether the venue already has saved coordinates. A saved address with coordinates is not geocoded again on load.
 * @param {Object}   [options]                  - More about the venue.
 * @param {number}   [options.venueId]          - The venue's post ID. A different venue's address is its own saved address, not an edit.
 * @param {boolean}  [options.isLoaded]         - Whether the venue's meta has loaded, so an empty address is its saved one.
 * @param {boolean}  [options.hasAnyCoordinate] - Whether the venue has a latitude or a longitude, even without the other, which removing coordinates clears.
 * @param {string}   [options.coordinates]      - The venue's coordinates as one value, such as "52.5,13.4", to tell when they change while another venue is shown.
 *
 * @return {void}
 */
export function useGeocoding(
	fieldType,
	fieldValue,
	updateVenueField,
	enabled = true,
	hasCoordinates = false,
	{ venueId = 0, isLoaded = false, hasAnyCoordinate = hasCoordinates, coordinates = '' } = {},
) {
	// Get dispatch functions for venue store.
	const { updateVenueLatitude, updateVenueLongitude } =
		useDispatch( 'gatherpress/venue' );

	const { createErrorNotice } = useDispatch( 'core/notices' );

	// The address the current coordinates belong to. The venue loads after the
	// first render, so the saved address is taken the first time it shows up.
	const geocodedAddressRef = useRef( null );
	const seenSavedAddressRef = useRef( false );

	// The address the stored coordinates were found or set for, so a failed
	// lookup can tell whether they still fit the address.
	const coordinatesAddressRef = useRef( null );
	const hasCoordinatesRef = useRef( hasCoordinates );
	hasCoordinatesRef.current = hasCoordinates;
	const hasAnyCoordinateRef = useRef( hasAnyCoordinate );
	hasAnyCoordinateRef.current = hasAnyCoordinate;

	// Bumped whenever the address, the enabled state or the venue changes, so a
	// lookup that finishes after any of them is ignored. A lookup dropped by a
	// venue switch is made again by the server when the venue is saved.
	const requestRef = useRef( 0 );

	// The block stays mounted when an event switches venues. A venue seen for
	// the first time starts over, with its saved address and coordinates; one
	// seen before gets back what was known about it, so an address edited there
	// is still not the one its coordinates belong to. One whose coordinates
	// changed since, as when a save geocoded it, starts over too.
	const venueRef = useRef( venueId );
	const venuesRef = useRef( new Map() );
	const coordinatesRef = useRef( coordinates );

	if ( venueId !== venueRef.current ) {
		requestRef.current++;

		venuesRef.current.set( venueRef.current, {
			seen: seenSavedAddressRef.current,
			geocodedAddress: geocodedAddressRef.current,
			coordinatesAddress: coordinatesAddressRef.current,
			coordinates: coordinatesRef.current,
		} );

		const stored = venuesRef.current.get( venueId );
		const known = stored?.coordinates === coordinates ? stored : null;

		venueRef.current = venueId;
		seenSavedAddressRef.current = known?.seen ?? false;
		geocodedAddressRef.current = known?.geocodedAddress ?? null;
		coordinatesAddressRef.current = known?.coordinatesAddress ?? null;
	}

	coordinatesRef.current = coordinates;

	// Taken once the venue has loaded, or when an address first shows up, so a
	// saved empty address is told apart from one that hasn't been read yet. An
	// empty one needs no lookup, and whatever coordinates the venue has, even
	// one alone, belong to its saved address, so loading it edits nothing.
	if ( ! seenSavedAddressRef.current && 'address' === fieldType && ( fieldValue || isLoaded ) ) {
		seenSavedAddressRef.current = true;
		geocodedAddressRef.current = hasCoordinates || ! fieldValue ? fieldValue : null;
		coordinatesAddressRef.current = hasAnyCoordinate ? fieldValue : null;
	}

	// While geocoding is off (coordinates set by hand, or another component
	// owns the lookup), the coordinates belong to the address as it is.
	if ( ! enabled && 'address' === fieldType ) {
		coordinatesAddressRef.current = fieldValue;
	}

	// Track address for geocoding.
	const addressRef = useRef( 'address' === fieldType ? fieldValue : '' );
	if ( 'address' === fieldType ) {
		addressRef.current = fieldValue;
	}

	// A delayed call reads this when it runs, after geocoding may have turned off.
	const enabledRef = useRef( enabled );
	enabledRef.current = enabled;

	// Geocode address field changes.
	const handleGeocode = useCallback( async () => {
		const address = addressRef.current;
		const request = requestRef.current;

		// A debounced call reads the address when it runs, so check here: the
		// coordinates may already belong to it.
		if (
			! enabledRef.current ||
			'address' !== fieldType ||
			address === geocodedAddressRef.current
		) {
			return;
		}

		// If address is empty, clear lat/long, once the venue has loaded: before
		// that the address is empty only because nothing has been read yet. With
		// no coordinate at all there is nothing to clear, so the venue isn't edited.
		if ( ! address ) {
			if ( ! seenSavedAddressRef.current || ! hasAnyCoordinateRef.current ) {
				return;
			}

			// Clear venue store for live preview.
			updateVenueLatitude( '' );
			updateVenueLongitude( '' );

			// Clear meta for the venue post.
			updateVenueField( {
				gatherpress_latitude: '',
				gatherpress_longitude: '',
			} );
			geocodedAddressRef.current = address;
			coordinatesAddressRef.current = address;
			return;
		}

		const { latitude, longitude, error, unavailable } =
			await geocodeAddress( address );

		// Skip a lookup made stale by a newer address or enabled state.
		if ( request !== requestRef.current ) {
			return;
		}

		if ( error ) {
			// A failed lookup keeps coordinates that belong to this address,
			// like the server-side geocode. Coordinates of an earlier address
			// would put the map somewhere else, so they are removed, and the
			// address is looked up again the next time the editor opens.
			const keptCoordinates = address === coordinatesAddressRef.current;

			if ( ! keptCoordinates && hasAnyCoordinateRef.current ) {
				updateVenueLatitude( null );
				updateVenueLongitude( null );
				updateVenueField( {
					gatherpress_latitude: '',
					gatherpress_longitude: '',
				} );

				// No address owns coordinates now, so changing back to the
				// earlier address looks it up again.
				geocodedAddressRef.current = null;
				coordinatesAddressRef.current = null;
			}

			createErrorNotice(
				geocodeFailedMessage(
					unavailable,
					keptCoordinates && hasCoordinatesRef.current,
				),
				{
					id: GEOCODE_NOTICE_ID,
					type: 'snackbar',
				},
			);
			return;
		}

		geocodedAddressRef.current = address;
		coordinatesAddressRef.current = address;

		// Update venue store for live preview.
		updateVenueLatitude( latitude || null );
		updateVenueLongitude( longitude || null );

		// Update meta for the venue post.
		updateVenueField( {
			gatherpress_latitude: latitude || '',
			gatherpress_longitude: longitude || '',
		} );
	}, [
		fieldType,
		updateVenueLatitude,
		updateVenueLongitude,
		updateVenueField,
		createErrorNotice,
	] );

	// Longer debounce than autocomplete: geocoding is not user-visible during
	// typing (only the map preview and stored lat/long depend on it) so we let
	// the address settle for a second before hitting the upstream Photon API.
	const debouncedGeocode = useDebounce( handleGeocode, 1000 );

	// Trigger geocoding when address field value changes.
	useEffect( () => {
		requestRef.current++;

		if ( enabled && 'address' === fieldType ) {
			debouncedGeocode();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ fieldValue, fieldType, enabled, venueId ] );
}
