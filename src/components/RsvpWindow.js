/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { BaseControl, Flex, Notice } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getConfig } from '../helpers/config';
import { repeatField } from '../helpers/repeat';
import { getClosing, getOpening } from '../helpers/window-date';
import WindowOffsetControl from './WindowOffsetControl';

/**
 * The event meta key for how long before the event, or each occurrence, RSVPs open.
 *
 * The server sends it from `Rsvp::OPENS_BEFORE_META`.
 *
 * @since TBD
 *
 * @return {string} The key.
 */
export const opensBeforeMeta = () => getConfig( 'rsvpOpensBeforeMeta', 'gatherpress_rsvp_opens_before' );

/**
 * The event meta key for how long before the event, or each occurrence, RSVPs close.
 *
 * The server sends it from `Rsvp::CLOSES_BEFORE_META`.
 *
 * @since TBD
 *
 * @return {string} The key.
 */
export const closesBeforeMeta = () => getConfig( 'rsvpClosesBeforeMeta', 'gatherpress_rsvp_closes_before' );

/**
 * RsvpWindow component.
 *
 * When people can RSVP, counted back from the start of the event, or of each
 * occurrence of a repeating event. A new event starts with the site's default,
 * which PHP stores on it. One occurrence's editor doesn't show this, since the
 * window is the whole event's and only events store it.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The window's fields, or null for a post that doesn't store it.
 */
const RsvpWindow = () => {
	const { editPost } = useDispatch( 'core/editor' );
	const { repeats, opensBefore, closesBefore, start, timezone } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const meta = editor.getEditedPostAttribute( 'meta' );
		const datetime = select( 'gatherpress/datetime' );

		return {
			repeats: Boolean( editor.getEditedPostAttribute( repeatField() )?.pattern ),
			opensBefore: meta?.[ opensBeforeMeta() ],
			closesBefore: meta?.[ closesBeforeMeta() ],
			start: datetime.getDateTimeStart(),
			timezone: datetime.getTimezone(),
		};
	}, [] );

	if ( undefined === opensBefore ) {
		return null;
	}

	const opening = getOpening( opensBefore, start, timezone );
	const closing = getClosing( closesBefore, start, timezone );
	const neverOpens = !! opening && !! closing && closing.date <= opening.date;

	return (
		<fieldset>
			<BaseControl.VisualLabel as="legend">
				{ __( 'RSVP window', 'gatherpress' ) }
			</BaseControl.VisualLabel>
			<Flex direction="column" gap={ 4 }>
				<WindowOffsetControl
					label={ __( 'Opens', 'gatherpress' ) }
					unitLabel={ __( 'Opens: unit', 'gatherpress' ) }
					help={
						repeats
							? __(
								'Before each occurrence starts. Leave empty to open as soon as the event is published.',
								'gatherpress',
							)
							: __(
								'Before the event starts. Leave empty to open as soon as the event is published.',
								'gatherpress',
							)
					}
					value={ opensBefore }
					onChange={ ( value ) => editPost( { meta: { [ opensBeforeMeta() ]: value } } ) }
				/>
				<WindowOffsetControl
					label={ __( 'Closes', 'gatherpress' ) }
					unitLabel={ __( 'Closes: unit', 'gatherpress' ) }
					help={
						repeats
							? __(
								'Before each occurrence starts. Leave empty to accept RSVPs until it ends, or set to 0 to close them when it starts.',
								'gatherpress',
							)
							: __(
								'Before the event starts. Leave empty to accept RSVPs until it ends, or set to 0 to close them when it starts.',
								'gatherpress',
							)
					}
					value={ closesBefore }
					min={ 0 }
					onChange={ ( value ) => editPost( { meta: { [ closesBeforeMeta() ]: value } } ) }
				/>
				{ neverOpens && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'RSVPs close before they open, so nobody can RSVP. Change when they open or close.',
							'gatherpress',
						) }
					</Notice>
				) }
			</Flex>
		</fieldset>
	);
};

export default RsvpWindow;
