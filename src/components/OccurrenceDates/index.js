/**
 * External dependencies
 */
import moment from 'moment';

/**
 * WordPress dependencies
 */
import {
	BaseControl,
	Button,
	DatePicker,
	DateTimePicker,
	Dropdown,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { dateLabelFormat, dateTimeLabelFormat } from '../../helpers/datetime';
import { getStartOfWeek, is12HourTime } from '../../helpers/editor';
import { getOccurrenceSeries } from '../../helpers/event';
import { withEnd, withStart } from './helpers';

/**
 * A date of an occurrence, and the picker that changes it.
 *
 * @since TBD
 *
 * @param {Object}   props          Component properties.
 * @param {string}   props.id       The button's ID.
 * @param {string}   props.label    What the date is.
 * @param {string}   props.value    The local date and time.
 * @param {boolean}  props.isAllDay Whether the occurrence is all day, so there is no time to pick.
 * @param {Function} props.onChange Called with the date and time picked.
 *
 * @return {JSX.Element} The control.
 */
const DateControl = ( { id, label, value, isAllDay, onChange } ) => (
	<Dropdown
		popoverProps={ { placement: 'bottom-end' } }
		renderToggle={ ( { isOpen, onToggle } ) => (
			<div>
				<BaseControl.VisualLabel id={ `${ id }-label` }>{ label }</BaseControl.VisualLabel>
				{ /* The label alone would replace the date as the button's name. */ }
				<Button
					id={ id }
					aria-labelledby={ `${ id }-label ${ id }` }
					aria-expanded={ isOpen }
					onClick={ onToggle }
					variant="link"
				>
					{ moment.utc( value ).format( isAllDay ? dateLabelFormat() : dateTimeLabelFormat() ) }
				</Button>
			</div>
		) }
		renderContent={ () =>
			isAllDay ? (
				<DatePicker currentDate={ value } onChange={ onChange } startOfWeek={ getStartOfWeek() } />
			) : (
				<DateTimePicker
					currentDate={ value }
					onChange={ onChange }
					is12Hour={ is12HourTime() }
					startOfWeek={ getStartOfWeek() }
				/>
			)
		}
	/>
);

/**
 * When one occurrence of a repeating event starts and ends.
 *
 * Moves only that occurrence. Its schedule's date is kept, so it can go back to it.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The controls, or null outside an occurrence's editor.
 */
const OccurrenceDates = () => {
	const { editPost, unlockPostSaving } = useDispatch( 'core/editor' );
	const { series, own, saved } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			series: getOccurrenceSeries( select ),
			own: editor.getEditedPostAttribute( 'gatherpress_dates' ),
			saved: editor.getCurrentPostAttribute( 'gatherpress_dates' ),
		};
	}, [] );

	if ( ! series?.scheduled ) {
		return null;
	}

	const { start, end, date, seconds } = series.scheduled;
	const scheduled = { start, end };
	const hasMoved = Boolean( own?.start );
	const dates = hasMoved ? own : scheduled;
	const isAllDay = Boolean( series.occurrence?.is_all_day );
	const startsElsewhere = dates.start !== ( saved?.start || start );

	const update = ( next ) => {
		const isScheduled = next.start === start && next.end === end;

		// Empty dates are the schedule's: the REST API doesn't save a field sent as null.
		editPost( { gatherpress_dates: isScheduled ? { start: '', end: '' } : next } );
		unlockPostSaving();
	};

	return (
		<VStack spacing={ 3 }>
			<DateControl
				id="gatherpress-occurrence-start"
				label={ isAllDay ? __( 'Date start', 'gatherpress' ) : __( 'Date & time start', 'gatherpress' ) }
				value={ dates.start }
				isAllDay={ isAllDay }
				onChange={ ( picked ) => update( withStart( dates, picked, isAllDay, seconds ) ) }
			/>
			<DateControl
				id="gatherpress-occurrence-end"
				label={ isAllDay ? __( 'Date end', 'gatherpress' ) : __( 'Date & time end', 'gatherpress' ) }
				value={ dates.end }
				isAllDay={ isAllDay }
				onChange={ ( picked ) => update( withEnd( dates, picked, isAllDay, seconds ) ) }
			/>
			{ hasMoved && (
				<>
					<p>
						{ sprintf(
							/* translators: %s: The date and time the repeating event's schedule gives the occurrence. */
							__( 'Scheduled for %s.', 'gatherpress' ),
							date,
						) }
					</p>
					<Button variant="link" onClick={ () => update( scheduled ) }>
						{ __( 'Use the scheduled date', 'gatherpress' ) }
					</Button>
				</>
			) }
			{ startsElsewhere && series.notifies && (
				<p>
					{ __(
						'A few minutes after the new date is published, people attending or on the waiting list get an email about it.',
						'gatherpress',
					) }
				</p>
			) }
		</VStack>
	);
};

export default OccurrenceDates;
