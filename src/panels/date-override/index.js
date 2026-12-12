/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useSelect } from '@wordpress/data';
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
import { PluginDocumentSettingPanel } from '@wordpress/editor';

/**
 * The post type of one date's override.
 *
 * @since TBD
 *
 * @type {string}
 */
const DATE_POST_TYPE = 'gatherpress_date';

/**
 * The This date panel.
 *
 * Shown while editing one date of a repeating event: which date it is,
 * whether its changes are published yet, links to the event and to the
 * date's page, and a button that removes the date's own details so it
 * follows the event again.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The panel, in a date's editor.
 */
export const DateOverridePanel = () => {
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
	const [ error, setError ] = useState( '' );

	if ( DATE_POST_TYPE !== postType || ! series ) {
		return null;
	}

	const reset = () => {
		setIsConfirming( false );
		setIsResetting( true );
		setError( '' );

		apiFetch( {
			path: `/wp/v2/${ DATE_POST_TYPE }/${ postId }?force=true`,
			method: 'DELETE',
		} )
			.then( () => {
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
						series.title,
					) }
				</p>
				<p>
					{ __(
						'Anything left as the event has it keeps following the event.',
						'gatherpress',
					) }
				</p>
				{ 'publish' !== status && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'This date shows the event\'s details until you publish its changes. Preview shows them first.',
							'gatherpress',
						) }
					</Notice>
				) }
				<ExternalLink href={ series.url }>
					{ __( 'View this date', 'gatherpress' ) }
				</ExternalLink>
				<Button variant="link" href={ series.edit_link }>
					{ __( 'Edit all dates of this event', 'gatherpress' ) }
				</Button>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<Button
					variant="secondary"
					isDestructive
					isBusy={ isResetting }
					disabled={ isResetting }
					onClick={ () => setIsConfirming( true ) }
				>
					{ __( "Use the event's details", 'gatherpress' ) }
				</Button>
			</VStack>
			<ConfirmDialog
				isOpen={ isConfirming }
				onConfirm={ reset }
				onCancel={ () => setIsConfirming( false ) }
				confirmButtonText={ __( 'Reset', 'gatherpress' ) }
			>
				{ __(
					"This date's own title, content, excerpt and featured image are removed, and it shows the event's again.",
					'gatherpress',
				) }
			</ConfirmDialog>
		</PluginDocumentSettingPanel>
	);
};

registerPlugin( 'gatherpress-date-override', {
	render: DateOverridePanel,
} );
