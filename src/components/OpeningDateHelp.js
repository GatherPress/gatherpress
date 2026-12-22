/**
 * WordPress dependencies
 */
import { ExternalLink } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Explains the date in what shows before RSVPs open, with a link to the date formats.
 *
 * @since TBD
 *
 * @return {JSX.Element} The help text, for a control's `help`.
 */
const OpeningDateHelp = () => (
	<>
		{ __(
			'A date format in brackets, such as [F j, Y], shows when RSVPs open.',
			'gatherpress',
		) }
		<br />
		<ExternalLink href="https://wordpress.org/documentation/article/customize-date-and-time-format/">
			{ __( 'Date/time formatting documentation', 'gatherpress' ) }
		</ExternalLink>
	</>
);

export default OpeningDateHelp;
