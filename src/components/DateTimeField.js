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
import { getSettings } from '@wordpress/date';
import { useEffect, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getStartOfWeek } from '../helpers/editor';
import {
	createMomentWithTimezone,
	dateLabelFormat,
	dateTimeLabelFormat,
} from '../helpers/datetime';

/**
 * A date and time, as a button that opens a picker.
 *
 * It holds no state, so an event's start and end and a repeat schedule's share it.
 *
 * @since TBD
 *
 * @param {Object}   props               Component props.
 * @param {string}   props.id            The button's id.
 * @param {string}   props.label         The label.
 * @param {string}   props.value         The date and time, as `YYYY-MM-DD HH:mm:ss`.
 * @param {string}   props.timezone      The timezone they are in.
 * @param {Function} props.onChange      Called with the date and time picked.
 * @param {boolean}  props.isDateOnly    Whether only the date is shown and picked.
 * @param {boolean}  props.disabled      Whether it can't change.
 * @param {string}   props.describedBy   The id of an element that describes the field, if any.
 * @param {Function} props.isInvalidDate Whether a date can't be picked, given it. Every date can by default.
 * @param {boolean}  props.focusOnMount  Whether the button takes focus when the field appears.
 *
 * @return {JSX.Element} The field.
 */
const DateTimeField = ( {
	id,
	label,
	value,
	timezone,
	onChange,
	isDateOnly,
	disabled,
	describedBy,
	isInvalidDate,
	focusOnMount,
} ) => {
	const buttonRef = useRef();

	useEffect( () => {
		if ( focusOnMount ) {
			buttonRef.current.focus();
		}
		// Only when it appears, not when the reason to focus it changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const settings = getSettings();
	const is12HourTime = /a(?!\\)/i.test(
		settings.formats.time
			.toLowerCase()
			.replaceAll( '\\\\', '' )
			.split( '' )
			.reverse()
			.join( '' ),
	);

	return (
		<PanelRow>
			<Flex direction="column" gap="1">
				<FlexItem>
					<h3 style={ { marginBottom: 0 } }>
						<label id={ `${ id }-label` } htmlFor={ id }>
							{ label }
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
								ref={ buttonRef }
								id={ id }
								disabled={ disabled }
								accessibleWhenDisabled
								aria-describedby={ describedBy }
								aria-labelledby={ `${ id }-label ${ id }-value` }
								onClick={ onToggle }
								aria-expanded={ isOpen }
								variant="link"
							>
								<span id={ `${ id }-value` }>
									{ createMomentWithTimezone( value, timezone ).format(
										isDateOnly ? dateLabelFormat() : dateTimeLabelFormat(),
									) }
								</span>
							</Button>
						) }
						renderContent={ () => (
							isDateOnly ? (
								<DatePicker
									currentDate={ value }
									onChange={ onChange }
									isInvalidDate={ isInvalidDate }
									startOfWeek={ getStartOfWeek() }
								/>
							) : (
								<DateTimePicker
									currentDate={ value }
									onChange={ onChange }
									isInvalidDate={ isInvalidDate }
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

export default DateTimeField;
