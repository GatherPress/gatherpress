/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getDefaultPlaceholder } from '../../../helpers/window-date';

/**
 * What an event shows once it closes for RSVPs, until it ends: a sentence saying when it did.
 *
 * The date is a PHP date format in brackets, which the page and the editor's
 * preview fill in. When it's a whole day, only the date shows.
 *
 * @since TBD
 *
 * @type {Array}
 */
const CLOSED = [
	[
		'core/paragraph',
		{
			// Read when the block is created, since the site's formats aren't there yet when this file loads.
			get content() {
				return sprintf(
					/* translators: %s: A date, or a date and time. */
					__( 'RSVPs closed on %s.', 'gatherpress' ),
					getDefaultPlaceholder(),
				);
			},
		},
	],
];

export default CLOSED;
