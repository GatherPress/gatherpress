/**
 * WordPress dependencies
 */
import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import {
	dateTimeOffset,
	durationOptions,
	useMatchedDuration,
} from '../helpers/datetime';
import { useIsStartedSeries } from '../helpers/repeat';

/**
 * Duration component for GatherPress.
 *
 * This component allows users to select the duration of an event from predefined options.
 * It uses the `SelectControl` component to display a dropdown menu with duration options,
 * such as 1 hour, 1.5 hours, etc., as well as an option to set a custom end time.
 * The selected duration is managed through the WordPress data store and updated accordingly.
 *
 * When a duration is selected, the component calculates the new end time based on the
 * duration and updates the event's end date and time. It also updates the duration value
 * in the state.
 *
 * @since 0.31.0
 *
 * @return {JSX.Element} The rendered Duration React component.
 */
const Duration = () => {
	// Read the matched preset via the memoized hook rather than the raw
	// store value — only the matched preset reflects "the current end
	// equals start + N hours", which is what the SelectControl's display
	// needs to track. See `useMatchedDuration` for the #1607 context.
	const duration = useMatchedDuration();
	const frozen = useIsStartedSeries();
	const dispatch = useDispatch();
	const { setDateTimeEnd, setDuration } = dispatch( 'gatherpress/datetime' );
	return (
		<SelectControl
			__next40pxDefaultSize
			label={ __( 'Duration', 'gatherpress' ) }
			// Not `disabled`, which takes it out of the tab order, so keyboard users still reach the reason.
			aria-disabled={ frozen || undefined }
			// SelectControl ties its own help to the field, so the reason goes there.
			help={ frozen ? __( 'The first date has passed, so this can\'t change.', 'gatherpress' ) : undefined }
			value={
				durationOptions().some( ( option ) => option.value === duration )
					? duration
					: false
			}
			options={ durationOptions() }
			onChange={ ( value ) => {
				if ( frozen ) {
					return;
				}

				value = 'false' === value ? false : parseFloat( value );

				if ( value ) {
					setDateTimeEnd( dateTimeOffset( value ) );
				}

				setDuration( value );
			} }
		/>
	);
};

export default Duration;
