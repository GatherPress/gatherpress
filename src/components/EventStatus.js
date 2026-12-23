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
import { getOccurrenceStatus, getStatusDescription, getStatusOptions } from '../helpers/event-status';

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
 * In one occurrence's editor, it sets the status of that occurrence, which wins over its
 * event's. The first option, an empty value, follows the event.
 *
 * @since 0.37.0
 * @since TBD    Sets the status of one occurrence of a repeating event.
 *
 * @return {JSX.Element} A select control for the event status.
 */
const EventStatus = () => {
	const { editPost, unlockPostSaving } = useDispatch( 'core/editor' );

	const status = useSelect(
		( select ) => select( 'core/editor' ).getEditedPostAttribute( 'gatherpress_status' ),
		[],
	);

	// The event's saved status, in one occurrence's editor.
	const eventStatus = useSelect( ( select ) => getOccurrenceSeries( select )?.status, [] );
	const isOccurrence = undefined !== eventStatus;
	const value = status || ( isOccurrence ? '' : 'scheduled' );
	const options = getStatusOptions();
	const followed = options.find( ( option ) => option.value === eventStatus );

	if ( isOccurrence ) {
		options.unshift( {
			value: '',
			label: sprintf(
				/* translators: %s: The event's status, such as "Postponed". */
				__( 'Same as the event (%s)', 'gatherpress' ),
				followed?.label ?? eventStatus,
			),
		} );
	}

	const updateStatus = useCallback(
		( newStatus ) => {
			editPost( { gatherpress_status: newStatus } );
			unlockPostSaving();
		},
		[ editPost, unlockPostSaving ],
	);

	return (
		<SelectControl
			__next40pxDefaultSize
			id={ EVENT_STATUS_ID }
			label={ isOccurrence ? __( 'Occurrence status', 'gatherpress' ) : __( 'Event status', 'gatherpress' ) }
			value={ value }
			onChange={ updateStatus }
			options={ options }
			help={ getStatusDescription( getOccurrenceStatus( value, eventStatus ) ) }
		/>
	);
};

export default EventStatus;
