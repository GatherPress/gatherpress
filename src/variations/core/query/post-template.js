/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * WordPress dependencies
 */
import {
	BlockControls,
	BlockContextProvider,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- What core's Post Template previews its rows with.
	__experimentalUseBlockPreview as useBlockPreview,
	useBlockProps,
	useInnerBlocksProps,
	store as blockEditorStore,
} from '@wordpress/block-editor';
import { Spinner, ToolbarGroup } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { memo, useMemo, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __, _x } from '@wordpress/i18n';
import { grid, list } from '@wordpress/icons';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { getRestPath, recordsSignature, useOnReplace, useRestRecords } from '../../../helpers/rest';
import { buildEventOccurrencesArgs, buildRows, editableRowKey, listsEventOccurrences } from './post-template-utils';

/**
 * An empty list that keeps its identity between renders.
 *
 * @since TBD
 */
const EMPTY_ARRAY = [];

/**
 * The template's blocks stack inside each row, whatever the rows' layout.
 *
 * @since TBD
 */
const INNER_BLOCKS_LAYOUT = { type: 'default' };

/**
 * The editable row.
 *
 * @since TBD
 *
 * @param {Object} props           Component props.
 * @param {string} props.classList The row's classes.
 *
 * @return {JSX.Element} The row.
 */
function InnerRow( { classList } ) {
	const innerBlocksProps = useInnerBlocksProps(
		{ className: clsx( 'wp-block-post', classList ) },
		{ __unstableDisableLayoutClassNames: true, layout: INNER_BLOCKS_LAYOUT },
	);

	return <li { ...innerBlocksProps } />;
}

/**
 * A row's preview, which becomes the editable row when clicked.
 *
 * @since TBD
 *
 * @param {Object}   props           Component props.
 * @param {Array}    props.blocks    The template's blocks.
 * @param {string}   props.rowId     The row's key.
 * @param {string}   props.classList The row's classes.
 * @param {boolean}  props.isHidden  Whether the row is the editable one.
 * @param {Function} props.onSelect  Makes the row the editable one.
 *
 * @return {JSX.Element} The preview.
 */
function RowPreview( { blocks, rowId, classList, isHidden, onSelect } ) {
	const previewProps = useBlockPreview( {
		blocks,
		props: { className: clsx( 'wp-block-post', classList ) },
	} );
	const select = () => onSelect( rowId );

	return (
		<li
			{ ...previewProps }
			tabIndex={ 0 }
			// eslint-disable-next-line jsx-a11y/no-noninteractive-element-to-interactive-role
			role="button"
			onClick={ select }
			onKeyPress={ select }
			style={ { display: isHidden ? 'none' : undefined } }
		/>
	);
}

const MemoizedRowPreview = memo( RowPreview );

/**
 * Core's Post Template in the editor, with a row for each occurrence of a repeating event, as the site lists them.
 *
 * Each row gives its blocks the occurrence through the `gatherpress/occurrence` context, with what the occurrence
 * sets for itself, so every row shows what the site shows for its occurrence.
 *
 * @since TBD
 *
 * @param {Object}   props                            Block edit props.
 * @param {string}   props.clientId                   The block's client ID.
 * @param {Object}   props.context                    The block's context.
 * @param {Object}   props.attributes                 The block's attributes.
 * @param {Function} props.setAttributes              Updates the block's attributes.
 * @param {string}   props.__unstableLayoutClassNames The layout classes.
 *
 * @return {JSX.Element} The rows.
 */
function EventOccurrencesTemplate( {
	clientId,
	context,
	attributes,
	setAttributes,
	__unstableLayoutClassNames: layoutClassNames,
} ) {
	const query = context.query;
	const postType = context.previewPostType || query.postType || 'post';
	const { restPath, taxonomies, blocks } = useSelect(
		( select ) => ( {
			restPath: getRestPath( select( coreStore ).getPostType( postType ) ),
			taxonomies: query.taxQuery
				? select( coreStore ).getTaxonomies( { type: postType, per_page: -1, context: 'view' } ) ?? EMPTY_ARRAY
				: EMPTY_ARRAY,
			blocks: select( blockEditorStore ).getBlocks( clientId ),
		} ),
		[ postType, query.taxQuery, clientId ],
	);
	const path = restPath ? addQueryArgs( restPath, buildEventOccurrencesArgs( query, context.postId, taxonomies ) ) : null;
	const { records: posts, failed, refetch } = useRestRecords( path );
	const [ activeRow, setActiveRow ] = useState();
	const idsKey = [ ...new Set( ( posts ?? EMPTY_ARRAY ).map( ( post ) => post.id ) ) ].join( ',' );
	// Keyed by the IDs, so the same events keep the same query, and the store the same result.
	const include = useMemo( () => {
		const ids = idsKey ? idsKey.split( ',' ).map( Number ) : EMPTY_ARRAY;

		return ids.length ? { include: ids, per_page: ids.length } : null;
	}, [ idsKey ] );

	// Loads the rows' events into the editor's store at once, as core's Post Template does, for the blocks in each row.
	const saved = useSelect(
		( select ) => include && recordsSignature( select( coreStore ).getEntityRecords( 'postType', postType, include ) ),
		[ include, postType ],
	);

	// Saving one of the events, such as its repeat schedule, changes its modified time, so the rows are fetched
	// again. An event that a save adds to or drops from the list shows after a reload.
	useOnReplace( saved, refetch );
	const rows = useMemo( () => buildRows( posts ?? EMPTY_ARRAY ), [ posts ] );
	const { type: layoutType, columnCount = 3, minimumColumnWidth } = attributes.layout || {};
	const blockProps = useBlockProps( {
		className: clsx( layoutClassNames, {
			[ `columns-${ columnCount }` ]: 'grid' === layoutType && columnCount,
			'has-native-responsive-grid': 'grid' === layoutType && columnCount && minimumColumnWidth,
		} ),
	} );

	if ( ! posts ) {
		return (
			<p { ...blockProps }>
				<Spinner />
			</p>
		);
	}

	if ( failed ) {
		return <p { ...blockProps }>{ __( 'The events could not be loaded.', 'gatherpress' ) }</p>;
	}

	if ( ! posts.length ) {
		return <p { ...blockProps }>{ __( 'No results found.', 'gatherpress' ) }</p>;
	}

	const editable = editableRowKey( rows, activeRow );
	const setLayout = ( layout ) => setAttributes( { layout: { ...attributes.layout, ...layout } } );
	const layoutControls = [
		{
			icon: list,
			title: _x( 'List view', 'Post template block display setting', 'gatherpress' ),
			onClick: () => setLayout( { type: 'default' } ),
			isActive: 'default' === layoutType || 'constrained' === layoutType,
		},
		{
			icon: grid,
			title: _x( 'Grid view', 'Post template block display setting', 'gatherpress' ),
			onClick: () => setLayout( { type: 'grid', columnCount } ),
			isActive: 'grid' === layoutType,
		},
	];

	return (
		<>
			<BlockControls>
				<ToolbarGroup controls={ layoutControls } />
			</BlockControls>
			<ul { ...blockProps }>
				{ rows.map( ( row ) => (
					<BlockContextProvider key={ row.key } value={ row.context }>
						{ row.key === editable ? <InnerRow classList={ row.context.classList } /> : null }
						<MemoizedRowPreview
							blocks={ blocks }
							rowId={ row.key }
							classList={ row.context.classList }
							isHidden={ row.key === editable }
							onSelect={ setActiveRow }
						/>
					</BlockContextProvider>
				) ) }
			</ul>
		</>
	);
}

/**
 * Shows an Event Query's Post Template with a row for each occurrence.
 *
 * Replaces the block's edit rather than its place in `editor.BlockEdit`, so the block-support controls and
 * other plugins' filters still wrap it.
 *
 * @since TBD
 *
 * @param {Object} settings The block's settings.
 * @param {string} name     The block's name.
 *
 * @return {Object} The settings.
 */
function withEventOccurrences( settings, name ) {
	if ( 'core/post-template' !== name ) {
		return settings;
	}

	const CoreEdit = settings.edit;

	/**
	 * Picks the edit for a Post Template: a row per occurrence in an Event Query, core's anywhere else.
	 *
	 * @since TBD
	 *
	 * @param {Object} props Block edit props.
	 *
	 * @return {JSX.Element} The edit.
	 */
	function PostTemplateEdit( props ) {
		const query = props.context?.query;
		const postType = props.context?.previewPostType || query?.postType || 'post';
		const { namespace, isEventType } = useSelect(
			( select ) => {
				const editor = select( blockEditorStore );
				const [ queryId ] = editor.getBlockParentsByBlockName( props.clientId, 'core/query', true );

				return {
					namespace: queryId ? editor.getBlockAttributes( queryId )?.namespace : undefined,
					isEventType: Boolean( select( coreStore ).getPostType( postType )?.supports?.[ 'gatherpress-event-date' ] ),
				};
			},
			[ props.clientId, postType ],
		);

		return listsEventOccurrences( query, namespace, isEventType ) ? (
			<EventOccurrencesTemplate { ...props } />
		) : (
			<CoreEdit { ...props } />
		);
	}

	return { ...settings, edit: PostTemplateEdit };
}

addFilter( 'blocks.registerBlockType', 'gatherpress/event-query-occurrences', withEventOccurrences );
