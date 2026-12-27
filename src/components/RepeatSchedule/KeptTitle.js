/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';

/**
 * The id of the notice, so each rename replaces the last one's.
 *
 * @since TBD
 *
 * @type {string}
 */
export const NOTICE_ID = 'gatherpress-kept-title';

/**
 * Says, after a rename, that past occurrences keep the title the event had, and offers to rename them too.
 *
 * The server keeps the old title, and says in the event's
 * `gatherpress_kept_title` which one past occurrences have. Only a rename
 * saved while the editor is open shows the notice, which stays until the
 * organizer answers or closes it.
 *
 * @since TBD
 *
 * @return {null} Nothing in place.
 */
const KeptTitle = () => {
	const { createErrorNotice, createInfoNotice, createSuccessNotice, removeNotice } = useDispatch( 'core/notices' );
	const { postId, title, kept } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			postId: editor.getCurrentPostId(),
			// As saved, not as edited.
			title: editor.getCurrentPostAttribute( 'title' ),
			kept: editor.getCurrentPostAttribute( 'gatherpress_kept_title' ),
		};
	}, [] );
	const saved = useRef( { postId, title } );
	// The rename to ask about: the event, the title it left on past occurrences, and the new one.
	const [ rename, setRename ] = useState( null );
	const [ isRenaming, setIsRenaming ] = useState( false );
	const clicked = useRef( null );

	useEffect( () => {
		const before = saved.current;

		saved.current = { postId, title };

		// Another event in the same editor, or the first time this one's title is known, is no rename.
		if ( before.postId !== postId || undefined === before.title ) {
			setRename( null );
		} else if ( before.title !== title ) {
			setRename( kept ? { postId, kept, title } : null );
		}
	}, [ postId, title, kept ] );

	useEffect( () => {
		if ( ! rename ) {
			return;
		}

		const renamePast = async ( { currentTarget: button } ) => {
			clicked.current = button;
			setIsRenaming( true );
			speak( __( 'Renaming…', 'gatherpress' ) );

			try {
				await apiFetch( {
					path: `${ EVENT_REST_API }/rename-past-occurrences`,
					method: 'POST',
					data: { post_id: rename.postId, title: rename.kept },
				} );
				createSuccessNotice(
					sprintf(
						/* translators: %s: The event's title. */
						__( 'Past occurrences renamed to "%s".', 'gatherpress' ),
						decodeEntities( rename.title ),
					),
					{ type: 'snackbar' },
				);
				// Unless the event was renamed again meanwhile.
				setRename( ( current ) => ( current === rename ? null : current ) );
			} catch ( error ) {
				createErrorNotice(
					error?.message || __( 'The past occurrences couldn\'t be renamed. Try again.', 'gatherpress' ),
					{ type: 'snackbar' },
				);
			}

			setIsRenaming( false );
		};

		// With the same id it replaces the one shown, whose button keeps its focus.
		createInfoNotice(
			sprintf(
				/* translators: %s: The title the event had. */
				__( 'Past occurrences keep the title "%s".', 'gatherpress' ),
				decodeEntities( rename.kept ),
			),
			{
				id: NOTICE_ID,
				actions: [
					{
						label: isRenaming
							? __( 'Renaming…', 'gatherpress' )
							: __( 'Rename them too', 'gatherpress' ),
						disabled: isRenaming,
						onClick: renamePast,
					},
				],
			},
		);
	}, [ rename, isRenaming, createErrorNotice, createInfoNotice, createSuccessNotice ] );

	const isShown = null !== rename;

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

export default KeptTitle;
