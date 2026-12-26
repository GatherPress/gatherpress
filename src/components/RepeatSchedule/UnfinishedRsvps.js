/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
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
 * Says when RSVPs to removed occurrences couldn't be moved or canceled, and tries them again.
 *
 * The schedule is saved even then, so the save's own message doesn't say so.
 * A notice at the top of the editor does, even with the panel closed, until
 * none are left. The server keeps what was chosen for them, so it's there
 * again when the event is opened later.
 *
 * @since TBD
 *
 * @return {null} Nothing in place.
 */
const UnfinishedRsvps = () => {
	const registry = useRegistry();
	const { createErrorNotice, createSuccessNotice, createWarningNotice, removeNotice } = useDispatch( 'core/notices' );
	const { receiveEntityRecords } = useDispatch( 'core' );
	const { count, postId, postType } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			count: editor.getCurrentPostAttribute( REPEAT_FIELD )?.unfinished_rsvps ?? 0,
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
		};
	}, [] );

	useEffect( () => {
		if ( ! count ) {
			return;
		}

		let running = false;

		const retry = async () => {
			// A second click while the first is on its way.
			if ( running ) {
				return;
			}

			running = true;

			// Of the event asked about, since the editor can move on to another meanwhile.
			const getSaved = () =>
				registry.select( 'core' ).getEntityRecord( 'postType', postType, postId )?.[ REPEAT_FIELD ];
			const before = getSaved();

			try {
				const { unfinished_rsvps: left } = await apiFetch( {
					path: `${ EVENT_REST_API }/repeat-rsvps-retry`,
					method: 'POST',
					data: { post_id: postId },
				} );

				if ( left ) {
					createErrorNotice(
						sprintf(
							/* translators: %d: A number of RSVPs. */
							_n(
								'%d RSVP still couldn\'t be moved or canceled. Try again later.',
								'%d RSVPs still couldn\'t be moved or canceled. Try again later.',
								left,
								'gatherpress',
							),
							left,
						),
						{ type: 'snackbar' },
					);
				} else {
					createSuccessNotice(
						__( 'The remaining RSVPs were moved or canceled.', 'gatherpress' ),
						{ type: 'snackbar' },
					);
				}

				// A schedule saved meanwhile brought a count of its own. Otherwise only the count changes, so the
				// event's unsaved changes stay.
				if ( before === getSaved() ) {
					receiveEntityRecords( 'postType', postType, [
						{ id: postId, [ REPEAT_FIELD ]: { ...before, unfinished_rsvps: left } },
					] );
				}
			} catch ( error ) {
				createErrorNotice(
					error?.message || __( 'The RSVPs couldn\'t be changed. Try again.', 'gatherpress' ),
					{ type: 'snackbar' },
				);
			}

			running = false;
		};

		createWarningNotice(
			sprintf(
				/* translators: %d: A number of RSVPs. */
				_n(
					'The schedule is saved, but %d RSVP to a removed occurrence couldn\'t be moved or canceled.',
					'The schedule is saved, but %d RSVPs to removed occurrences couldn\'t be moved or canceled.',
					count,
					'gatherpress',
				),
				count,
			),
			{
				id: NOTICE_ID,
				isDismissible: false,
				actions: [ { label: __( 'Try again', 'gatherpress' ), onClick: retry } ],
			},
		);

		return () => {
			removeNotice( NOTICE_ID );
		};
	}, [
		count,
		postId,
		postType,
		registry,
		createErrorNotice,
		createSuccessNotice,
		createWarningNotice,
		receiveEntityRecords,
		removeNotice,
	] );

	return null;
};

export default UnfinishedRsvps;
