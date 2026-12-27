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
import EventStatus from '../../components/EventStatus';
import OccurrenceDates from '../../components/OccurrenceDates';
import { OVERRIDE_POST_TYPE } from '../../helpers/event';

/**
 * The Occurrence panel.
 *
 * Shown while editing one occurrence of a repeating event: which occurrence it is,
 * whether its changes are published yet, when it starts and ends, its status, such as canceled,
 * links to the event and to the occurrence's page, and a button that removes the occurrence's own details so it
 * follows the event again.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The panel, in an occurrence's editor.
 */
export const OccurrenceOverridePanel = () => {
	const { postType, postId, series, status } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			postType: editor.getCurrentPostType(),
			postId: editor.getCurrentPostId(),
			series: editor.getCurrentPostAttribute( 'gatherpress_series' ),
			status: editor.getCurrentPostAttribute( 'status' ),
		};
	}, [] );
	const [ isConfirming, setIsConfirming ] = useState( false );
	const [ isResetting, setIsResetting ] = useState( false );
	const [ isReset, setIsReset ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { clearEntityRecordEdits } = useDispatch( coreStore );

	if ( OVERRIDE_POST_TYPE !== postType || ! series ) {
		return null;
	}

	// The event's post type, such as "production", as a sentence names it.
	const type = ( series.singular_name || __( 'Event', 'gatherpress' ) ).toLowerCase();

	const reset = () => {
		setIsConfirming( false );
		setIsResetting( true );
		setError( '' );

		apiFetch( {
			path: `/wp/v2/${ OVERRIDE_POST_TYPE }/${ postId }?force=true`,
			method: 'DELETE',
		} )
			.then( () => {
				// The deleted occurrence's unsaved edits would only prompt before leaving.
				clearEntityRecordEdits( 'postType', OVERRIDE_POST_TYPE, postId );
				setIsResetting( false );
				setIsReset( true );
				window.location.href = series.url;
			} )
			.catch( ( response ) => {
				setIsResetting( false );
				setError(
					response?.message ||
						__( 'The occurrence could not be reset.', 'gatherpress' ),
				);
			} );
	};

	return (
		<PluginDocumentSettingPanel
			name="gatherpress-occurrence-override"
			title={ __( 'Occurrence', 'gatherpress' ) }
			className="gatherpress-occurrence-override-panel"
		>
			<VStack spacing={ 3 }>
				<p>
					{ sprintf(
						/* translators: 1: The occurrence, 2: the event's title. */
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
								'This occurrence shows the details of the %s until you publish its changes. Preview shows them first.',
								'gatherpress',
							),
							type,
						) }
					</Notice>
				) }
				<OccurrenceDates />
				<EventStatus />
				<ExternalLink href={ series.url }>
					{ __( 'View Occurrence', 'gatherpress' ) }
				</ExternalLink>
				<Button variant="link" href={ series.edit_link }>
					{ __( 'Edit all occurrences', 'gatherpress' ) }
				</Button>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ isReset ? (
					<Notice status="success" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: Singular post type label, e.g. "event". */
							__( 'This occurrence shows the details of the %s again.', 'gatherpress' ),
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
						"This occurrence's own date, title, content, excerpt, featured image, venue, online %1$s link, status and RSVP settings are removed, and it shows those of the %1$s again.",
						'gatherpress',
					),
					type,
				) }
			</ConfirmDialog>
		</PluginDocumentSettingPanel>
	);
};

registerPlugin( 'gatherpress-occurrence-override', {
	render: OccurrenceOverridePanel,
} );
