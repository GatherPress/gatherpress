/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getFromSettings } from '../../../helpers/editor-settings';
import { isDateFormat } from '../../../helpers/window-date';

/**
 * What an event shows before it opens for RSVPs: a sentence saying when it does.
 *
 * The date is a PHP date format in brackets, which the page and the editor's
 * preview fill in. An event that opens with the day shows only the date.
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
				const format = `${ getFromSettings( 'dateFormat' ) } ${ getFromSettings( 'timeFormat' ) }`;

				return sprintf(
					/* translators: %s: A date, or a date and time. */
					__( 'RSVPs open on %s.', 'gatherpress' ),
					// A site's format such as "Ymd" would read as a word in brackets.
					`[${ isDateFormat( format ) ? format : 'F j, Y g:i a' }]`,
				);
			},
		},
	],
];

export default NOT_OPEN_YET;
