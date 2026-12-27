/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { hasEventPastNotice } from '../helpers/event';
import { FROZEN_NOTE_ID, useIsStartedSeries } from '../helpers/repeat';
import {
	createMomentWithTimezone,
	dateTimeDatabaseFormat,
	getTimezone,
	toDayEnd,
	updateDateTimeEnd,
} from '../helpers/datetime';
import DateTimeField from './DateTimeField';

/**
 * DateTimeEnd component for GatherPress.
 *
 * This component renders the end date and time selection in the editor.
 * It uses a DateTimeField for selecting the end date and time.
 * The component also updates the state using the setDateTimeEnd callback.
 * If the event has passed, it displays a notice using the hasEventPastNotice function.
 *
 * @since 0.27.0
 *
 * @return {JSX.Element} The rendered React component.
 */
const DateTimeEnd = () => {
	// A started series' first date is history, so it can't be picked.
	const frozen = useIsStartedSeries();
	// An all-day event has no time to pick, and shows only its date.
	const { dateTimeEnd, isAllDay } = useSelect(
		( select ) => ( {
			dateTimeEnd: select( 'gatherpress/datetime' ).getDateTimeEnd(),
			isAllDay: Boolean(
				select( 'core/editor' ).getEditedPostAttribute( 'meta' )
					?.gatherpress_is_all_day,
			),
		} ),
		[],
	);
	const { setDateTimeEnd, setDateTimeStart } = useDispatch(
		'gatherpress/datetime',
	);

	/**
	 * Set the end from a pick, unless the series has started since the picker opened.
	 *
	 * @since TBD
	 *
	 * @param {string} date The picked date.
	 *
	 * @return {void}
	 */
	const pickEnd = ( date ) => {
		if ( ! frozen ) {
			updateDateTimeEnd( date, setDateTimeEnd, setDateTimeStart );
		}
	};

	useEffect( () => {
		setDateTimeEnd(
			createMomentWithTimezone( dateTimeEnd, getTimezone() ).format( dateTimeDatabaseFormat ),
		);

		hasEventPastNotice();
	} );

	return (
		<DateTimeField
			id="gatherpress-datetime-end"
			label={ isAllDay ? __( 'Date end', 'gatherpress' ) : __( 'Date & time end', 'gatherpress' ) }
			value={ dateTimeEnd }
			timezone={ getTimezone() }
			onChange={ ( date ) => pickEnd( isAllDay ? toDayEnd( date ) : date ) }
			isDateOnly={ isAllDay }
			disabled={ frozen }
			describedBy={ frozen ? FROZEN_NOTE_ID : undefined }
		/>
	);
};

export default DateTimeEnd;
