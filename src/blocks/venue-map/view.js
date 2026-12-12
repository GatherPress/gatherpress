/**
 * WordPress dependencies
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import { loadGoogleMapsApi } from '../../helpers/google-maps-api';
import { loadLeaflet } from '../../helpers/leaflet';
import {
	getGoogleMapEmbedSrc,
	parseCoordinates,
	toGoogleMapType,
} from '../../helpers/map-embed';

/**
 * Venue-map frontend mount, Interactivity API edition.
 *
 * Interactive wrappers carry `data-wp-init="callbacks.init"`, whose callback
 * runs whenever the element enters the DOM — on the initial page load *and*
 * when a client-side region swap (Query Loop enhanced pagination) inserts new
 * markup. That is the property the previous `domReady` viewScript lacked:
 * maps on page 2+ of a client-side-navigated loop never mounted (#2009).
 *
 * A map of Query Loop events carries `markers` in its context and plots them
 * all. Every other map plots the one venue.
 *
 * Static-mode wrappers carry no directives and stay zero-JS; every wrapper
 * keeps its server-rendered static `<img>` as the no-JS baseline.
 *
 * This is a script module: `@wordpress/i18n`, `@wordpress/element`, and
 * `@wordpress/data` must not be imported here. Translated strings arrive
 * server-rendered inside the block's `data-wp-context` payload, and the maps
 * mount with vanilla DOM + Leaflet / Google APIs rather than React.
 */

/**
 * Create the fill-parent container the map (or iframe) mounts into,
 * replacing the wrapper's static baseline.
 *
 * @param {HTMLElement} wrapper The venue-map block wrapper.
 *
 * @return {HTMLElement} The mounted container.
 */
function replaceBaseline( wrapper ) {
	const container = wrapper.ownerDocument.createElement( 'div' );

	// Fill the wrapper — it is the single source of size — and carry the
	// block's border-radius down so the map stays clipped to the same
	// rounded corners.
	container.style.width = '100%';
	container.style.height = '100%';
	container.style.position = 'relative';
	container.style.borderRadius = 'inherit';
	container.style.overflow = 'hidden';

	wrapper.replaceChildren( container );

	return container;
}

/**
 * Build the popup of a venue's marker: its address, as plain text.
 *
 * Leaflet renders a string popup as HTML, so the address goes in as text.
 *
 * @since TBD
 *
 * @param {Document} doc     The wrapper's document.
 * @param {string}   address The venue's address.
 *
 * @return {HTMLElement} The address.
 */
function createAddressPopup( doc, address ) {
	const popup = doc.createElement( 'span' );

	popup.textContent = address || '';

	return popup;
}

/**
 * Build the popup of a marker that holds Query Loop events.
 *
 * @since TBD
 *
 * @param {Document} doc    The wrapper's document.
 * @param {Object[]} events Events at this location, each with `title` and `url`.
 *
 * @return {HTMLElement} A link per event.
 */
function createPopup( doc, events ) {
	const popup = doc.createElement( 'div' );

	events.forEach( ( { title, url } ) => {
		const line = doc.createElement( 'div' );
		const link = doc.createElement( 'a' );

		// Text and href are set as properties, never as HTML.
		link.href = url;
		link.textContent = title;
		line.appendChild( link );
		popup.appendChild( line );
	} );

	return popup;
}

/**
 * Mount a Google map.
 *
 * With an API key, boots the Maps JavaScript API and falls back to the keyed
 * Maps Embed API iframe when the script fails to load (network error, key
 * without the Maps JavaScript API enabled). Without a key, embeds the keyless
 * legacy iframe directly — the primary no-key path.
 *
 * @param {HTMLElement} wrapper The venue-map block wrapper.
 * @param {Object}      context The block's Interactivity API context.
 * @param {Object[]}    points  Places to mark, each with `lat` and `lng`.
 *
 * @return {void}
 */
function mountGoogleMap( wrapper, context, points ) {
	const [ { lat, lng } ] = points;
	const zoom = context.mapZoomLevel || 10;
	const type = toGoogleMapType( context.mapType );
	const apiKey = ( context.googleMapsApiKey || '' ).trim();

	const embedFallback = () => {
		const iframe = wrapper.ownerDocument.createElement( 'iframe' );
		iframe.src = getGoogleMapEmbedSrc( {
			latitude: lat,
			longitude: lng,
			zoom,
			type,
			apiKey,
		} );
		iframe.title = context.address || '';
		iframe.style.width = '100%';
		iframe.style.height = '100%';
		iframe.style.border = '0';
		wrapper.replaceChildren( iframe );
	};

	// The embed iframe shows one pin, so Query Loop events fall back to Leaflet.
	const fallback = context.markers
		? () => mountLeafletMap( wrapper, context, points )
		: embedFallback;

	if ( ! apiKey ) {
		fallback();
		return;
	}

	loadGoogleMapsApi( apiKey, wrapper.ownerDocument )
		.then( ( maps ) => {
			// The wrapper may have left the DOM mid-load (client-side
			// navigation moved on) — mounting into a detached node is
			// wasted work.
			if ( ! wrapper.isConnected ) {
				return;
			}

			const container = replaceBaseline( wrapper );
			const center = { lat, lng };
			const map = new maps.Map( container, {
				center,
				zoom,
				mapTypeId: type,
			} );

			const bounds = 1 < points.length ? new maps.LatLngBounds() : null;

			points.forEach( ( point ) => {
				const position = { lat: point.lat, lng: point.lng };
				const marker = new maps.Marker( {
					position,
					title: point.label || context.address || '',
				} );

				// setMap() rather than passing `map` in the options above: both
				// attach the marker, but this one consumes the instance instead
				// of constructing it purely for its side effect.
				marker.setMap( map );
				bounds?.extend( position );

				if ( point.events ) {
					const popup = new maps.InfoWindow( {
						content: createPopup( wrapper.ownerDocument, point.events ),
					} );
					marker.addListener( 'click', () => popup.open( map, marker ) );
				}
			} );

			if ( bounds ) {
				map.fitBounds( bounds );

				// fitBounds() takes no zoom limit, so cap it once it settles.
				maps.event.addListenerOnce( map, 'idle', () => {
					if ( map.getZoom() > zoom ) {
						map.setZoom( zoom );
					}
				} );
			}
		} )
		.catch( () => {
			if ( wrapper.isConnected ) {
				fallback();
			}
		} );
}

/**
 * Mount a Leaflet (OpenStreetMap) map.
 *
 * Ports the frontend behavior of the OpenStreetMap component: gesture
 * handling, the configurable tile layer with a tiles-unavailable overlay,
 * a marker centered on each coordinate, and size revalidation after layout
 * settles and whenever the wrapper's box changes.
 *
 * @param {HTMLElement} wrapper The venue-map block wrapper.
 * @param {Object}      context The block's Interactivity API context.
 * @param {Object[]}    points  Places to mark, each with `lat` and `lng`.
 *
 * @return {void}
 */
function mountLeafletMap( wrapper, context, points ) {
	const zoom = context.mapZoomLevel || 10;
	const i18n = context.i18n || {};

	loadLeaflet()
		.then( ( L ) => {
			if ( ! wrapper.isConnected ) {
				return;
			}

			const container = replaceBaseline( wrapper );
			const doc = wrapper.ownerDocument;

			const mapEl = doc.createElement( 'div' );
			mapEl.style.width = '100%';
			mapEl.style.height = '100%';
			mapEl.style.borderRadius = 'inherit';

			// Leaflet makes the container focusable (tabindex="0") but gives it
			// no role or accessible name, so keyboard/screen-reader users land on
			// an unnamed region (WCAG 4.1.2). Name it like the static variant's
			// alt text; the translated string travels via the server-built
			// context because script modules cannot import @wordpress/i18n.
			if ( i18n.mapLabel ) {
				mapEl.setAttribute( 'role', 'region' );
				mapEl.setAttribute( 'aria-label', i18n.mapLabel );
			}

			container.appendChild( mapEl );

			const map = L.map( mapEl, {
				gestureHandling: true,
				gestureHandlingOptions: {
					duration: 1500,
					text: {
						touch: i18n.gestureTouch || '',
						scroll: i18n.gestureScroll || '',
						scrollMac: i18n.gestureScrollMac || '',
					},
				},
			} );

			// One place is centered at the block's zoom. Several are all fitted
			// in view, never closer than that zoom.
			const center = () => {
				if ( 1 === points.length ) {
					map.setView( [ points[ 0 ].lat, points[ 0 ].lng ], zoom );
					return;
				}

				map.fitBounds(
					points.map( ( { lat, lng } ) => [ lat, lng ] ),
					{ padding: [ 30, 30 ], maxZoom: zoom },
				);
			};

			center();

			L.Icon.Default.imagePath =
				( context.pluginUrl || '' ) + 'build/images/';

			// Surface a clear "unavailable" state instead of a blank gray map
			// when the tile provider fails. Only flag failure when no tile has
			// loaded — a few stray edge-tile errors on an otherwise-working
			// basemap shouldn't trip the message (#1731).
			const errorEl = doc.createElement( 'output' );
			errorEl.className = 'gatherpress-venue-map__tile-error';
			errorEl.textContent = i18n.tileError || '';
			errorEl.style.cssText =
				'position:absolute;inset:0;display:none;align-items:flex-start;' +
				'justify-content:center;padding:1rem;text-align:center;' +
				'background-color:#e0e0e0;color:#757575;border-radius:inherit;';
			container.appendChild( errorEl );

			let tilesLoaded = 0;
			const tileLayer = L.tileLayer( context.mapTileUrl || '', {
				attribution: context.mapTileAttribution || '',
			} );
			tileLayer.on( 'tileload', () => {
				tilesLoaded += 1;
				errorEl.style.display = 'none';
			} );
			tileLayer.on( 'tileerror', () => {
				if ( 0 === tilesLoaded ) {
					// Pin the message to the top so it clears the centered map
					// marker, which Leaflet paints above the overlay.
					errorEl.style.display = 'flex';
				}
			} );
			tileLayer.addTo( map );

			// Center the marker icon on the coord (both axes) so the pin's
			// visual center matches the map center — mirrors the static map's
			// centered dot. Leaflet's default anchor is the pin tip, which
			// leaves the body floating above center.
			const centeredIcon = new L.Icon.Default( {
				iconAnchor: [ 12, 20 ],
				popupAnchor: [ 0, -20 ],
				shadowAnchor: [ 12, 20 ],
			} );
			// Leaflet renders the marker as a focusable `<img role="button">` and
			// names it from `alt`, which defaults to "Marker". The server sends
			// the venue name (or the address when the venue has no title).
			points.forEach( ( point ) => {
				L.marker( [ point.lat, point.lng ], {
					icon: centeredIcon,
					alt: point.label || context.markerLabel || context.address,
				} )
					.addTo( map )
					.bindPopup( point.events ? createPopup( doc, point.events ) : createAddressPopup( doc, context.address ) );
			} );

			// Leaflet reads the container's size at init time. When the wrapper
			// relies on CSS aspect-ratio (height derived from container width)
			// that size can be stale by the time the map mounts, so the computed
			// center drifts. invalidateSize() tells Leaflet to re-read the
			// container and re-center — once after the next frame for the
			// initial layout, and again whenever the wrapper's box changes.
			requestAnimationFrame( () => {
				map.invalidateSize();
				center();
			} );

			if ( 'undefined' !== typeof ResizeObserver ) {
				const resizeObserver = new ResizeObserver( () => {
					if ( ! mapEl.isConnected ) {
						resizeObserver.disconnect();
						return;
					}
					map.invalidateSize();
					center();
				} );
				resizeObserver.observe( mapEl );
			}
		} )
		.catch( () => {
			// Leaflet failed to load — the server-rendered static baseline is
			// still in place, so the block degrades to the static map image.
			// Query Loop events have no image, so hide the empty box again.
			wrapper.hidden = Boolean( context.markers );
		} );
}

/**
 * Get the places to mark: every Query Loop marker, or the one venue.
 *
 * @since TBD
 *
 * @param {Object} context The block's Interactivity API context.
 *
 * @return {Object[]} Places with `lat` and `lng`; empty when there is none to map.
 */
function getPoints( context ) {
	if ( context.markers ) {
		return context.markers.map( ( marker ) => ( {
			lat: marker.latitude,
			lng: marker.longitude,
			label: marker.label,
			events: marker.events,
		} ) );
	}

	const { valid, lat, lng } = parseCoordinates(
		context.latitude,
		context.longitude,
	);

	return valid ? [ { lat, lng } ] : [];
}

store( 'gatherpress/venue-map', {
	callbacks: {
		init() {
			const { ref } = getElement();

			// A region swap can reuse a wrapper element that already booted;
			// mounting twice would stack a second map over the first.
			if ( ! ref || ref.dataset.gatherpressMapMounted ) {
				return;
			}

			const context = getContext();
			const points = getPoints( context );

			// No mappable coordinates — leave the server-rendered static
			// baseline in place.
			if ( ! points.length ) {
				return;
			}

			ref.dataset.gatherpressMapMounted = 'true';
			ref.hidden = false;

			if ( 'google' === context.mapPlatform ) {
				mountGoogleMap( ref, context, points );
				return;
			}

			mountLeafletMap( ref, context, points );
		},
	},
} );
