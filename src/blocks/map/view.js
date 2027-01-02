/**
 * WordPress dependencies
 */
import { store, getContext, getElement } from '@wordpress/interactivity';

/**
 * GatherPress dependencies
 */
import '@gatherpress/config';

/**
 * Internal dependencies
 */
import { mountMap } from './mount';

/**
 * Map frontend mount, Interactivity API edition.
 *
 * Interactive wrappers carry `data-wp-init="callbacks.init"`, whose callback
 * runs whenever the element enters the DOM — on the initial page load *and*
 * when a client-side region swap (Query Loop enhanced pagination) inserts new
 * markup. That is the property the previous `domReady` viewScript lacked:
 * maps on page 2+ of a client-side-navigated loop never mounted (#2009).
 *
 * A map of a Query Loop's posts carries `markers` in its context and plots them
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

store( 'gatherpress/map', {
	callbacks: {
		init() {
			const { ref } = getElement();

			// A region swap can reuse a wrapper element that already booted;
			// mounting twice would stack a second map over the first.
			if ( ! ref || ref.dataset.gatherpressMapMounted ) {
				return;
			}

			const dispose = mountMap( ref, getContext() );

			// No mappable coordinates — leave the server-rendered static
			// baseline in place.
			if ( ! dispose ) {
				return;
			}

			ref.dataset.gatherpressMapMounted = 'true';
			ref.hidden = false;

			// Run when the wrapper is removed, as when pagination swaps the loop.
			return () => {
				dispose();
				delete ref.dataset.gatherpressMapMounted;
			};
		},
	},
} );
