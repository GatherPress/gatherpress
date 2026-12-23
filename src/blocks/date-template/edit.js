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
 * Rows to show without dates, as in a template of all events, so the layout can still be seen.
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
 * The date whose blocks are edited.
 *
 * @since TBD
 *
 * @param {Object} props            Component props.
 * @param {Object} props.blockProps The block's props.
 *
 * @return {JSX.Element} The date.
 */
function EditableDate( { blockProps } ) {
	return <div { ...useInnerBlocksProps( blockProps, { template: TEMPLATE } ) } />;
}

/**
 * A date that previews the template.
 *
 * @since TBD
 *
 * @param {Object} props           Component props.
 * @param {Array}  props.blocks    The template's blocks.
 * @param {string} props.className The date's classes.
 * @param {Object} props.style     The date's styles.
 *
 * @return {JSX.Element} The date.
 */
const DatePreview = memo( function DatePreviewComponent( { blocks, className, style } ) {
	return <div { ...useBlockPreview( { blocks, props: { className, style } } ) } />;
} );

/**
 * Edit component for the Date Template block.
 *
 * Shows its blocks once for each date, edited in the one being viewed. The
 * dates have no wrapper, as on the site, so the Group around them lays them out.
 *
 * @since TBD
 *
 * @param {Object} props          Block edit props.
 * @param {Object} props.context  The block's context.
 * @param {string} props.clientId The block's client ID.
 *
 * @return {JSX.Element} The dates.
 */
const Edit = ( { context, clientId } ) => {
	const eventDates = context[ 'gatherpress/eventDates' ];
	const blocks = useSelect( ( select ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	const blockProps = useBlockProps();
	const rows = useMemo(
		() =>
			eventDates?.dates?.length
				? eventDates.dates.map( ( date ) => ( {
					key: `${ date.recurrence_id }:${ date.timezone }`,
					isActive: date.recurrence_id === eventDates.active,
					context: {
						postId: eventDates.postId,
						postType: eventDates.postType,
						'gatherpress/occurrence': { ...date, post_id: eventDates.postId },
					},
				} ) )
				: PLACEHOLDER_ROWS,
		[ eventDates ],
	);

	return rows.map( ( row ) => (
		<BlockContextProvider key={ row.key } value={ row.context }>
			{ row.isActive ? (
				<EditableDate
					blockProps={ { ...blockProps, className: clsx( blockProps.className, 'gatherpress--is-active' ) } }
				/>
			) : (
				<DatePreview
					blocks={ blocks }
					className={ getPreviewClassName( blockProps.className ) }
					style={ blockProps.style }
				/>
			) }
		</BlockContextProvider>
	) );
};

export default Edit;
