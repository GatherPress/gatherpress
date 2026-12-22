/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { BaseControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { REPEAT_FIELD } from '../helpers/repeat';
import WindowOffsetControl from './WindowOffsetControl';

/**
 * The event meta key for how long before the event, or each date, RSVPs open.
 *
 * @since TBD
 *
 * @type {string}
 */
export const OPENS_BEFORE_META = 'gatherpress_rsvp_opens_before';

/**
 * RsvpWindow component.
 *
 * When people can RSVP, counted back from the start of the event, or of each
 * date of a repeating event. A new event starts with the site's default,
 * which PHP stores on it. One date's editor doesn't show this, since the
 * window is the whole event's and only events store it.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The window's fields, or null for a post that doesn't store it.
 */
const RsvpWindow = () => {
	const { editPost } = useDispatch( 'core/editor' );
	const { repeats, opensBefore } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			repeats: Boolean( editor.getEditedPostAttribute( REPEAT_FIELD )?.pattern ),
			opensBefore: editor.getEditedPostAttribute( 'meta' )?.[ OPENS_BEFORE_META ],
		};
	}, [] );

	if ( undefined === opensBefore ) {
		return null;
	}

	return (
		<fieldset>
			<BaseControl.VisualLabel as="legend">
				{ __( 'RSVP window', 'gatherpress' ) }
			</BaseControl.VisualLabel>
			<WindowOffsetControl
				label={ __( 'Opens', 'gatherpress' ) }
				unitLabel={ __( 'Opens: unit', 'gatherpress' ) }
				help={
					repeats
						? __(
							'Before each date starts. Leave empty to open as soon as the event is published.',
							'gatherpress',
						)
						: __(
							'Before the event starts. Leave empty to open as soon as the event is published.',
							'gatherpress',
						)
				}
				value={ opensBefore }
				onChange={ ( value ) => editPost( { meta: { [ OPENS_BEFORE_META ]: value } } ) }
			/>
		</fieldset>
	);
};

export default RsvpWindow;
