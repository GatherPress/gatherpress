/**
 * The block's old name, kept for one release. Remove in 0.39.0, with
 * `includes/core/classes/legacy/class-venue-map.php`.
 */

/**
 * WordPress dependencies
 */
import { store as blockEditorStore } from '@wordpress/block-editor';
import { createBlock, registerBlockType } from '@wordpress/blocks';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from './edit';
import metadata from './block.json';

/**
 * Edit component of the old Venue Map block: turns it into the Map block.
 *
 * Where the editor doesn't allow that, as in a preview or a locked template,
 * the block stays as it is and shows the map as the Map block does.
 *
 * @since TBD
 *
 * @param {Object} props            Component properties.
 * @param {string} props.clientId   The block's client ID.
 * @param {Object} props.attributes The block's attributes.
 *
 * @return {JSX.Element} The map.
 */
export const LegacyEdit = ( props ) => {
	const { clientId, attributes } = props;
	const { replaceBlocks, __unstableMarkNextChangeAsNotPersistent } =
		useDispatch( blockEditorStore );
	const canReplace = useSelect(
		( select ) => {
			const { canInsertBlockType, getBlockRootClientId } =
				select( blockEditorStore );

			return canInsertBlockType(
				metadata.name,
				getBlockRootClientId( clientId ),
			);
		},
		[ clientId ],
	);

	useEffect( () => {
		if ( ! canReplace ) {
			return;
		}

		// Not an edit of its own, so it adds no undo step.
		__unstableMarkNextChangeAsNotPersistent?.();
		replaceBlocks( clientId, createBlock( metadata.name, attributes ) );
	}, [ canReplace ] ); // eslint-disable-line react-hooks/exhaustive-deps

	return <Edit { ...props } />;
};

// The rest of the block, including attributes with the site's map defaults and
// the hidden inserter entry, comes from its server registration.
registerBlockType( 'gatherpress/venue-map', {
	edit: LegacyEdit,
	save: () => null,
} );
