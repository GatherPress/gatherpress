/**
 * External dependencies
 */
import 'leaflet/dist/leaflet.css';
import 'leaflet-gesture-handling/dist/leaflet-gesture-handling.css';

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import edit from './edit';
import metadata from './block.json';
import './style.scss';
// The block's old name, kept for one release.
import './legacy';

/**
 * Register the Map block.
 *
 * @since 0.33.0
 */
registerBlockType( metadata.name, {
	edit,
} );
