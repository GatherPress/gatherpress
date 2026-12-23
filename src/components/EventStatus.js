/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { SelectControl } from '@wordpress/components';
import { useCallback } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getOccurrenceSeries } from '../helpers/event';
import { getOccurrenceStatus, getDefaultStatus, getStatusDescription, getStatusOptions } from '../helpers/event-status';

/**
 * The ID of the event status select, so other controls can move focus to it.
 *
 * @since TBD
 *
 * @type {string}
 */
export const EVENT_STATUS_ID = 'gatherpress-event-status';

/**
 * EventStatus component.
 *
 * Operational status of an event, offering whatever statuses PHP publishes.
 *
 * Stored in the `_gatherpress_event_status` taxonomy so events can be filtered
 * by status, and read and written here as a plain slug through the
 * `gatherpress_status` REST field, so this stays a SelectControl rather than a
 * term-id round trip.
 *
 * In one occurrence's editor, it sets the status of that occurrence. The default status
 * follows the repeating event's, and every occurrence of a canceled event is canceled.
 *
 * @since 0.37.0
 * @since TBD    Sets the status of one occurrence of a repeating event.
 *
 * @return {JSX.Element} A select control for the event status.
 */
const EventStatus = () => {
	const { editPost, unlockPostSaving } = useDispatch( 'core/editor' );

	const status = useSelect(
		( select ) =>
			select( 'core/editor' ).getEditedPostAttribute(
				'gatherpress_status',
			) || 'scheduled',
		[],
	);

	// The event's saved status, in one occurrence's editor.
	const eventStatus = useSelect( ( select ) => getOccurrenceSeries( select )?.status, [] );
	const isDate = undefined !== eventStatus;
	const isEventCanceled = 'canceled' === eventStatus;
	const defaultStatus = getDefaultStatus();
	const options = getStatusOptions();
	const followed = options.find( ( { value } ) => value === eventStatus );

	const updateStatus = useCallback(
		( value ) => {
			editPost( { gatherpress_status: value } );
			unlockPostSaving();
		},
		[ editPost, unlockPostSaving ],
	);

	return (
		<SelectControl
			__next40pxDefaultSize
			id={ EVENT_STATUS_ID }
			label={ isDate ? __( 'Occurrence status', 'gatherpress' ) : __( 'Event status', 'gatherpress' ) }
			value={ isEventCanceled ? defaultStatus : status }
			disabled={ isEventCanceled }
			onChange={ updateStatus }
			options={
				followed && defaultStatus !== eventStatus
					? options.map( ( option ) =>
						defaultStatus === option.value
							? {
								...option,
								label: sprintf(
									/* translators: %s: The event's status, such as "Postponed". */
									__( 'Same as the event (%s)', 'gatherpress' ),
									followed.label,
								),
							}
							: option,
					)
					: options
			}
			help={
				isEventCanceled
					? __( 'The event is canceled, and so are all of its occurrences.', 'gatherpress' )
					: getStatusDescription( isDate ? getOccurrenceStatus( status, eventStatus ) : status )
			}
		/>
	);
};

export default EventStatus;
