/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { RichText, useBlockProps } from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { store as editorStore } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import { getOccurrenceOverride } from '../../helpers/occurrence-override';
import { findEventPostById, getEventPostType, isEditedEvent } from '../../helpers/event';

/**
 * The meta key of an event's online link.
 *
 * @since TBD
 *
 * @type {string}
 */
const LINK_META_KEY = 'gatherpress_online_event_link';

/**
 * Finds the event the block shows, as the page does, and its online link.
 *
 * That's the event being edited, in its occurrence's editor that occurrence, or else the event of a
 * Query Loop's row or one an Online Event block is set to. The latter comes without its post type.
 *
 * @since TBD
 *
 * @param {Function} select  The data stores' `select`.
 * @param {Object}   context The block's context.
 *
 * @return {Object} The event's `postId`, and `linkUrl`, both undefined without an event.
 */
const selectOnlineEventLink = ( select, context ) => {
	const { getEditedEntityRecord, getPostType } = select( coreStore );
	const { getCurrentPostId, getCurrentPostType } = select( editorStore );
	const isOnlineType = ( type ) => !! type && !! getPostType( type )?.supports?.[ 'gatherpress-online-event' ];

	let postId = context?.postId;
	let postType = context?.postType;

	if ( ! postId || isEditedEvent( postId, Number.isFinite( context?.queryId ), select ) ) {
		postId = getCurrentPostId();
		postType = isOnlineType( getEventPostType( select ) ) ? getCurrentPostType() : null;
	} else if ( ! isOnlineType( postType ) ) {
		const event = findEventPostById( select, postId );

		postType = isOnlineType( event?.type ) ? event.type : null;
	}

	return postType
		? { postId, linkUrl: getEditedEntityRecord( 'postType', postType, postId )?.meta?.[ LINK_META_KEY ] }
		: {};
};

/**
 * Edit component for the GatherPress Online Event block.
 *
 * Provides inline editing of online event link with context-aware fetching:
 * - In event context: displays event's online link URL (frontend is RSVP-aware)
 * - Link text is editable with default "Online event"
 *
 * Note: On the frontend, event links are only shown to users who have RSVP'd
 * as "attending" and the event hasn't passed.
 *
 * @since 0.34.0
 * @since TBD In a list of each occurrence, links to the online link an occurrence sets for itself.
 *
 * @param {Object}   props               - Component properties.
 * @param {Object}   props.context       - Block context.
 * @param {Object}   props.attributes    - Block attributes.
 * @param {Function} props.setAttributes - Function to update block attributes.
 *
 * @return {JSX.Element} The rendered React component.
 */
const Edit = ( { context, attributes, setAttributes } ) => {
	const blockProps = useBlockProps();
	const { linkText } = attributes;

	const { postId, linkUrl } = useSelect(
		( select ) => selectOnlineEventLink( select, context ),
		[ context ],
	);

	// A row of a list of each occurrence may have its own link, in its occurrence's override.
	const ownLink = getOccurrenceOverride( context, postId )?.meta?.[ LINK_META_KEY ];

	// Update the link text (stored in block attributes).
	const updateLinkText = ( newValue ) => {
		setAttributes( { linkText: newValue } );
	};

	// Use default text if linkText is empty.
	const displayText = linkText || __( 'Online event', 'gatherpress' );

	// Conditionally set tag and props based on whether we have a URL.
	const href = ownLink ?? linkUrl;
	const tagProps = href
		? {
			tagName: 'a',
			href,
			target: '_blank',
			rel: 'noopener noreferrer',
		}
		: {
			tagName: 'span',
		};

	return (
		<div { ...blockProps }>
			<RichText
				{ ...tagProps }
				value={ displayText }
				onChange={ updateLinkText }
				placeholder={ __( 'Online event', 'gatherpress' ) }
				allowedFormats={ [ 'gatherpress/tooltip' ] }
				className="gatherpress-online-event__link"
			/>
		</div>
	);
};

export default Edit;
