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
 * Register the Venue Map block.
 *
 * @since 0.33.0
 */
registerBlockType( metadata.name, {
	edit,
} );

// The name the map goes by directly inside a Query Loop.
registerBlockVariation( metadata.name, {
	name: 'query-events',
	title: __( 'Event Map', 'gatherpress' ),
	description: __(
		'Show the events of a Query Loop on one map.',
		'gatherpress',
	),
	attributes: { showQueryEvents: true },
	isActive: [ 'showQueryEvents' ],
} );
