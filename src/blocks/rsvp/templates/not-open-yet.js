/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getDefaultPlaceholder } from '../../../helpers/window-date';

/**
 * What an event shows before it opens for RSVPs: a sentence saying when it does.
 *
 * The date is a PHP date format in brackets, which the page and the editor's
 * preview fill in. When it's a whole day, only the date shows.
 *
 * @since TBD
 *
 * @type {Array}
 */
const NOT_OPEN_YET = [
	[
		'core/paragraph',
		{
			// Read when the block is created, since the site's formats aren't there yet when this file loads.
			get content() {
				return sprintf(
					/* translators: %s: A date, or a date and time. */
					__( 'RSVPs open on %s.', 'gatherpress' ),
					getDefaultPlaceholder(),
				);
			},
		},
	],
];

export default NOT_OPEN_YET;
