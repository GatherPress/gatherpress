/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	BaseControl,
	Button,
	DatePicker,
	Dropdown,
	SelectControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { useInstanceId } from '@wordpress/compose';
import { dateI18n, getSettings } from '@wordpress/date';
import { speak } from '@wordpress/a11y';

/**
 * External dependencies
 */
import moment from 'moment';

/**
 * Internal dependencies
 */
import { getStartOfWeek } from '../../helpers/editor';
import { dateFieldOrder, formatDate, maxYear, typedDate } from '../../helpers/repeat';

/**
 * A date's day, month and year, as the numbers its fields show.
 *
 * @since TBD
 *
 * @param {string} date A date, as `YYYY-MM-DD`.
 *
 * @return {Object} The `day`, `month` and `year`.
 */
const partsOf = ( date ) => {
	const [ year, month, day ] = date.split( '-' ).map( Number );

	return { day, month, year };
};

/**
 * The months, named in the site's language, for a select.
 *
 * @since TBD
 *
 * @return {Object[]} An option for each month, valued 1 to 12.
 */
const monthOptions = () =>
	Array.from( { length: 12 }, ( _, index ) => ( {
		value: String( index + 1 ),
		// Mid-month in UTC, so no timezone moves it to another month.
		label: dateI18n( 'F', `2001-${ String( index + 1 ).padStart( 2, '0' ) }-15T12:00:00Z`, true ),
	} ) );

/**
 * Day, month and year fields to type a date into, in the order of the site's date format.
 *
 * A number is read when its field is left or Enter is pressed, so a year
 * half typed isn't taken for the date. A date before the earliest one
 * allowed isn't applied, and the fields say so and keep what was typed,
 * so it can be corrected.
 *
 * Core has these fields only inside `TimePicker`, with its hours and
 * minutes. A date-only component from `@wordpress/components` should
 * replace this one when there is one.
 *
 * @since TBD
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.value    The date, as `YYYY-MM-DD`.
 * @param {string}   props.min      The earliest date allowed, as `YYYY-MM-DD`.
 * @param {Function} props.onChange Called with the typed date, as `YYYY-MM-DD`.
 *
 * @return {JSX.Element} The fields.
 */
const DateInputs = ( { value, min, onChange } ) => {
	const errorId = useInstanceId( DateInputs, 'gatherpress-repeat-schedule-date-error' );
	const [ typed, setTyped ] = useState( () => partsOf( value ) );
	const [ isTooEarly, setIsTooEarly ] = useState( false );
	const error = sprintf(
		/* translators: %s: A date. */
		__( 'Enter a date on or after %s.', 'gatherpress' ),
		formatDate( min ),
	);

	// A date picked from the calendar, or set elsewhere, replaces what was typed.
	useEffect( () => {
		setTyped( partsOf( value ) );
		setIsTooEarly( false );
	}, [ value ] );

	/**
	 * Read a changed field, and apply the date the fields now make.
	 *
	 * @since TBD
	 *
	 * @param {string} part  The field: `day`, `month` or `year`.
	 * @param {string} entry What the field holds.
	 *
	 * @return {void}
	 */
	const enter = ( part, entry ) => {
		const next = { ...typed, [ part ]: parseInt( entry, 10 ) };
		const date = typedDate( next );

		// A field left empty, or out of range, goes back to what it held.
		if ( null === date ) {
			return;
		}

		// The day shown is the one the date has, when the month is shorter than the day typed.
		setTyped( partsOf( date ) );
		setIsTooEarly( date < min );

		if ( date < min ) {
			// The message appears under fields the author may have moved on from, so it's announced.
			speak( error, 'assertive' );
			return;
		}

		if ( date !== value ) {
			onChange( date );
		}
	};
	const numberProps = {
		hideLabelFromVision: true,
		isPressEnterToChange: true,
		isDragEnabled: false,
		isShiftStepEnabled: false,
		spinControls: 'none',
		required: true,
		min: 1,
		__next40pxDefaultSize: true,
	};
	const fields = {
		day: (
			<div key="day" style={ { flex: '0 0 48px' } }>
				<NumberControl
					{ ...numberProps }
					label={ __( 'Day', 'gatherpress' ) }
					max={ 31 }
					value={ typed.day }
					onChange={ ( entry ) => enter( 'day', entry ) }
				/>
			</div>
		),
		month: (
			<div key="month" style={ { flex: '1 1 auto', minWidth: 0 } }>
				<SelectControl
					hideLabelFromVision
					label={ __( 'Month', 'gatherpress' ) }
					value={ String( typed.month ) }
					options={ monthOptions() }
					onChange={ ( entry ) => enter( 'month', entry ) }
					__next40pxDefaultSize
				/>
			</div>
		),
		year: (
			<div key="year" style={ { flex: '0 0 64px' } }>
				<NumberControl
					{ ...numberProps }
					label={ __( 'Year', 'gatherpress' ) }
					max={ maxYear() }
					value={ typed.year }
					onChange={ ( entry ) => enter( 'year', entry ) }
				/>
			</div>
		),
	};

	return (
		// A named group, so assistive technology announces "Date" with each of its fields.
		<fieldset
			aria-describedby={ isTooEarly ? errorId : undefined }
			style={ { border: 0, margin: 0, padding: 0 } }
		>
			<BaseControl.VisualLabel as="legend">{ __( 'Date', 'gatherpress' ) }</BaseControl.VisualLabel>
			<HStack spacing={ 2 } alignment="top">
				{ dateFieldOrder( getSettings().formats.date ).map( ( part ) => fields[ part ] ) }
			</HStack>
			{ isTooEarly && (
				<Text id={ errorId } isDestructive>
					{ error }
				</Text>
			) }
		</fieldset>
	);
};

/**
 * A date field that opens fields to type the date into, over the same date picker as the event's own dates.
 *
 * @since TBD
 *
 * @param {Object}   props             Component props.
 * @param {string}   props.label       The field's label.
 * @param {string}   props.value       The date, as `YYYY-MM-DD`.
 * @param {string}   props.min         The earliest date allowed, as `YYYY-MM-DD`.
 * @param {Function} props.onChange    Called with the picked or typed date, as `YYYY-MM-DD`.
 * @param {string}   props.describedBy The id of an element that describes the field, if any.
 *
 * @return {JSX.Element} The field.
 */
const DateField = ( { label, value, min, onChange, describedBy } ) => {
	const id = useInstanceId( DateField, 'gatherpress-repeat-schedule-date' );

	return (
		<BaseControl id={ id } label={ label }>
			<Dropdown
				popoverProps={ { placement: 'bottom-end' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						id={ id }
						variant="link"
						onClick={ onToggle }
						aria-expanded={ isOpen }
						aria-describedby={ describedBy }
						aria-label={ sprintf(
							/* translators: 1: A field's label. 2: A date. */
							__( '%1$s: %2$s', 'gatherpress' ),
							label,
							formatDate( value ),
						) }
					>
						{ formatDate( value ) }
					</Button>
				) }
				renderContent={ () => (
					<VStack spacing={ 4 }>
						<DateInputs value={ value } min={ min } onChange={ onChange } />
						<DatePicker
							currentDate={ value }
							isInvalidDate={ ( date ) => moment( date ).format( 'YYYY-MM-DD' ) < min }
							onChange={ ( date ) => onChange( moment( date ).format( 'YYYY-MM-DD' ) ) }
							startOfWeek={ getStartOfWeek() }
						/>
					</VStack>
				) }
			/>
		</BaseControl>
	);
};

export default DateField;
