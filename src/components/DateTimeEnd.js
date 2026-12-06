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
	toDayEnd,
	dateTimeLabelFormat,
	getTimezone,
	updateDateTimeEnd,
} from '../helpers/datetime';
import { getSettings } from '@wordpress/date';

/**
 * DateTimeEnd component for GatherPress.
 *
 * This component renders the end date and time selection in the editor.
 * It includes a DateTimeEndPicker for selecting the end date and time.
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
		setDateTimeEnd(
			createMomentWithTimezone( dateTimeEnd, getTimezone() ).format( dateTimeDatabaseFormat ),
		);

		hasEventPastNotice();
	} );

	return (
		<PanelRow>
			<Flex direction="column" gap="1">
				<FlexItem>
					<h3 style={ { marginBottom: 0 } }>
						<label
							id="gatherpress-datetime-end-label"
							htmlFor="gatherpress-datetime-end"
						>
							{ isAllDay
								? __( 'Date end', 'gatherpress' )
								: __( 'Date & time end', 'gatherpress' ) }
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
								id="gatherpress-datetime-end"
								disabled={ frozen }
								accessibleWhenDisabled
								aria-describedby={ frozen ? FROZEN_NOTE_ID : undefined }
								aria-labelledby="gatherpress-datetime-end-label gatherpress-datetime-end-value"
								onClick={ onToggle }
								aria-expanded={ isOpen }
								variant="link"
							>
								<span id="gatherpress-datetime-end-value">
									{ createMomentWithTimezone( dateTimeEnd, getTimezone() ).format(
										isAllDay ? dateLabelFormat() : dateTimeLabelFormat(),
									) }
								</span>
							</Button>
						) }
						renderContent={ () => (
							isAllDay ? (
								<DatePicker
									currentDate={ dateTimeEnd }
									onChange={ ( date ) => pickEnd( toDayEnd( date ) ) }
									startOfWeek={ getStartOfWeek() }
								/>
							) : (
								<DateTimePicker
									currentDate={ dateTimeEnd }
									onChange={ pickEnd }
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

export default DateTimeEnd;
