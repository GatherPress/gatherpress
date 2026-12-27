/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { OVERRIDE_POST_TYPE } from '../helpers/event';

/**
 * The id of the notice the editor posts when saving a post fails.
 *
 * @since TBD
 * @type {string}
 */
const SAVE_ERROR_NOTICE_ID = 'editor-save';

/**
 * Error codes the occurrence editor refuses a save with, each with a message that
 * tells the organizer what to change.
 *
 * @since TBD
 * @type {string[]}
 */
export const OCCURRENCE_SAVE_REFUSAL_CODES = [
	'gatherpress_occurrence_status',
	'gatherpress_occurrence_password',
	'gatherpress_dates_taken',
	'gatherpress_dates_not_saved',
];

/**
 * Show the reason an occurrence's save was refused in place of the generic save error.
 *
 * On WordPress 7.2 the editor posts "Updating failed. Keep this page open and
 * try updating again." for any failed save and tucks the server's message
 * behind "Show details". On 7.1 and earlier it posts only "Updating failed."
 * with no reason at all. An occurrence's refusals carry a message that already says
 * what to do, so it replaces the generic notice, under the same id, as soon as
 * the editor posts it.
 *
 * Each failed save stores a new error object, so a refusal that has already
 * been shown is not shown again. Otherwise a later save that fails before it
 * reaches the server, such as one an `editor.preSavePost` filter stops, would
 * still find the old refusal as the last save error and show its reason.
 *
 * @since TBD
 *
 * @return {Function} Stops watching.
 */
export function watchOccurrenceSaveRefusal() {
	let shown = null;

	return subscribe( () => {
		const notice = select( 'core/notices' )
			?.getNotices?.()
			?.find( ( { id, status } ) => SAVE_ERROR_NOTICE_ID === id && 'error' === status );

		if ( ! notice ) {
			return;
		}

		const editor = select( 'core/editor' );

		if ( OVERRIDE_POST_TYPE !== editor?.getCurrentPostType?.() ) {
			return;
		}

		const error = select( 'core' )?.getLastEntitySaveError?.(
			'postType',
			OVERRIDE_POST_TYPE,
			editor.getCurrentPostId?.(),
		);
		const message = 'string' === typeof error?.message ? error.message : '';

		// Stop when there is no message to show, when this refusal was already
		// shown for an earlier failed save, or when the notice already says the
		// reason. The last case is the store update that this notice's own
		// replacement triggers.
		if (
			! OCCURRENCE_SAVE_REFUSAL_CODES.includes( error?.code ) ||
			! message ||
			error === shown ||
			message === notice.content
		) {
			return;
		}

		shown = error;
		dispatch( 'core/notices' ).createErrorNotice( message, { id: SAVE_ERROR_NOTICE_ID } );
	}, 'core/notices' );
}
