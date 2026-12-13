/**
 * The block's old name, kept for one release. Remove in 0.39.0, with
 * `includes/core/classes/legacy/class-venue-map.php`.
 */

/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { createBlock, registerBlockType } from '@wordpress/blocks';
import { useDispatch } from '@wordpress/data';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import metadata from './block.json';

/**
 * Edit component of the old Venue Map block: turns it into the Map block.
 *
 * @since TBD
 *
 * @param {Object} props            Component properties.
 * @param {string} props.clientId   The block's client ID.
 * @param {Object} props.attributes The block's attributes.
 *
 * @return {null} Nothing, as the block is replaced right away.
 */
export const LegacyEdit = ( { clientId, attributes } ) => {
	const { replaceBlocks, __unstableMarkNextChangeAsNotPersistent } =
		useDispatch( blockEditorStore );

	useEffect( () => {
		// Not an edit of its own, so it adds no undo step.
		__unstableMarkNextChangeAsNotPersistent?.();
		replaceBlocks( clientId, createBlock( metadata.name, attributes ) );
	}, [] ); // eslint-disable-line react-hooks/exhaustive-deps

	return null;
};

registerBlockType( 'gatherpress/venue-map', {
	title: metadata.title,
	category: metadata.category,
	attributes: metadata.attributes,
	supports: { ...metadata.supports, inserter: false },
	edit: LegacyEdit,
	save: () => null,
} );
