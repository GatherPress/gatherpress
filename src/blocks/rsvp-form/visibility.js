/**
 * Internal dependencies
 */
import { getConfig } from '../../helpers/config';

/**
 * The rule for each state of an event that takes no RSVPs, though it hasn't passed.
 *
 * The server sends them from `Visibility::NO_RSVP_RULES`.
 *
 * @since TBD
 *
 * @return {Object<string, string>} The rules, by state.
 */
export const noRsvpRules = () =>
	getConfig( 'noRsvpRules', {
		canceled: 'whenCanceled',
		not_open_yet: 'whenNotOpenYet',
		closed: 'whenClosed',
	} );

/**
 * Whether a block is only for an event that takes no RSVPs.
 *
 * @since TBD
 *
 * @param {Object} visibility The visibility configuration object.
 *
 * @return {boolean} True if one of those states shows it.
 */
export const isNotice = ( visibility ) =>
	Object.values( noRsvpRules() ).some( ( rule ) => 'show' === visibility[ rule ] );

/**
 * Determines if a block should be hidden based on visibility rules and form state.
 *
 * This function implements the visibility logic for RSVP Form blocks, supporting
 * conditional display based on form submission success and the event's state: past, canceled, or not open yet or closed for RSVPs.
 *
 * Visibility rules:
 * - onSuccess: 'show' | 'hide' | '' (empty = always visible)
 *   - 'show' = show on success, hide before success
 *   - 'hide' = hide on success, show before success
 * - whenPast: 'show' | 'hide' | '' (empty = always visible)
 *   - 'show' = show when past, hide when not past
 *   - 'hide' = hide when past, show when not past
 * - whenCanceled: 'show' | 'hide' | '' (empty = see below)
 *   - 'show' = show when canceled, hide when not canceled
 *   - 'hide' = hide when canceled
 * - whenNotOpenYet: the same as whenCanceled, before the event opens for RSVPs
 * - whenClosed: the same as whenCanceled, once the event closes for RSVPs
 *
 * Precedence:
 * - When event is canceled, not open yet or closed: that state's rule decides; without
 *   it, blocks with onSuccess or whenPast are hidden, since the event takes no
 *   RSVPs, and so are blocks shown only in another of those states
 * - When event is past: whenPast takes precedence
 * - When event is not past: onSuccess is used (if set)
 * - Blocks with ONLY whenPast (no onSuccess) are hidden when not past if set to 'show'
 *
 * @param {Object} visibility                The visibility configuration object.
 * @param {string} visibility.onSuccess      Show/hide on form success ('show'|'hide'|'').
 * @param {string} visibility.whenPast       Show/hide when event has passed ('show'|'hide'|'').
 * @param {string} visibility.whenCanceled   Show/hide when event is canceled ('show'|'hide'|'').
 * @param {string} visibility.whenNotOpenYet Show/hide before the event opens for RSVPs ('show'|'hide'|'').
 * @param {string} visibility.whenClosed     Show/hide once the event closes for RSVPs ('show'|'hide'|'').
 * @param {string} formState                 Current form state ('default', 'success', 'past' or a key of noRsvpRules()).
 *
 * @return {boolean} True if block should be hidden, false if it should be shown.
 */
export const shouldHideBlock = ( visibility, formState ) => {
	const { onSuccess = '', whenPast = '' } = visibility;

	const isPast = 'past' === formState;
	const isSuccess = 'success' === formState;

	const noRsvpRule = noRsvpRules()[ formState ];

	if ( noRsvpRule ) {
		const rule = visibility[ noRsvpRule ];

		if ( rule ) {
			return 'show' !== rule;
		}

		return !! ( onSuccess || whenPast || isNotice( visibility ) );
	}

	// When event is past, check whenPast (takes precedence when past).
	if ( isPast && whenPast ) {
		return 'show' !== whenPast;
	}

	// A block meant only for an event that takes no RSVPs stays hidden otherwise.
	if ( isNotice( visibility ) ) {
		return true;
	}

	// When not past but block has ONLY whenPast setting (no onSuccess).
	// This handles blocks that should only appear after event has passed.
	if ( ! isPast && whenPast && ! onSuccess ) {
		return 'show' === whenPast; // Hide if set to show (because not past yet).
	}

	// Check onSuccess.
	if ( onSuccess ) {
		if ( isSuccess ) {
			return 'show' !== onSuccess;
		}
		// Not success: hide if set to show on success.
		return 'show' === onSuccess;
	}

	return false; // Default: visible.
};
