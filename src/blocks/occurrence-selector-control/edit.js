/**
 * WordPress dependencies
 */
import { useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { getTemplate } from './template';

/**
 * Edit component for the Occurrence Selector Button block.
 *
 * It holds only icons, since a button can't have links or other buttons in it.
 *
 * @since TBD
 *
 * @param {Object} props            Block edit props.
 * @param {Object} props.attributes The block's attributes.
 *
 * @return {JSX.Element} The button, which doesn't scroll in the editor.
 */
const Edit = ( { attributes } ) => {
	const { direction } = attributes;
	const blockProps = useBlockProps( {
		className: 'next' === direction ? 'gatherpress--is-next' : 'gatherpress--is-previous',
	} );
	const innerBlocksProps = useInnerBlocksProps( blockProps, {
		allowedBlocks: [ 'core/icon' ],
		renderAppender: false,
		template: getTemplate( direction ),
	} );

	return <div { ...innerBlocksProps } />;
};

export default Edit;
