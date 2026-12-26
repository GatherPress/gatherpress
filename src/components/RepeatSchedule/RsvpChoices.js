/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	SelectControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';

/**
 * An occurrence's label, with how many RSVPs it has when it has any.
 *
 * @since TBD
 *
 * @param {Object} occurrence       An occurrence from the preview.
 * @param {string} occurrence.label The occurrence's date, as people read it.
 * @param {number} occurrence.rsvps How many RSVPs it has.
 *
 * @return {string} Such as "December 18, 2026 7:00 pm (3 RSVPs)".
 */
export const occurrenceWithRsvps = ( { label, rsvps } ) =>
	rsvps
		? sprintf(
			/* translators: 1: The occurrence's date. 2: How many RSVPs it has, such as "3 RSVPs". */
			__( '%1$s (%2$s)', 'gatherpress' ),
			label,
			sprintf(
				/* translators: %d: A number of RSVPs. */
				_n( '%d RSVP', '%d RSVPs', rsvps, 'gatherpress' ),
				rsvps,
			),
		)
		: label;

/**
 * What happens to one removed occurrence's RSVPs.
 *
 * @since TBD
 *
 * @param {Object|null|undefined} choices The choices made, as the field's `rsvps`.
 * @param {string}                id      The occurrence's recurrence ID.
 *
 * @return {string} The occurrence's own choice, or else the whole change's, which is to keep them until one is made.
 */
export const choiceFor = ( choices, id ) => choices?.occurrences?.[ id ] ?? choices?.default ?? 'keep';

/**
 * What a choice does with one removed occurrence's RSVPs.
 *
 * @since TBD
 *
 * @param {string} choice             The choice.
 * @param {Object} occurrence         The removed occurrence.
 * @param {Object} occurrence.targets The occurrence each choice moves its RSVPs to, or null for none.
 *
 * @return {string} Such as "RSVPs move to January 8, 2027 7:00 pm.".
 */
export const outcome = ( choice, { targets } ) => {
	if ( 'keep' === choice ) {
		return __( 'RSVPs stay with this removed occurrence.', 'gatherpress' );
	}

	if ( 'cancel' === choice ) {
		return __( 'RSVPs are canceled.', 'gatherpress' );
	}

	return targets[ choice ]
		? sprintf(
			/* translators: %s: An occurrence's date. */
			__( 'RSVPs move to %s.', 'gatherpress' ),
			targets[ choice ].label,
		)
		: __( 'There is no occurrence to move to, so RSVPs are canceled.', 'gatherpress' );
};

/**
 * What happens to the RSVPs of the occurrences a schedule change removes.
 *
 * One choice covers the whole change, and each occurrence can have its own.
 *
 * @since TBD
 *
 * @param {Object}      props             Component props.
 * @param {Object[]}    props.occurrences The removed occurrences whose RSVPs can move, from the preview.
 * @param {Object|null} props.choices     The choices made, as the field's `rsvps`.
 * @param {Function}    props.onChange    Called with the changed choices.
 *
 * @return {JSX.Element} The controls.
 */
const RsvpChoices = ( { occurrences, choices, onChange } ) => {
	const options = [
		{ value: 'keep', label: __( 'Keep as they are', 'gatherpress' ) },
		{ value: 'same_month', label: __( 'Move within the same month', 'gatherpress' ) },
		{ value: 'next', label: __( 'Move to the next occurrence', 'gatherpress' ) },
		{ value: 'cancel', label: __( 'Cancel', 'gatherpress' ) },
	];
	const notifies = occurrences.some( ( { id } ) => 'keep' !== choiceFor( choices, id ) );

	/**
	 * Choose for one occurrence, or go back to the choice for the whole change.
	 *
	 * @since TBD
	 *
	 * @param {string} id     The occurrence's recurrence ID.
	 * @param {string} choice The choice, or an empty string for the whole change's.
	 *
	 * @return {void}
	 */
	const chooseFor = ( id, choice ) => {
		const own = { ...choices?.occurrences };

		delete own[ id ];
		onChange( { ...choices, occurrences: choice ? { ...own, [ id ]: choice } : own } );
	};

	return (
		<VStack
			spacing={ 3 }
			role="group"
			aria-label={ __( 'RSVPs to removed occurrences', 'gatherpress' ) }
		>
			<SelectControl
				label={ __( 'RSVPs to removed occurrences', 'gatherpress' ) }
				value={ choices?.default ?? 'keep' }
				options={ options }
				onChange={ ( choice ) => onChange( { ...choices, default: choice } ) }
				__next40pxDefaultSize
			/>
			{ occurrences.map( ( occurrence ) => (
				<SelectControl
					key={ occurrence.id }
					label={ occurrenceWithRsvps( occurrence ) }
					help={ outcome( choiceFor( choices, occurrence.id ), occurrence ) }
					value={ choices?.occurrences?.[ occurrence.id ] ?? '' }
					options={ [
						{ value: '', label: __( 'Same as the choice above', 'gatherpress' ) },
						...options,
					] }
					onChange={ ( choice ) => chooseFor( occurrence.id, choice ) }
					__next40pxDefaultSize
				/>
			) ) }
			{ notifies && (
				<Text variant="muted">
					{ __(
						'Attendees and people on the waiting list whose RSVPs move or are canceled get an email once you save. When an occurrence is full, RSVPs moved to it go on its waiting list.',
						'gatherpress',
					) }
				</Text>
			) }
		</VStack>
	);
};

export default RsvpChoices;
