/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * WordPress dependencies
 */
import {
	BlockContextProvider,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- What core's Post Template previews its rows with.
	__experimentalUseBlockPreview as useBlockPreview,
	store as blockEditorStore,
	useBlockProps,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { memo, useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { TEMPLATE } from './template';

/**
 * Rows to show without occurrences, as in a template of all events, so the layout can still be seen.
 *
 * @since TBD
 *
 * @type {Array<Object>}
 */
const PLACEHOLDER_ROWS = [ 0, 1, 2 ].map( ( key ) => ( { key, isActive: 0 === key, context: {} } ) );

/**
 * Keeps the classes that style a block, and drops the ones the editor marks the selected block with.
 *
 * @since TBD
 *
 * @param {string} className The block's classes in the editor.
 *
 * @return {string} The classes for a preview of it.
 */
export const getPreviewClassName = ( className ) =>
	className
		.split( ' ' )
		.filter( ( name ) => name.startsWith( 'is-style-' ) || ! /^(block-editor-|is-|has-child-)/.test( name ) )
		.join( ' ' );

/**
 * The occurrence whose blocks are edited.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.blockProps The block's props.
 *
 * @return {JSX.Element} The occurrence.
 */
function EditableOccurrence( { blockProps } ) {
	return <div { ...useInnerBlocksProps( blockProps, { template: TEMPLATE } ) } />;
}

/**
 * An occurrence that previews the template.
 *
 * @since TBD
 *
 * @param {Object} props           Component props.
 * @param {Array}  props.blocks    The template's blocks.
 * @param {string} props.className The occurrence's classes.
 * @param {Object} props.style     The occurrence's styles.
 *
 * @return {JSX.Element} The occurrence.
 */
const OccurrencePreview = memo( function OccurrencePreviewComponent( { blocks, className, style } ) {
	return <div { ...useBlockPreview( { blocks, props: { className, style } } ) } />;
} );

/**
 * Edit component for the Occurrence Template block.
 *
 * Shows its blocks once for each occurrence, edited in the one being viewed. The
 * occurrences have no wrapper, as on the site, so the Group around them lays them out.
 *
 * @since TBD
 *
 * @param {Object} props          Block edit props.
 * @param {Object} props.context  The block's context.
 * @param {string} props.clientId The block's client ID.
 *
 * @return {JSX.Element} The occurrences.
 */
const Edit = ( { context, clientId } ) => {
	const nearbyOccurrences = context[ 'gatherpress/nearbyOccurrences' ];
	const blocks = useSelect( ( select ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	const blockProps = useBlockProps();
	const rows = useMemo(
		() =>
			nearbyOccurrences?.occurrences?.length
				? nearbyOccurrences.occurrences.map( ( occurrence ) => ( {
					key: `${ occurrence.recurrence_id }:${ occurrence.timezone }`,
					isActive: occurrence.recurrence_id === nearbyOccurrences.active,
					context: {
						postId: nearbyOccurrences.postId,
						postType: nearbyOccurrences.postType,
						'gatherpress/occurrence': { ...occurrence, post_id: nearbyOccurrences.postId },
					},
				} ) )
				: PLACEHOLDER_ROWS,
		[ nearbyOccurrences ],
	);

	return rows.map( ( row ) => (
		<BlockContextProvider key={ row.key } value={ row.context }>
			{ row.isActive ? (
				<EditableOccurrence
					blockProps={ { ...blockProps, className: clsx( blockProps.className, 'gatherpress--is-active' ) } }
				/>
			) : (
				<OccurrencePreview
					blocks={ blocks }
					className={ getPreviewClassName( blockProps.className ) }
					style={ blockProps.style }
				/>
			) }
		</BlockContextProvider>
	) );
};

export default Edit;
