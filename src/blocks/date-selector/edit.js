/**
 * External dependencies
 */
import clsx from 'clsx';

/**
 * WordPress dependencies
 */
import {
	BlockContextProvider,
	InspectorControls,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis -- What core's Post Template previews its rows with.
	__experimentalUseBlockPreview as useBlockPreview,
	store as blockEditorStore,
	useBlockProps,
	useInnerBlocksProps,
} from '@wordpress/block-editor';
import { Notice, PanelBody, RangeControl, ToggleControl } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { memo, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { DISABLED_FIELD_OPACITY, findEventPostById } from '../../helpers/event';
import { useOnReplace, useRestRecords } from '../../helpers/rest';
import { TEMPLATE } from './template';

/**
 * The most dates the block lists, as `Nearby_Dates::MAX_COUNT` on the server.
 *
 * @since TBD
 *
 * @type {number}
 */
const MAX_DATES = 50;

/**
 * The date whose blocks are edited.
 *
 * @since TBD
 *
 * @param {Object} props           Component props.
 * @param {string} props.className The item's classes.
 *
 * @return {JSX.Element} The list item.
 */
function EditableDate( { className } ) {
	const innerBlocksProps = useInnerBlocksProps( { className }, { template: TEMPLATE } );

	return <li { ...innerBlocksProps } />;
}

/**
 * A date that previews the template.
 *
 * @since TBD
 *
 * @param {Object} props           Component props.
 * @param {Array}  props.blocks    The template's blocks.
 * @param {string} props.className The item's classes.
 *
 * @return {JSX.Element} The list item.
 */
const DatePreview = memo( function DatePreviewComponent( { blocks, className } ) {
	const previewProps = useBlockPreview( { blocks, props: { className } } );

	return <li { ...previewProps } />;
} );

/**
 * Edit component for the Date Selector block.
 *
 * Shows the dates the site lists, with the template edited in the active
 * one. Without a repeating event, as in a template, only the template shows.
 *
 * @since TBD
 *
 * @param {Object}   props               Block edit props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Updates the block's attributes.
 * @param {Object}   props.context       The block's context.
 * @param {string}   props.clientId      The block's client ID.
 *
 * @return {JSX.Element} The block in the editor.
 */
const Edit = ( { attributes, setAttributes, context, clientId } ) => {
	const { numberOfDates, includePast } = attributes;
	const override = attributes.postId || null;
	const postId = override ?? context?.postId ?? null;
	const occurrence = context?.[ 'gatherpress/occurrence' ];
	const recurrenceId = occurrence?.post_id === postId ? occurrence?.recurrence_id : undefined;

	const { postType, isEvent, modified, blocks } = useSelect(
		( select ) => {
			const core = select( coreStore );
			const type = override ? findEventPostById( select, override )?.type : context?.postType;
			const supportsDates = !! type && !! core.getPostType( type )?.supports?.[ 'gatherpress-event-date' ];

			return {
				postType: type,
				isEvent: supportsDates && !! postId,
				modified: supportsDates && postId
					? core.getEntityRecord( 'postType', type, postId )?.modified
					: undefined,
				blocks: select( blockEditorStore ).getBlocks( clientId ),
			};
		},
		[ override, postId, context?.postType, clientId ],
	);

	const path = isEvent
		? addQueryArgs( '/gatherpress/v1/event/nearby-dates', {
			post_id: postId,
			recurrence_id: recurrenceId,
			count: numberOfDates,
			include_past: includePast,
		} )
		: null;
	const { records, failed, refetch } = useRestRecords( path );

	// A save can change the repeat schedule.
	useOnReplace( modified, refetch );

	const activeId = records?.active;
	const rows = useMemo(
		() => ( records?.dates ?? [] ).map( ( date ) => ( {
			key: `${ date.recurrence_id }:${ date.timezone }`,
			isActive: date.recurrence_id === activeId,
			context: { postId, postType, 'gatherpress/occurrence': { ...date, post_id: postId } },
		} ) ),
		[ records, activeId, postId, postType ],
	);
	const doesNotRepeat = isEvent && !! records && ! failed && ! activeId;
	const blockProps = useBlockProps( {
		style: { opacity: doesNotRepeat ? DISABLED_FIELD_OPACITY : undefined },
	} );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
					{ doesNotRepeat && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'This event does not repeat, so this block shows nothing on the site. After changing the repeat schedule, save the event to see its dates here.',
								'gatherpress',
							) }
						</Notice>
					) }
					{ failed && (
						<Notice status="error" isDismissible={ false }>
							{ __( 'The dates could not be loaded.', 'gatherpress' ) }
						</Notice>
					) }
					<RangeControl
						__next40pxDefaultSize
						label={ __( 'Number of dates', 'gatherpress' ) }
						help={ __( 'The date being viewed and the ones nearest to it.', 'gatherpress' ) }
						value={ numberOfDates }
						min={ 1 }
						max={ MAX_DATES }
						onChange={ ( value ) => setAttributes( { numberOfDates: value } ) }
					/>
					<ToggleControl
						label={ __( 'Include past dates', 'gatherpress' ) }
						help={ __( 'The date being viewed always shows, even when it has passed.', 'gatherpress' ) }
						checked={ includePast }
						onChange={ ( value ) => setAttributes( { includePast: value } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<nav { ...blockProps } aria-label={ __( 'Event dates', 'gatherpress' ) }>
				<ul className="gatherpress-date-selector__list">
					{ rows.length ? (
						rows.map( ( row ) => {
							const className = clsx( 'gatherpress-date-selector__date', {
								'gatherpress--is-active': row.isActive,
							} );

							return (
								<BlockContextProvider key={ row.key } value={ row.context }>
									{ row.isActive ? (
										<EditableDate className={ className } />
									) : (
										<DatePreview blocks={ blocks } className={ className } />
									) }
								</BlockContextProvider>
							);
						} )
					) : (
						<EditableDate className="gatherpress-date-selector__date" />
					) }
				</ul>
			</nav>
		</>
	);
};

export default Edit;
