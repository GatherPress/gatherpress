/**
 * WordPress dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { DATE_POST_TYPE } from '../helpers/event';

/**
 * The id of the notice the editor posts when saving a post fails.
 *
 * @since TBD
 * @type {string}
 */
const SAVE_ERROR_NOTICE_ID = 'editor-save';

/**
 * Error codes the date editor refuses a save with, each with a message that
 * tells the organizer what to change.
 *
 * @since TBD
 * @type {string[]}
 */
export const DATE_SAVE_REFUSAL_CODES = [ 'gatherpress_date_status', 'gatherpress_date_password' ];

/**
 * Show the reason a date's save was refused in place of the generic save error.
 *
 * The editor posts "Updating failed. Keep this page open and try updating
 * again." for any failed save and tucks the server's message behind "Show
 * details". A date's refusals carry a message that already says what to do,
 * so it replaces the generic notice, under the same id, as soon as the editor
 * posts it.
 *
 * @since TBD
 *
 * @return {Function} Stops watching.
 */
export function watchDateSaveRefusal() {
	return subscribe( () => {
		const notice = select( 'core/notices' )
			?.getNotices?.()
			?.find( ( { id, status } ) => SAVE_ERROR_NOTICE_ID === id && 'error' === status );

		if ( ! notice ) {
			return;
		}

		const editor = select( 'core/editor' );

		if ( DATE_POST_TYPE !== editor?.getCurrentPostType?.() ) {
			return;
		}

		const error = select( 'core' )?.getLastEntitySaveError?.(
			'postType',
			DATE_POST_TYPE,
			editor.getCurrentPostId?.(),
		);
		const message = 'string' === typeof error?.message ? error.message : '';

		// Stop when there is no message to show, or when the notice already
		// says the reason. The second case is the store update that this
		// notice's own replacement triggers.
		if ( ! DATE_SAVE_REFUSAL_CODES.includes( error?.code ) || ! message || message === notice.content ) {
			return;
		}

		dispatch( 'core/notices' ).createErrorNotice( message, { id: SAVE_ERROR_NOTICE_ID } );
	}, 'core/notices' );
}
