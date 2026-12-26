/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { Spinner } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import { displayDateTime } from '../blocks/event-date/display-date-time';
import { resolveEventDateData, withOccurrence } from '../blocks/event-date/helpers';
import { getFromSettings } from '../helpers/editor-settings';

/**
 * Whether a Date block shows when its post was last modified, which stays as it is.
 *
 * @since TBD
 *
 * @param {Object} attributes The block's attributes.
 *
 * @return {boolean} True for a modified date.
 */
const isModifiedDate = ( attributes ) =>
	'modified' === ( attributes.metadata?.bindings?.datetime?.args?.field ?? attributes.displayType );

/**
 * An event's date, in place of its publish date.
 *
 * @since TBD
 *
 * @param {Object}             props            The component's props.
 * @param {string|JSX.Element} props.date       The formatted date.
 * @param {Object}             props.attributes The block's attributes.
 *
 * @return {JSX.Element} The date.
 */
const EventDate = ( { date, attributes } ) => {
	const { isLink, textAlign } = attributes;
	const blockProps = useBlockProps( { className: textAlign && `has-text-align-${ textAlign }` } );

	return (
		<div { ...blockProps }>
			{ isLink ? (
				<a href="#post-date-pseudo-link" onClick={ ( event ) => event.preventDefault() }>
					{ date }
				</a>
			) : (
				date
			) }
		</div>
	);
};

/**
 * Wrap the Date block's edit, so it shows an event's date instead of its publish date when the site asks for that.
 *
 * Shows the event the block is in, such as a Query Loop row's, as
 * `Event\Setup::render_event_post_date_block()` does on the page.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit The block's edit.
 *
 * @return {Function} The edit, showing the event's date.
 */
export const withEventDate = ( BlockEdit ) =>
	function EventPostDateEdit( props ) {
		const { attributes, context } = props;
		const { postId, postType, queryId } = context;
		const showsEventDate = Boolean( getFromSettings( 'useEventDateForPublish' ) ) && ! isModifiedDate( attributes );
		const data = useSelect(
			( select ) => ( showsEventDate ? resolveEventDateData( select, postType, queryId, postId, false ) : {} ),
			[ showsEventDate, postType, queryId, postId ],
		);
		const { dateTimeStart, dateTimeEnd, timezone, isAllDay, timezonePreference, isLoading } =
			withOccurrence( data, context[ 'gatherpress/occurrence' ], postId );

		// Neither date until the event loads, rather than its publish date first.
		if ( isLoading ) {
			return <EventDate date={ <Spinner /> } attributes={ {} } />;
		}

		if ( ! showsEventDate || ! dateTimeStart ) {
			return <BlockEdit { ...props } />;
		}

		return (
			<EventDate
				date={ displayDateTime(
					dateTimeStart,
					dateTimeEnd,
					timezone,
					'',
					'',
					'',
					'',
					isAllDay,
					timezonePreference,
				) }
				attributes={ attributes }
			/>
		);
	};

/**
 * Give the Date block a list row's occurrence, and an edit that shows an event's date.
 *
 * @since TBD
 *
 * @param {Object} settings The block's settings.
 * @param {string} name     The block's name.
 *
 * @return {Object} The settings.
 */
export function addEventDate( settings, name ) {
	// Core registers a block's deprecated versions through the same filter, without an edit.
	if ( 'core/post-date' !== name || ! settings.edit ) {
		return settings;
	}

	return {
		...settings,
		usesContext: [ ...( settings.usesContext ?? [] ), 'gatherpress/occurrence' ],
		edit: withEventDate( settings.edit ),
	};
}

addFilter( 'blocks.registerBlockType', 'gatherpress/event-post-date', addEventDate );
