/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';
import { REPEAT_FIELD } from '../../helpers/repeat';

/**
 * The id of the notice, so a new count replaces it.
 *
 * @since TBD
 *
 * @type {string}
 */
export const NOTICE_ID = 'gatherpress-unfinished-rsvps';

/**
 * What the notice says is left to do.
 *
 * @since TBD
 *
 * @param {number} unfinished How many RSVPs are still to be moved or canceled.
 * @param {number} unsent     How many RSVPs were, without an email about it yet.
 *
 * @return {string} The message, or an empty string when nothing is left.
 */
const describe = ( unfinished, unsent ) => {
	const sentences = [];

	if ( unfinished ) {
		sentences.push( sprintf(
			/* translators: %d: A number of RSVPs. */
			_n(
				'The schedule is saved, but %d RSVP to a removed occurrence couldn\'t be moved or canceled.',
				'The schedule is saved, but %d RSVPs to removed occurrences couldn\'t be moved or canceled.',
				unfinished,
				'gatherpress',
			),
			unfinished,
		) );
	}

	if ( unsent ) {
		sentences.push( sprintf(
			/* translators: %d: A number of RSVPs. */
			_n(
				'%d RSVP was moved or canceled, but the email about it couldn\'t be sent.',
				'%d RSVPs were moved or canceled, but the emails about them couldn\'t be sent.',
				unsent,
				'gatherpress',
			),
			unsent,
		) );
	}

	return sentences.join( ' ' );
};

/**
 * Says when RSVPs to removed occurrences couldn't be moved or canceled, or their attendees emailed, and tries again.
 *
 * The schedule is saved even then, so the save's own message doesn't say so.
 * A notice at the top of the editor does, even with the panel closed, until
 * nothing is left. The server keeps what is left to do, so it's there again
 * when the event is opened later.
 *
 * @since TBD
 *
 * @return {null} Nothing in place.
 */
const UnfinishedRsvps = () => {
	const registry = useRegistry();
	const { createErrorNotice, createSuccessNotice, createWarningNotice, removeNotice } = useDispatch( 'core/notices' );
	const { receiveEntityRecords } = useDispatch( 'core' );
	const { unfinished, unsent, postId, postType } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const saved = editor.getCurrentPostAttribute( REPEAT_FIELD );

		return {
			unfinished: saved?.unfinished_rsvps ?? 0,
			unsent: saved?.unsent_rsvp_emails ?? 0,
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
		};
	}, [] );
	// The event being retried, since the editor can move on to another meanwhile.
	const [ retryingId, setRetryingId ] = useState( null );
	const running = useRef( new Set() );
	const clicked = useRef( null );
	const isRetrying = retryingId === postId;
	const message = describe( unfinished, unsent );
	const isShown = '' !== message;

	useEffect( () => {
		if ( ! message ) {
			return;
		}

		const retry = async ( { currentTarget: button } ) => {
			// A second click while the first is on its way.
			if ( running.current.has( postId ) ) {
				return;
			}

			running.current.add( postId );
			clicked.current = button;
			setRetryingId( postId );
			speak( __( 'Trying again…', 'gatherpress' ) );

			const getSaved = () =>
				registry.select( 'core' ).getEntityRecord( 'postType', postType, postId )?.[ REPEAT_FIELD ];
			const before = getSaved();

			try {
				const left = await apiFetch( {
					path: `${ EVENT_REST_API }/repeat-rsvps-retry`,
					method: 'POST',
					data: { post_id: postId },
				} );

				if ( left.unfinished_rsvps ) {
					createErrorNotice(
						sprintf(
							/* translators: %d: A number of RSVPs. */
							_n(
								'%d RSVP still couldn\'t be moved or canceled. Try again later.',
								'%d RSVPs still couldn\'t be moved or canceled. Try again later.',
								left.unfinished_rsvps,
								'gatherpress',
							),
							left.unfinished_rsvps,
						),
						{ type: 'snackbar' },
					);
				} else if ( left.unsent_rsvp_emails ) {
					createErrorNotice(
						__( 'The emails still couldn\'t be sent. Try again later.', 'gatherpress' ),
						{ type: 'snackbar' },
					);
				} else {
					createSuccessNotice(
						unfinished
							? __( 'The remaining RSVPs were moved or canceled.', 'gatherpress' )
							: __( 'The remaining emails are on their way.', 'gatherpress' ),
						{ type: 'snackbar' },
					);
				}

				// A schedule saved meanwhile brought counts of its own. Otherwise only the counts change, so the
				// event's unsaved changes stay.
				if ( before === getSaved() ) {
					receiveEntityRecords( 'postType', postType, [
						{ id: postId, [ REPEAT_FIELD ]: { ...before, ...left } },
					] );
				}
			} catch ( error ) {
				createErrorNotice(
					error?.message || __( 'The RSVPs couldn\'t be changed. Try again.', 'gatherpress' ),
					{ type: 'snackbar' },
				);
			}

			running.current.delete( postId );
			setRetryingId( ( id ) => ( id === postId ? null : id ) );
		};

		// With the same id it replaces the one shown, whose button keeps its focus.
		createWarningNotice( message, {
			id: NOTICE_ID,
			isDismissible: false,
			actions: [
				{
					label: isRetrying ? __( 'Trying again…', 'gatherpress' ) : __( 'Try again', 'gatherpress' ),
					disabled: isRetrying,
					onClick: retry,
				},
			],
		} );
	}, [
		message,
		unfinished,
		isRetrying,
		postId,
		postType,
		registry,
		createErrorNotice,
		createSuccessNotice,
		createWarningNotice,
		receiveEntityRecords,
	] );

	useEffect( () => {
		if ( ! isShown ) {
			return;
		}

		return () => {
			// The button goes away with the notice, so its focus moves to the part of the editor it was in.
			if ( clicked.current?.matches( ':focus' ) ) {
				clicked.current.closest( '[tabindex="-1"]' )?.focus();
			}

			removeNotice( NOTICE_ID );
		};
	}, [ isShown, removeNotice ] );

	return null;
};

export default UnfinishedRsvps;
