/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Edit component for the Occurrence Selector Button block.
 *
 * @since TBD
 *
 * @param {Object} props            Block edit props.
 * @param {Object} props.attributes The block's attributes.
 *
 * @return {JSX.Element} The button, which doesn't scroll in the editor.
 */
const Edit = ( { attributes } ) => {
	const isNext = 'next' === attributes.direction;
	const blockProps = useBlockProps( {
		className: isNext ? 'gatherpress--is-next' : 'gatherpress--is-previous',
	} );

	return (
		<div { ...blockProps }>
			<span aria-hidden="true">{ isNext ? '›' : '‹' }</span>
		</div>
	);
};

export default Edit;
