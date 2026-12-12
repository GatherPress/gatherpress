/**
 * WordPress dependencies
 */
import {
	Button,
	DateTimePicker,
	DatePicker,
	Dropdown,
	Flex,
	FlexItem,
	PanelRow,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getStartOfWeek } from '../helpers/editor';
import { hasEventPastNotice } from '../helpers/event';
import { FROZEN_NOTE_ID, useIsStartedSeries } from '../helpers/repeat';
import {
	createMomentWithTimezone,
	dateTimeDatabaseFormat,
	dateLabelFormat,
	toDayStart,
	dateTimeLabelFormat,
	dateTimeOffset,
	getTimezone,
	updateDateTimeStart,
	useMatchedDuration,
} from '../helpers/datetime';
import { getSettings } from '@wordpress/date';

/**
 * DateTimeStart component for GatherPress.
 *
 * This component manages the selection of the start date and time. It uses
 * DateTimeStartPicker for the user to pick the date and time. The selected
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
	const settings = getSettings();
	const is12HourTime = /a(?!\\)/i.test(
		settings.formats.time
			.toLowerCase()
			.replaceAll( '\\\\', '' )
			.split( '' )
			.reverse()
			.join( '' ),
	);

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
		<PanelRow>
			<Flex direction="column" gap="1">
				<FlexItem>
					<h3 style={ { marginBottom: 0 } }>
						<label
							id="gatherpress-datetime-start-label"
							htmlFor="gatherpress-datetime-start"
						>
							{ isAllDay
								? __( 'Date start', 'gatherpress' )
								: __( 'Date & time start', 'gatherpress' ) }
						</label>
					</h3>
				</FlexItem>
				<FlexItem>
					<Dropdown
						popoverProps={ { placement: 'bottom-end' } }
						renderToggle={ ( { isOpen, onToggle } ) => (
							// The label alone would replace the date as the
							// button's name; name it with the label and the date.
							<Button
								id="gatherpress-datetime-start"
								disabled={ frozen }
								accessibleWhenDisabled
								aria-describedby={ frozen ? FROZEN_NOTE_ID : undefined }
								aria-labelledby="gatherpress-datetime-start-label gatherpress-datetime-start-value"
								onClick={ onToggle }
								aria-expanded={ isOpen }
								variant="link"
							>
								<span id="gatherpress-datetime-start-value">
									{ createMomentWithTimezone( dateTimeStart, getTimezone() ).format(
										isAllDay ? dateLabelFormat() : dateTimeLabelFormat(),
									) }
								</span>
							</Button>
						) }
						renderContent={ () => (
							isAllDay ? (
								<DatePicker
									currentDate={ dateTimeStart }
									onChange={ ( date ) => pickStart( toDayStart( date ) ) }
									startOfWeek={ getStartOfWeek() }
								/>
							) : (
								<DateTimePicker
									currentDate={ dateTimeStart }
									onChange={ pickStart }
									is12Hour={ is12HourTime }
									startOfWeek={ getStartOfWeek() }
								/>
							)
						) }
					/>
				</FlexItem>
			</Flex>
		</PanelRow>
	);
};

export default DateTimeStart;
