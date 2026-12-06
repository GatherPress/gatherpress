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

/**
 * Register the Events Map block.
 *
 * @since TBD
 */
registerBlockType( metadata.name, {
	edit,
} );
