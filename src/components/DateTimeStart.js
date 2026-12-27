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
	toDayStart,
	dateTimeOffset,
	getTimezone,
	updateDateTimeStart,
	useMatchedDuration,
} from '../helpers/datetime';
import DateTimeField from './DateTimeField';

/**
 * DateTimeStart component for GatherPress.
 *
 * This component manages the selection of the start date and time. It uses
 * DateTimeField for the user to pick the date and time. The selected
 * values are formatted and saved. The component subscribes to the saveDateTime
 * function and triggers the hasEventPastNotice function to handle any event past notices.
 *
 * @since 0.27.0
 *
 * @return {JSX.Element} The rendered React component.
 */
const DateTimeStart = () => {
	// A started series' first date is history, so it can't be picked.
	const frozen = useIsStartedSeries();
	const dateTimeStart = useSelect(
		( select ) => select( 'gatherpress/datetime' ).getDateTimeStart(),
		[],
	);
	// An all-day event has no time to pick, and shows only its date.
	const isAllDay = useSelect(
		( select ) =>
			Boolean(
				select( 'core/editor' ).getEditedPostAttribute( 'meta' )
					?.gatherpress_is_all_day,
			),
		[],
	);
	// Use the memoized matched-preset hook so the gating below only fires
	// the auto-end-sync when the current end actually equals start + N
	// hours — same semantics as the previous getDuration selector, but
	// without that selector's per-call moment.tz comparison loop (#1607).
	const duration = useMatchedDuration();
	const { setDateTimeStart, setDateTimeEnd } = useDispatch(
		'gatherpress/datetime',
	);

	/**
	 * Set the start from a pick, unless the series has started since the picker opened.
	 *
	 * @since TBD
	 *
	 * @param {string} date The picked date.
	 *
	 * @return {void}
	 */
	const pickStart = ( date ) => {
		if ( ! frozen ) {
			updateDateTimeStart( date, setDateTimeStart, setDateTimeEnd );
		}
	};

	useEffect( () => {
		setDateTimeStart(
			createMomentWithTimezone( dateTimeStart, getTimezone() )
				.format( dateTimeDatabaseFormat ),
		);

		if ( duration ) {
			setDateTimeEnd( dateTimeOffset( duration ) );
		}

		hasEventPastNotice();
	}, [ dateTimeStart, duration, setDateTimeStart, setDateTimeEnd ] );

	return (
		<DateTimeField
			id="gatherpress-datetime-start"
			label={ isAllDay ? __( 'Date start', 'gatherpress' ) : __( 'Date & time start', 'gatherpress' ) }
			value={ dateTimeStart }
			timezone={ getTimezone() }
			onChange={ ( date ) => pickStart( isAllDay ? toDayStart( date ) : date ) }
			isDateOnly={ isAllDay }
			disabled={ frozen }
			describedBy={ frozen ? FROZEN_NOTE_ID : undefined }
		/>
	);
};

export default DateTimeStart;
