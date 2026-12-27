/**
 * WordPress dependencies
 */
import {
	Button,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getOccurrenceSeries } from '../../helpers/event';
import DateTimeField from '../DateTimeField';
import { withEnd, withStart } from './helpers';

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
			<DateTimeField
				id="gatherpress-occurrence-start"
				label={ isAllDay ? __( 'Date start', 'gatherpress' ) : __( 'Date & time start', 'gatherpress' ) }
				value={ dates.start }
				// The dates are local already, so no timezone may shift them.
				timezone="UTC"
				isDateOnly={ isAllDay }
				onChange={ ( picked ) => update( withStart( dates, picked, isAllDay, seconds ) ) }
			/>
			<DateTimeField
				id="gatherpress-occurrence-end"
				label={ isAllDay ? __( 'Date end', 'gatherpress' ) : __( 'Date & time end', 'gatherpress' ) }
				value={ dates.end }
				// The dates are local already, so no timezone may shift them.
				timezone="UTC"
				isDateOnly={ isAllDay }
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
