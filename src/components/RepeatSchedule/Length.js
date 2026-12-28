/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

/**
 * External dependencies
 */
import moment from 'moment';

/**
 * Internal dependencies
 */
import { dateTimeDatabaseFormat } from '../../helpers/datetime';
import { MAX_LENGTH, presetFor } from '../../helpers/repeat';
import DateTimeField from '../DateTimeField';
import DurationSelect from '../DurationSelect';

/**
 * The minutes in a day.
 *
 * @since TBD
 *
 * @type {number}
 */
const DAY = 1440;

/**
 * How long the occurrences of a new schedule last, with the same fields as the event's own length.
 *
 * The Duration dropdown, until the length is none of its presets or the
 * author chooses to set an end time, and then the end, for an occurrence on
 * the day the new schedule starts.
 *
 * @since TBD
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.start    The start of an occurrence, as `YYYY-MM-DD HH:mm`.
 * @param {number}   props.length   The length, in minutes.
 * @param {string}   props.timezone The event's timezone.
 * @param {Function} props.onChange Called with the length, in minutes.
 *
 * @return {JSX.Element} The field.
 */
const Length = ( { start, length, timezone, onChange } ) => {
	const [ setsEnd, setSetsEnd ] = useState( false );
	const preset = presetFor( length )?.value;

	if ( preset && ! setsEnd ) {
		return (
			<DurationSelect
				value={ preset }
				onChange={ ( hours ) => {
					if ( hours ) {
						onChange( Math.round( hours * 60 ) );
					} else {
						setSetsEnd( true );
					}
				} }
			/>
		);
	}

	// Read and counted in UTC, as clock times, so no timezone's clock change alters the length.
	const starts = moment.utc( start );

	return (
		<DateTimeField
			id="gatherpress-repeat-schedule-end"
			label={ __( 'Date & time end', 'gatherpress' ) }
			value={ starts.clone().add( length, 'minutes' ).format( dateTimeDatabaseFormat ) }
			timezone={ timezone }
			// It took the place of the dropdown that had focus, when the author chose to set the end.
			focusOnMount={ setsEnd }
			onChange={ ( end ) => {
				const minutes = moment.utc( end ).diff( starts, 'minutes' );

				// An end that isn't after the start is the next time the clock shows it, such as 1:00 am.
				onChange( Math.min( MAX_LENGTH, 0 < minutes ? minutes : DAY + ( minutes % DAY ) ) );
			} }
		/>
	);
};

export default Length;
