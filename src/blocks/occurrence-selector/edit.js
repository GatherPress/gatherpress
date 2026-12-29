/**
 * WordPress dependencies
 */
import {
	BlockContextProvider,
	BlockControls,
	InnerBlocks,
	InspectorControls,
	store as blockEditorStore,
	useBlockProps,
} from '@wordpress/block-editor';
import { createBlocksFromInnerBlocksTemplate } from '@wordpress/blocks';
import { Notice, PanelBody, RangeControl, ToggleControl, ToolbarButton, ToolbarGroup } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import PatternPicker, { PatternChooserModal } from '../../components/PatternPicker';
import { getConfig } from '../../helpers/config';
import { DISABLED_FIELD_OPACITY, findEventPostById } from '../../helpers/event';
import { useOnReplace, useRestRecords } from '../../helpers/rest';
import { PATTERNS } from './patterns';

/**
 * The most occurrences the block lists, as the server sends it from `Nearby::MAX_COUNT`.
 *
 * @since TBD
 *
 * @return {number} The number of occurrences.
 */
const maxOccurrences = () => getConfig( 'occurrenceMaxCount', 50 );

/**
 * Edit component for the Occurrence Selector block.
 *
 * Loads the occurrences the site lists and hands them to the Occurrence Template in it,
 * which shows them. A block without inner blocks offers patterns to start from.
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
	const { numberOfOccurrences, includePast } = attributes;
	const override = attributes.postId || null;
	const postId = override ?? context?.postId ?? null;
	const occurrence = context?.[ 'gatherpress/occurrence' ];
	const recurrenceId = occurrence?.post_id === postId ? occurrence?.recurrence_id : undefined;

	const { postType, isEvent, modified, isEmpty } = useSelect(
		( select ) => {
			const core = select( coreStore );
			const type = override ? findEventPostById( select, override )?.type : context?.postType;
			const supportsOccurrences = !! type && !! core.getPostType( type )?.supports?.[ 'gatherpress-event-date' ];

			return {
				postType: type,
				isEvent: supportsOccurrences && !! postId,
				modified: supportsOccurrences && postId
					? core.getEntityRecord( 'postType', type, postId )?.modified
					: undefined,
				isEmpty: 0 === select( blockEditorStore ).getBlockCount( clientId ),
			};
		},
		[ override, postId, context?.postType, clientId ],
	);

	const path = isEvent
		? addQueryArgs( '/gatherpress/v1/event/nearby-occurrences', {
			post_id: postId,
			recurrence_id: recurrenceId,
			count: numberOfOccurrences,
			include_past: includePast,
		} )
		: null;
	const { records: loaded, failed, refetch } = useRestRecords( path );
	const [ previous, setPrevious ] = useState( null );

	useEffect( () => {
		if ( loaded ) {
			setPrevious( { postId, records: loaded } );
		}
	}, [ loaded, postId ] );

	// While a changed setting loads, the event's occurrences so far stay, rather than flash sample rows.
	const records = loaded ?? ( isEvent && previous?.postId === postId ? previous.records : null );

	// A save can change the repeat schedule.
	useOnReplace( modified, refetch );

	const innerContext = useMemo(
		() => ( { 'gatherpress/nearbyOccurrences': records ? { ...records, postId, postType } : undefined } ),
		[ postId, postType, records ],
	);
	const [ isChooserOpen, setIsChooserOpen ] = useState( false );
	const { replaceInnerBlocks } = useDispatch( blockEditorStore );
	const pickPattern = ( { template } ) => {
		replaceInnerBlocks( clientId, createBlocksFromInnerBlocksTemplate( template ) );
	};
	const doesNotRepeat = isEvent && !! records && ! failed && ! records.active;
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
								'This event does not repeat, so this block shows nothing on the site. After changing the repeat schedule, save the event to see its occurrences here.',
								'gatherpress',
							) }
						</Notice>
					) }
					{ failed && (
						<Notice status="error" isDismissible={ false }>
							{ __( 'The occurrences could not be loaded.', 'gatherpress' ) }
						</Notice>
					) }
					<RangeControl
						__next40pxDefaultSize
						label={ __( 'Number of occurrences', 'gatherpress' ) }
						help={ __( 'The occurrence being viewed and the ones nearest to it.', 'gatherpress' ) }
						value={ numberOfOccurrences }
						min={ 1 }
						max={ maxOccurrences() }
						onChange={ ( value ) => setAttributes( { numberOfOccurrences: value } ) }
					/>
					<ToggleControl
						label={ __( 'Include past occurrences', 'gatherpress' ) }
						help={ __( 'The occurrence being viewed always shows, even when it has passed.', 'gatherpress' ) }
						checked={ includePast }
						onChange={ ( value ) => setAttributes( { includePast: value } ) }
					/>
				</PanelBody>
			</InspectorControls>
			{ ! isEmpty && (
				<BlockControls>
					<ToolbarGroup>
						<ToolbarButton
							text={ __( 'Choose pattern', 'gatherpress' ) }
							onClick={ () => setIsChooserOpen( true ) }
						/>
					</ToolbarGroup>
				</BlockControls>
			) }
			<nav { ...blockProps } aria-label={ __( 'Occurrences', 'gatherpress' ) }>
				<BlockContextProvider value={ innerContext }>
					{ isChooserOpen && (
						<PatternChooserModal
							patterns={ PATTERNS }
							onPick={ pickPattern }
							onClose={ () => setIsChooserOpen( false ) }
						/>
					) }
					{ isEmpty ? (
						<PatternPicker
							label={ __( 'Occurrence Selector', 'gatherpress' ) }
							icon="calendar-alt"
							instructions={ __( 'Choose a pattern for the occurrences.', 'gatherpress' ) }
							patterns={ PATTERNS }
							showStartBlank={ false }
							onPick={ pickPattern }
						/>
					) : (
						<InnerBlocks />
					) }
				</BlockContextProvider>
			</nav>
		</>
	);
};

export default Edit;
