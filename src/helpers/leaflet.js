/**
 * Memoized Leaflet loader.
 *
 * The library and the gesture-handling plugin load once per page no matter
 * how many maps mount, across every block that shares this module.
 * `addInitHook` mutates Leaflet globally, so running the loader once also
 * keeps the gesture handler from being registered repeatedly.
 *
 * Only JavaScript loads here. Webpack's async CSS chunk loading does not
 * work under ESM module output, so the Leaflet styles and marker images
 * ship as the `leaflet_style` build entry, enqueued server-side by the
 * blocks' render.php files.
 *
 * @since TBD
 *
 * @type {Promise<Object>|null}
 */
let leafletPromise = null;

/**
 * Load Leaflet and the gesture-handling plugin.
 *
 * @since TBD
 *
 * @return {Promise<Object>} Resolves with the Leaflet namespace.
 */
export function loadLeaflet() {
	if ( ! leafletPromise ) {
		leafletPromise = ( async () => {
			const { default: L } = await import( 'leaflet' );

			const gesture = await import( 'leaflet-gesture-handling' );

			// Add gesture handling to Leaflet. Under ESM module output the
			// plugin's UMD wrapper does not attach itself to the imported
			// Leaflet instance, so read the handler from the module's own
			// exports rather than from `L`.
			L.Map.addInitHook(
				'addHandler',
				'gestureHandling',
				gesture.GestureHandling || gesture.default || L.GestureHandling,
			);

			return L;
		} )().catch( ( error ) => {
			// A failed download isn't kept, so a later map tries again.
			leafletPromise = null;

			throw error;
		} );
	}

	return leafletPromise;
}
