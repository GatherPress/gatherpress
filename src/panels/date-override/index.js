/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	ExternalLink,
	Notice,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalConfirmDialog as ConfirmDialog,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { registerPlugin } from '@wordpress/plugins';
import { decodeEntities } from '@wordpress/html-entities';
import { PluginDocumentSettingPanel } from '@wordpress/editor';

/**
 * Internal dependencies
 */
import { DATE_POST_TYPE } from '../../helpers/event';

/**
 * The This date panel.
 *
 * Shown while editing one date of a repeating event: which date it is,
 * whether its changes are published yet, links to the event and to the
 * date's page, a button that brings back the event's featured image, and
 * one that removes the date's own details so it follows the event again.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The panel, in a date's editor.
 */
export const DateOverridePanel = () => {
	const { postType, postId, series, status, imageId } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			postType: editor.getCurrentPostType(),
			postId: editor.getCurrentPostId(),
			series: editor.getCurrentPostAttribute( 'gatherpress_series' ),
			status: editor.getCurrentPostAttribute( 'status' ),
			imageId: editor.getEditedPostAttribute( 'featured_media' ),
		};
	}, [] );
	const [ isConfirming, setIsConfirming ] = useState( false );
	const [ isResetting, setIsResetting ] = useState( false );
	const [ isReset, setIsReset ] = useState( false );
	const [ isImageRestored, setIsImageRestored ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { clearEntityRecordEdits } = useDispatch( coreStore );
	const { editPost } = useDispatch( 'core/editor' );

	if ( DATE_POST_TYPE !== postType || ! series ) {
		return null;
	}

	// The event's post type, such as "production", as a sentence names it.
	const type = ( series.singular_name || __( 'Event', 'gatherpress' ) ).toLowerCase();

	const hasEventImage = series.featured_media === imageId;
	// The image is undefined when the theme has no featured images, and a reset date is deleted.
	const canRestoreImage =
		!! series.featured_media && undefined !== imageId && ! isReset && ( ! hasEventImage || isImageRestored );

	// Saving a date with the event's image makes the date follow the event's again.
	const restoreImage = () => {
		setIsImageRestored( true );
		editPost( { featured_media: series.featured_media } );
	};

	const reset = () => {
		setIsConfirming( false );
		setIsResetting( true );
		setError( '' );

		apiFetch( {
			path: `/wp/v2/${ DATE_POST_TYPE }/${ postId }?force=true`,
			method: 'DELETE',
		} )
			.then( () => {
				// The deleted date's unsaved edits would only prompt before leaving.
				clearEntityRecordEdits( 'postType', DATE_POST_TYPE, postId );
				setIsResetting( false );
				setIsReset( true );
				window.location.href = series.url;
			} )
			.catch( ( response ) => {
				setIsResetting( false );
				setError(
					response?.message ||
						__( 'The date could not be reset.', 'gatherpress' ),
				);
			} );
	};

	return (
		<PluginDocumentSettingPanel
			name="gatherpress-date-override"
			title={ __( 'This date', 'gatherpress' ) }
			className="gatherpress-date-override-panel"
		>
			<VStack spacing={ 3 }>
				<p>
					{ sprintf(
						/* translators: 1: The date, 2: the event's title. */
						__( 'Editing %1$s of %2$s.', 'gatherpress' ),
						series.date,
						decodeEntities( series.title ),
					) }
				</p>
				<p>
					{ sprintf(
						/* translators: 1: Singular post type label, e.g. "event". */
						__( 'Anything left as the %1$s has it keeps following the %1$s.', 'gatherpress' ),
						type,
					) }
				</p>
				{ 'publish' !== status && (
					<Notice status="info" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: Singular post type label, e.g. "event". */
							__(
								'This date shows the details of the %s until you publish its changes. Preview shows them first.',
								'gatherpress',
							),
							type,
						) }
					</Notice>
				) }
				<ExternalLink href={ series.url }>
					{ __( 'View this date', 'gatherpress' ) }
				</ExternalLink>
				<Button variant="link" href={ series.edit_link }>
					{ sprintf(
						/* translators: %s: Singular post type label, e.g. "event". */
						__( 'Edit all dates of this %s', 'gatherpress' ),
						type,
					) }
				</Button>
				{ canRestoreImage && (
					<Button
						variant="secondary"
						disabled={ hasEventImage }
						// Stays, disabled, once clicked, so focus isn't dropped to the page.
						accessibleWhenDisabled
						onClick={ restoreImage }
					>
						{ sprintf(
							/* translators: %s: Singular post type label, e.g. "event". */
							__( 'Use the featured image of the %s', 'gatherpress' ),
							type,
						) }
					</Button>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ isReset ? (
					<Notice status="success" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: Singular post type label, e.g. "event". */
							__( 'This date shows the details of the %s again.', 'gatherpress' ),
							type,
						) }
					</Notice>
				) : (
					<Button
						variant="secondary"
						isDestructive
						isBusy={ isResetting }
						disabled={ isResetting }
						// The dialog returns focus here as the reset starts, and a
						// natively disabled button can't take it, so it would drop
						// to the page when the reset fails.
						accessibleWhenDisabled
						onClick={ () => setIsConfirming( true ) }
					>
						{ sprintf(
							/* translators: %s: Singular post type label, e.g. "event". */
							__( 'Use the details of the %s', 'gatherpress' ),
							type,
						) }
					</Button>
				) }
			</VStack>
			<ConfirmDialog
				isOpen={ isConfirming }
				onConfirm={ reset }
				onCancel={ () => setIsConfirming( false ) }
				contentLabel={ sprintf(
					/* translators: %s: Singular post type label, e.g. "event". */
					__( 'Use the details of the %s?', 'gatherpress' ),
					type,
				) }
				confirmButtonText={ __( 'Reset', 'gatherpress' ) }
			>
				{ sprintf(
					/* translators: 1: Singular post type label, e.g. "event". */
					__(
						"This date's own title, content, excerpt, featured image, venue, online %1$s link and RSVP settings are removed, and it shows those of the %1$s again.",
						'gatherpress',
					),
					type,
				) }
			</ConfirmDialog>
		</PluginDocumentSettingPanel>
	);
};

registerPlugin( 'gatherpress-date-override', {
	render: DateOverridePanel,
} );
