/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	useBlockProps,
	RichText,
	InspectorControls,
} from '@wordpress/block-editor';
import { createBlock } from '@wordpress/blocks';
import { PanelBody } from '@wordpress/components';
import { dispatch, select, useSelect } from '@wordpress/data';
import { applyFilters } from '@wordpress/hooks';

/**
 * Edit Component
 *
 * @param {Object}   props                   Block properties.
 * @param {Object}   props.attributes        Block attributes.
 * @param {Function} props.setAttributes     Function to update attributes.
 * @param {string}   props.clientId          Unique ID of the block.
 * @param {Function} props.insertBlocksAfter Function to insert blocks after this block.
 * @param {boolean}  props.isSelected        Whether the block is selected.
 * @param {Object}   props.context           Block context data.
 *
 * @return {JSX.Element} The rendered edit component.
 */
const Edit = ( {
	attributes,
	setAttributes,
	clientId,
	insertBlocksAfter,
	isSelected,
	context,
} ) => {
	const { text } = attributes;
	const blockProps = useBlockProps();

	/**
	 * Filters the text a dropdown item displays in the editor canvas.
	 *
	 * A dropdown item's text can carry placeholders that only resolve at
	 * render time, which leaves the author looking at a raw token. This
	 * filter lets whatever owns a placeholder resolve it for display while
	 * the stored attribute keeps the token untouched.
	 *
	 * The item itself knows nothing about any particular placeholder. It
	 * passes its own attributes, its post context, and `select` so a handler
	 * can subscribe to its own store; the `useSelect` wrapper is what makes
	 * the result re-render once that store resolves.
	 *
	 * @since 0.36.0
	 *
	 * @param {string} text    The item's stored text, markup included.
	 * @param {Object} details Block attributes, block context, and `select`.
	 *
	 * @return {string} The text to display in the canvas.
	 */
	const displayText = useSelect(
		( selectStore ) =>
			applyFilters( 'gatherpress.dropdownItemText', text, {
				attributes,
				context,
				select: selectStore,
			} ),
		[ text, attributes, context ],
	);

	// Show the stored text while editing so the author can see and keep any
	// placeholder, and the resolved text when they step away so the item
	// reads the way viewers will see it.
	const richTextValue = isSelected ? text : displayText;

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Dropdown Item Settings', 'gatherpress' ) }>
					<p>
						{ __(
							'This item behaves like a button if the link is set to "#".',
							'gatherpress',
						) }
					</p>
				</PanelBody>
			</InspectorControls>
			<RichText
				{ ...blockProps }
				tagName="div"
				value={ richTextValue }
				onChange={ ( value ) => {
					// An item is one link around plain text.
					const { body } = new DOMParser().parseFromString( value, 'text/html' );
					const link = body.querySelector( 'a' );
					const cleanText = body.textContent.trim();
					const anchor = document.createElement( 'a' );

					anchor.setAttribute( 'href', link?.getAttribute( 'href' ) || '#' );
					[ 'rel', 'target' ].forEach( ( name ) => {
						if ( link?.getAttribute( name ) ) {
							anchor.setAttribute( name, link.getAttribute( name ) );
						}
					} );
					anchor.textContent = cleanText;

					// The metadata's name is what the List View shows. What else it holds stays.
					setAttributes( {
						text: cleanText ? anchor.outerHTML : '',
						metadata: {
							...attributes.metadata,
							name: cleanText || __( 'Dropdown Item', 'gatherpress' ),
						},
					} );
				} }
				placeholder={ __( 'Item Text…', 'gatherpress' ) }
				allowedFormats={ [ 'core/link' ] }
				onKeyDown={ ( event ) => {
					if ( 'Enter' === event.key ) {
						event.preventDefault();
						const newBlock = createBlock(
							'gatherpress/dropdown-item',
							{ text: '' },
						);
						insertBlocksAfter( [ newBlock ] );
					}

					if ( 'Backspace' === event.key && ! attributes.text ) {
						event.preventDefault();

						// Removing it selects the item before it, so the first one stays.
						if ( 0 < select( 'core/block-editor' ).getBlockIndex( clientId ) ) {
							dispatch( 'core/block-editor' ).removeBlock( clientId );
						}
					}
				} }
			/>
		</>
	);
};

export default Edit;
