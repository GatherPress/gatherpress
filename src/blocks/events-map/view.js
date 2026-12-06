/**
 * WordPress dependencies
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * Internal dependencies
 */
import { loadLeaflet } from '../../helpers/leaflet';

/**
 * Events Map frontend mount.
 *
 * The server renders the list of events as the no-JS baseline. This adds a
 * Leaflet map with one marker per event above the list. Script module: the
 * translated strings arrive in the block's `data-wp-context` payload.
 *
 * @since TBD
 */

/**
 * Mount the map above the baseline list.
 *
 * @since TBD
 *
 * @param {HTMLElement} wrapper The block wrapper.
 * @param {Object}      context The block's Interactivity API context.
 *
 * @return {Function} Cleanup that cancels a pending mount and removes the map.
 */
function mountMap( wrapper, context ) {
	const i18n = context.i18n || {};
	let cancelled = false;
	let map = null;
	let mapEl = null;

	loadLeaflet()
		.then( ( L ) => {
			if ( cancelled || ! wrapper.isConnected ) {
				return;
			}

			const doc = wrapper.ownerDocument;
			mapEl = doc.createElement( 'div' );

			mapEl.className = 'gatherpress-events-map__map';
			mapEl.style.height = `${ context.height }px`;
			mapEl.setAttribute( 'role', 'region' );
			mapEl.setAttribute( 'aria-label', i18n.mapLabel || '' );
			wrapper.prepend( mapEl );

			map = L.map( mapEl, {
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

			L.Icon.Default.imagePath =
				( context.pluginUrl || '' ) + 'build/images/';

			L.tileLayer( context.mapTileUrl || '', {
				attribution: context.mapTileAttribution || '',
			} ).addTo( map );

			const points = context.markers.map( ( marker ) => {
				const link = doc.createElement( 'a' );

				// Text and href are set as properties, never as HTML.
				link.href = marker.url;
				link.textContent = marker.title;

				L.marker( [ marker.latitude, marker.longitude ], {
					alt: marker.title,
				} )
					.addTo( map )
					.bindPopup( link );

				return [ marker.latitude, marker.longitude ];
			} );

			if ( 1 === points.length ) {
				map.setView( points[ 0 ], 12 );
			} else {
				map.fitBounds( points, { padding: [ 30, 30 ] } );
			}

			requestAnimationFrame( () => map.invalidateSize() );
		} )
		.catch( () => {
			// Leaflet failed to load, so the list stays as the baseline.
		} );

	return () => {
		cancelled = true;
		map?.remove();
		mapEl?.remove();
	};
}

store( 'gatherpress/events-map', {
	callbacks: {
		init() {
			const { ref } = getElement();

			// A region swap can reuse a wrapper that already booted.
			if ( ! ref || ref.dataset.gatherpressMapMounted ) {
				return;
			}

			ref.dataset.gatherpressMapMounted = 'true';

			const cleanup = mountMap( ref, getContext() );

			// Runs when the wrapper leaves the DOM, so a detached map is not
			// kept alive by Leaflet's global listeners.
			return () => {
				delete ref.dataset.gatherpressMapMounted;
				cleanup();
			};
		},
	},
} );
