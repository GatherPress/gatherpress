/**
 * WordPress dependencies
 */
import { _n, sprintf } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getEditorDocument } from '../../helpers/editor';
import { getOccurrenceOverride } from '../../helpers/occurrence-override';
import { DISABLED_FIELD_OPACITY, getEventMeta } from '../../helpers/event';

/**
 * Edit function for the RSVP Guest Count Display Block.
 *
 * This function defines the edit interface for the RSVP Guest Count Display Block,
 * rendering the block's UI within the editor. It utilizes block context for dynamic data.
 *
 * @since 0.33.0
 * @since TBD In a list of each occurrence, reads the RSVP settings an occurrence sets for itself.
 *
 * @param {Object} root0          - The root properties object.
 * @param {Object} root0.context  - The block's context, providing dynamic data.
 * @param {string} root0.clientId - The unique ID of the block instance.
 *
 * @return {JSX.Element} The rendered edit interface for the block.
 */
const Edit = ( { context, clientId } ) => {
	const { commentId } = context;
	const rsvpResponses = context[ 'gatherpress/rsvpResponses' ] ?? null;

	// Example guest count.
	let guestCount = 1;

	if ( commentId && rsvpResponses ) {
		const matchedResponse = rsvpResponses.attending.records.find(
			( response ) => response.commentId === commentId,
		);

		if ( matchedResponse ) {
			guestCount = matchedResponse.guests;
		}
	}

	const guestLimit = useSelect(
		( select ) => {
			const { getBlock, getBlockParents } = select( 'core/block-editor' );
			// The event the closest RSVP or RSVP Response block around this one is set to, if any.
			const override = getBlockParents( clientId, true )
				.map( ( id ) => getBlock( id ) )
				.find(
					( parent ) =>
						[ 'gatherpress/rsvp', 'gatherpress/rsvp-response' ].includes( parent?.name ) &&
						parent.attributes.postId,
				)?.attributes;
			const postId = override?.postId ?? context.postId;

			return getEventMeta(
				select,
				postId,
				override,
				getOccurrenceOverride( context, postId )?.meta,
				context[ 'gatherpress/occurrence' ],
			).guestLimit;
		},
		[ clientId, context ],
	);

	// Apply dimming via CSS when the guest limit is 0.
	const shouldDim = 0 === guestLimit;

	useEffect( () => {
		const editorDoc = getEditorDocument();
		const styleId = `gatherpress-guest-count-visibility-${ clientId }`;
		let styleElement = editorDoc.getElementById( styleId );

		if ( ! styleElement ) {
			styleElement = editorDoc.createElement( 'style' );
			styleElement.id = styleId;
			editorDoc.head.appendChild( styleElement );
		}

		if ( shouldDim ) {
			styleElement.textContent = `#block-${ clientId } { opacity: ${ DISABLED_FIELD_OPACITY } !important; }`;
		} else {
			styleElement.textContent = '';
		}

		// Cleanup on unmount.
		return () => {
			styleElement?.remove();
		};
	}, [ shouldDim, clientId ] );

	const blockProps = useBlockProps();

	const guestText = sprintf(
		/* translators: %d: Number of guests. Singular and plural forms are used for 1 guest and multiple guests, respectively. */
		_n( '+%d guest', '+%d guests', guestCount, 'gatherpress' ),
		guestCount,
	);

	return <div { ...blockProps }>{ guestText }</div>;
};

export default Edit;
