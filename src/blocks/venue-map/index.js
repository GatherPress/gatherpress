/**
 * External dependencies
 */
import 'leaflet/dist/leaflet.css';
import 'leaflet-gesture-handling/dist/leaflet-gesture-handling.css';

/**
 * WordPress dependencies
 */
import { registerBlockType, registerBlockVariation } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';
import './style.scss';

/**
 * Register the Map block.
 *
 * @since 0.33.0
 */
registerBlockType( metadata.name, {
	edit,
} );

// The map is named after what it shows, which follows from where it sits: in
// a Venue block it maps the venue, directly in a Query Loop the loop's events.
// The variations only name it, so the inserter offers the one Map block.
registerBlockVariation( metadata.name, {
	name: 'venue',
	title: __( 'Venue Map', 'gatherpress' ),
	description: __( 'Display a map for the venue location.', 'gatherpress' ),
	attributes: { showQueryEvents: false },
	isActive: [ 'showQueryEvents' ],
	scope: [ 'block' ],
} );

registerBlockVariation( metadata.name, {
	name: 'query-events',
	title: __( 'Event Map', 'gatherpress' ),
	description: __(
		'Show the events of a Query Loop on one map.',
		'gatherpress',
	),
	attributes: { showQueryEvents: true },
	isActive: [ 'showQueryEvents' ],
	scope: [ 'block' ],
} );
