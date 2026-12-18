/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl, Spinner } from '@wordpress/components';
import { useState, useEffect } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getDateOverride } from '../../helpers/date-override';
import {
	hasValidEventId,
	DISABLED_FIELD_OPACITY,
	getEventMeta,
	getRsvpResponsesPath,
	getShownDate,
	usePostTypeSupports,
	isRsvpEnabledForEvent,
} from '../../helpers/event';
import { isInFSETemplate } from '../../helpers/editor';
import { getFromSettings } from '../../helpers/editor-settings';

/**
 * Fetch RSVP responses from the API.
 *
 * @since TBD Takes the date.
 *
 * @param {number}      postId The post ID for which to fetch RSVP responses.
 * @param {string|null} date   The date's recurrence ID, or null for the event's usual date.
 *
 * @return {Promise<Object>} The RSVP responses data.
 */
async function fetchRsvpResponses( postId, date ) {
	return apiFetch( {
		path: getRsvpResponsesPath( postId, date ),
	} );
}

/**
 * Edit component for the GatherPress RSVP Count block.
 *
 * Renders a count display with configurable status type and labels.
 *
 * @param {Object}   root0               - The props object.
 * @param {Object}   root0.attributes    - Block attributes.
 * @param {Function} root0.setAttributes - Function to update block attributes.
 * @param {Object}   root0.context       - Block context data.
 * @since 0.34.0
 * @since TBD In a list of each date, reads the RSVP settings a date sets for itself.
 * @since TBD Shows the RSVPs of a Query Loop row's date, and in one date's editor, that date's.
 *
 * @return {JSX.Element} The rendered edit interface.
 */
const Edit = ( { attributes, setAttributes, context } ) => {
	const { status, singularLabel, pluralLabel } = attributes;

	const [ responses, setResponses ] = useState( null );
	const [ loading, setLoading ] = useState( true );

	// Check if we're inside a query loop.
	const isDescendentOfQueryLoop = Number.isFinite( context?.queryId );

	// Check if context post type supports RSVP.
	// `usePostTypeSupports` is reactive so the block re-renders the moment the
	// post-type definition resolves; the non-reactive variant would miss it
	// and leave the block permanently dimmed in Query Loops.
	const isEventContext = usePostTypeSupports( 'gatherpress-rsvp', context?.postType );
	const hasExplicitOverride = !! attributes?.postId;

	// Only use postId if context is an event or have an explicit override.
	const postId =
		( attributes?.postId || null ) ??
		( isEventContext ? context?.postId : null ) ??
		null;

	// Subscribe to event data to trigger re-renders when data loads.
	// This ensures hasValidEventId works correctly after async data fetch.
	// Only subscribe if we have a valid postId from event context or an
	// explicit override.
	// A row of a list of each date may have its own RSVP settings, in its date's override.
	const ownMeta = getDateOverride( context, postId )?.meta;
	const occurrence = context?.[ 'gatherpress/occurrence' ];

	const { enableRsvp } = useSelect(
		( select ) => {
			if ( postId && ( hasExplicitOverride || isDescendentOfQueryLoop || isEventContext ) ) {
				return getEventMeta( select, postId, attributes, ownMeta, occurrence );
			}
			return { enableRsvp: true };
		},
		[ postId, attributes, hasExplicitOverride, isDescendentOfQueryLoop, isEventContext, ownMeta, occurrence ],
	);

	// Check if block has a valid event connection. An explicit override
	// (`attributes.postId`) is a third valid path alongside Query Loop and
	// event-supporting host: it targets a specific event post regardless of
	// the host's post type. Wrap in `useSelect` so the gate re-evaluates when
	// the override target's entity record loads.
	const isValidEvent = useSelect(
		( select ) =>
			( hasExplicitOverride || isDescendentOfQueryLoop || isEventContext ) &&
			hasValidEventId( select, postId, context?.postType ),
		[
			postId,
			context?.postType,
			hasExplicitOverride,
			isDescendentOfQueryLoop,
			isEventContext,
		],
	);

	const rsvpMode = getFromSettings( 'rsvpMode' ) ?? 'enabled';

	const blockProps = useBlockProps( {
		style: {
			opacity:
				isInFSETemplate() ||
				( isValidEvent && isRsvpEnabledForEvent( rsvpMode, enableRsvp ) )
					? 1
					: DISABLED_FIELD_OPACITY,
		},
	} );

	// The RSVPs of the date a Query Loop row shows, or of the date being edited.
	const date = useSelect(
		( select ) => getShownDate( context, postId, isDescendentOfQueryLoop, select ),
		[ context, postId, isDescendentOfQueryLoop ],
	);

	// Fetch responses when postId changes.
	useEffect( () => {
		// Only fetch if we have a postId from event context.
		if ( ! postId || ( ! isDescendentOfQueryLoop && ! isEventContext ) ) {
			setResponses( null );
			setLoading( false );
			return;
		}

		setLoading( true );

		// A response that arrives after the post or date changed is dropped.
		let current = true;

		fetchRsvpResponses( postId, date )
			.then( ( response ) => {
				if ( current ) {
					setResponses( response.data );
					setLoading( false );
				}
			} )
			.catch( () => {
				if ( current ) {
					setLoading( false );
				}
			} );

		return () => {
			current = false;
		};
	}, [ postId, date, isDescendentOfQueryLoop, isEventContext ] );

	// Map status to response key.
	const statusMap = {
		attending: 'attending',
		waiting_list: 'waiting_list',
		not_attending: 'not_attending',
	};

	// Get count from responses.
	const responseKey = statusMap[ status ] || 'attending';
	const count = responses?.[ responseKey ]?.count ?? 0;

	// Format display text.
	const displayLabel = 1 === count ? singularLabel : pluralLabel;
	const displayText = displayLabel.replace( '%d', count );

	const statusOptions = [
		{ label: __( 'Attending', 'gatherpress' ), value: 'attending' },
		{
			label: __( 'Waiting List', 'gatherpress' ),
			value: 'waiting_list',
		},
		{
			label: __( 'Not Attending', 'gatherpress' ),
			value: 'not_attending',
		},
	];

	if ( loading ) {
		return (
			<div { ...blockProps }>
				<Spinner />
			</div>
		);
	}

	return (
		<>
			<InspectorControls>
				<PanelBody
					title={ __( 'RSVP Count Settings', 'gatherpress' ) }
				>
					<SelectControl
						__next40pxDefaultSize
						label={ __( 'RSVP Status', 'gatherpress' ) }
						value={ status }
						options={ statusOptions }
						onChange={ ( value ) =>
							setAttributes( { status: value } )
						}
						help={ __(
							'Select which RSVP status to display the count for.',
							'gatherpress',
						) }
					/>
					<TextControl
						__next40pxDefaultSize
						label={ __( 'Singular Label', 'gatherpress' ) }
						value={ singularLabel }
						onChange={ ( value ) =>
							setAttributes( { singularLabel: value } )
						}
						// translators: %d is the placeholder text to be used in the label.
						help={ __(
							'Use %d as a placeholder for the count.',
							'gatherpress',
						) }
					/>
					<TextControl
						__next40pxDefaultSize
						label={ __( 'Plural Label', 'gatherpress' ) }
						value={ pluralLabel }
						onChange={ ( value ) =>
							setAttributes( { pluralLabel: value } )
						}
						// translators: %d is the placeholder text to be used in the label.
						help={ __(
							'Use %d as a placeholder for the count.',
							'gatherpress',
						) }
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<span className="gatherpress-rsvp-count__text">
					{ displayText }
				</span>
			</div>
		</>
	);
};

export default Edit;
