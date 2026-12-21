/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { REPEAT_FIELD } from '../helpers/repeat';

/**
 * The event meta key for how many days before each date RSVPs open.
 *
 * @since TBD
 *
 * @type {string}
 */
export const DAYS_AHEAD_META = 'gatherpress_rsvp_days_ahead';

/**
 * RsvpDaysAhead component.
 *
 * How far ahead people can RSVP to a repeating event's dates, as a number of
 * days before each date starts. Zero is no limit. Only a repeating event
 * shows it, since an event with one date takes RSVPs as soon as it's published.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} A number field, or null for an event that doesn't repeat.
 */
const RsvpDaysAhead = () => {
	const { editPost } = useDispatch( 'core/editor' );
	const { repeats, days } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			repeats: Boolean( editor.getEditedPostAttribute( REPEAT_FIELD )?.pattern ),
			days: editor.getEditedPostAttribute( 'meta' )?.[ DAYS_AHEAD_META ] ?? 0,
		};
	}, [] );

	if ( ! repeats ) {
		return null;
	}

	return (
		<section>
			<NumberControl
				__next40pxDefaultSize
				label={ __( 'Days ahead people can RSVP', 'gatherpress' ) }
				value={ days || '' }
				min={ 0 }
				max={ 3650 }
				placeholder={ __( 'No limit', 'gatherpress' ) }
				help={ __(
					'Each date opens for RSVPs this many days before it starts. Leave empty for no limit.',
					'gatherpress',
				) }
				onChange={ ( value ) =>
					editPost( {
						meta: { [ DAYS_AHEAD_META ]: Math.min( 3650, Math.max( 0, parseInt( value, 10 ) || 0 ) ) },
					} )
				}
			/>
		</section>
	);
};

export default RsvpDaysAhead;
