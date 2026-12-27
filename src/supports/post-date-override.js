/**
 * WordPress dependencies
 */
import { AlignmentControl, BlockControls, InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, Spinner, ToggleControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { displayDateTime } from '../blocks/event-date/display-date-time';
import { resolveEventDateData, withOccurrence } from '../blocks/event-date/helpers';
import { getFromSettings } from '../helpers/editor-settings';

/**
 * Whether a Date block shows its post's publish date, rather than its modified date or one picked by hand.
 *
 * WordPress binds a block saved before 6.9 to its date as the editor opens. So a block
 * without a binding or a date was just added, and WordPress's own edit gives it today's.
 *
 * @since TBD
 *
 * @param {Object} attributes The block's attributes.
 *
 * @return {boolean} True for the publish date.
 */
const isPublishDate = ( attributes ) => {
	const binding = attributes.metadata?.bindings?.datetime;

	return 'core/post-data' === binding?.source && 'date' === binding.args?.field;
};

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
	// WordPress 7.0 saves the alignment here. Later versions add its class to the block's props.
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
 * The Date block's settings that also apply to an event's date.
 *
 * They replace the block's own, which come with its edit. The date's format isn't
 * among them, as an event's date follows the site's.
 *
 * @since TBD
 *
 * @param {Object}   props               The component's props.
 * @param {Object}   props.attributes    The block's attributes.
 * @param {Function} props.setAttributes Changes the block's attributes.
 * @param {boolean}  props.hasTextAlign  Whether the block saves its own alignment, as in WordPress 7.0.
 *
 * @return {JSX.Element} The settings.
 */
const EventDateControls = ( { attributes, setAttributes, hasTextAlign } ) => (
	<>
		{ hasTextAlign && (
			<BlockControls group="block">
				<AlignmentControl
					value={ attributes.textAlign }
					onChange={ ( textAlign ) => setAttributes( { textAlign } ) }
				/>
			</BlockControls>
		) }
		<InspectorControls>
			<PanelBody title={ __( 'Settings', 'gatherpress' ) }>
				<ToggleControl
					label={ __( 'Link to event', 'gatherpress' ) }
					checked={ !! attributes.isLink }
					onChange={ ( isLink ) => setAttributes( { isLink } ) }
				/>
			</PanelBody>
		</InspectorControls>
	</>
);

/**
 * Wrap the Date block's edit, so it shows an event's date instead of its publish date when the site asks for that.
 *
 * Shows the event the block is in, such as a Query Loop row's, as
 * `Event\Setup::render_event_post_date_block()` does on the page.
 *
 * @since TBD
 *
 * @param {Function} BlockEdit    The block's edit.
 * @param {boolean}  hasTextAlign Whether the block saves its own alignment, as in WordPress 7.0.
 *
 * @return {Function} The edit, showing the event's date.
 */
export const withEventDate = ( BlockEdit, hasTextAlign = false ) =>
	function EventPostDateEdit( props ) {
		const { attributes, context, setAttributes } = props;
		const { postId, postType, queryId } = context;
		const showsEventDate = Boolean( getFromSettings( 'useEventDateForPublish' ) ) && isPublishDate( attributes );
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
			<>
				<EventDateControls
					attributes={ attributes }
					setAttributes={ setAttributes }
					hasTextAlign={ hasTextAlign }
				/>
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
			</>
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
	if ( 'core/post-date' !== name ) {
		return settings;
	}

	return {
		...settings,
		usesContext: [ ...( settings.usesContext ?? [] ), 'gatherpress/occurrence' ],
		edit: withEventDate( settings.edit, !! settings.attributes?.textAlign ),
	};
}

addFilter( 'blocks.registerBlockType', 'gatherpress/event-post-date', addEventDate );
