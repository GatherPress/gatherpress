/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { select } from '@wordpress/data';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/event-date/edit';

/**
 * What the tests change: the event, the site's settings, and where the block is.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = {};

/**
 * The attributes the block last saved.
 *
 * @since TBD
 * @type {Object}
 */
let saved;

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: () => mockState.event,
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => children,
	InspectorControls: ( { children } ) => children,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'event-date' } ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	__experimentalVStack: ( { children } ) => children,
	ExternalLink: () => null,
	PanelBody: ( { children } ) => children,
	RadioControl: ( { options, selected, onChange } ) => options.map( ( { label, value } ) => (
		<input
			key={ value }
			type="radio"
			aria-label={ label }
			checked={ selected === value }
			onChange={ () => onChange( value ) }
		/>
	) ),
	Spinner: () => <p>Loading</p>,
	TextControl: () => null,
	ToggleControl: ( { label, checked, disabled, onChange } ) => (
		<input
			type="checkbox"
			aria-label={ label }
			checked={ checked }
			disabled={ disabled }
			onChange={ () => onChange( ! checked ) }
		/>
	),
	ToolbarButton: ( { text, isPressed, onClick } ) => (
		<button aria-pressed={ isPressed } onClick={ onClick }>{ text }</button>
	),
	ToolbarGroup: ( { children } ) => children,
} ) );

jest.mock( '@src/components/DateTimeRange', () => () => <p>Date and time fields</p> );
jest.mock( '@src/components/FormatControl', () => ( { label, value, onChange } ) => (
	<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) => mockState.config[ key ],
	getFromSettings: ( key ) => mockState.settings[ key ],
} ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.5,
	isEventPostType: () => mockState.isEditingEvent,
} ) );
jest.mock( '@src/helpers/editor', () => ( { isInFSETemplate: () => mockState.isTemplate } ) );

/**
 * The block with its saved attributes.
 *
 * @since TBD
 *
 * @param {Object} props            The component's props.
 * @param {Object} props.attributes The attributes to start from.
 *
 * @return {JSX.Element} The block.
 */
const Block = ( { attributes } ) => {
	const [ current, setCurrent ] = useState( {
		displayType: 'both',
		startDateFormat: '',
		endDateFormat: '',
		separator: '',
		showTimezone: '',
		isLink: false,
		...attributes,
	} );

	saved = current;

	return (
		<Edit
			attributes={ current }
			setAttributes={ ( changes ) => setCurrent( { ...current, ...changes } ) }
			context={ {} }
			clientId="date"
		/>
	);
};

/**
 * Shows the block.
 *
 * @since TBD
 *
 * @param {Object} attributes The block's attributes.
 * @param {Object} event      What differs about the event.
 *
 * @return {Object} The render result.
 */
const show = ( attributes = {}, event = {} ) => {
	Object.assign( mockState.event, event );

	return render( <Block attributes={ attributes } /> );
};

/**
 * The date the block shows.
 *
 * @since TBD
 *
 * @return {string} The date.
 */
const shownDate = () => screen.getByTestId( 'event-date' )
	.querySelector( '.gatherpress-event-date__datetime' ).textContent;

beforeEach( () => {
	select.mockReturnValue( { getTimezone: () => 'America/New_York' } );
	Object.assign( mockState, {
		// The characters PHP sends, to tell a date from a time.
		config: {
			timeFormatChars: [ ...'aABgGhHisuveIOPpTZcrU' ],
			nonTimeFormatChars: [ ...'dDjlNSwzWFmMntLoXxYyeIOPpTZcrU,' ],
		},
		isEditingEvent: false,
		isTemplate: false,
		settings: { dateFormat: 'F j, Y', timeFormat: 'g:i a', showTimezone: false, showViewerTimezone: true },
		event: {
			dateTimeStart: '2099-07-06 18:00:00',
			dateTimeEnd: '2099-07-06 20:00:00',
			timezone: 'America/New_York',
			isAllDay: false,
			timezonePreference: '',
			status: '',
			isLoading: false,
			isValidEvent: true,
		},
	} );
} );

describe( 'The date in the Event Date block', () => {
	it( 'shows only the time of an end on the same day', () => {
		show();

		expect( shownDate() ).toBe( 'July 6, 2099 6:00 pm to 8:00 pm' );
	} );

	it( 'shows the whole end of an event that lasts more than a day', () => {
		show( {}, { dateTimeEnd: '2099-07-07 01:00:00' } );

		expect( shownDate() ).toBe( 'July 6, 2099 6:00 pm to July 7, 2099 1:00 am' );
	} );

	it( 'leaves out the end when its format has no time to show on the same day', () => {
		show( { endDateFormat: 'F j' } );

		expect( shownDate() ).toBe( 'July 6, 2099 6:00 pm' );
	} );

	it( 'shows the formats and separator the block sets', () => {
		show(
			{ startDateFormat: 'M j', endDateFormat: 'M j', separator: '–' },
			{ dateTimeEnd: '2099-07-08 01:00:00' },
		);

		expect( shownDate() ).toBe( 'Jul 6 – Jul 8' );
	} );

	it( 'shows an all-day event without times, even in a format with one', () => {
		show( { startDateFormat: 'M j g:i a' }, { isAllDay: true } );

		expect( shownDate() ).toBe( 'Jul 6' );
	} );

	it( 'shows both days of an all-day event that lasts more than one', () => {
		show( {}, { isAllDay: true, dateTimeEnd: '2099-07-07 23:59:59' } );

		expect( shownDate() ).toBe( 'July 6, 2099 to July 7, 2099' );
	} );

	it.each( [
		[ 'the event always shows it', 'always', 'no', false, ' EDT' ],
		[ 'the event never shows it', 'never', 'yes', true, '' ],
		[ 'the block shows it', '', 'yes', false, ' EDT' ],
		[ 'the block hides it', '', 'no', true, '' ],
		[ 'the site shows it', '', '', true, ' EDT' ],
	] )( 'follows the time zone choice when %s', ( choice, timezonePreference, showTimezone, showsOnSite, zone ) => {
		mockState.settings.showTimezone = showsOnSite;
		show( { showTimezone }, { timezonePreference } );

		expect( shownDate() ).toBe( `July 6, 2099 6:00 pm to 8:00 pm${ zone }` );
	} );

	it( 'shows a UTC offset as a time zone', () => {
		show( { showTimezone: 'yes' }, { timezone: '+05:30' } );

		expect( shownDate() ).toBe( 'July 6, 2099 6:00 pm to 8:00 pm GMT+0530' );
	} );

	it( 'shows the time zone after a start or an end alone', () => {
		const { unmount } = show( { displayType: 'start', showTimezone: 'yes' } );

		expect( shownDate() ).toBe( 'July 6, 2099 6:00 pm EDT' );
		unmount();

		show( { displayType: 'end', showTimezone: 'yes' } );
		expect( shownDate() ).toBe( 'July 6, 2099 8:00 pm EDT' );
	} );
} );

describe( 'An Event Date block without an event', () => {
	it( 'waits for the event to load', () => {
		show( {}, { isLoading: true } );

		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();
	} );

	it( 'is dimmed and shows an hour from now', () => {
		jest.useFakeTimers( { now: new Date( '2099-03-02T15:00:00Z' ) } );
		show( {}, { dateTimeStart: undefined, dateTimeEnd: undefined, timezone: undefined, isValidEvent: false } );

		expect( screen.getByTestId( 'event-date' ) ).toHaveStyle( { opacity: 0.5 } );
		expect( shownDate() ).toMatch( /^March 2, 2099 \d+:00 [ap]m to \d+:00 [ap]m$/ );
		jest.useRealTimers();
	} );

	it( "isn't dimmed in a template", () => {
		mockState.isTemplate = true;
		show( {}, { isValidEvent: false } );

		expect( screen.getByTestId( 'event-date' ) ).toHaveStyle( { opacity: 1 } );
	} );
} );

describe( "The Event Date block's settings", () => {
	it.each( [
		[ 'both', 'Start', 'end' ],
		[ 'end', 'Start', 'both' ],
		[ 'start', 'Start', 'start' ],
		[ 'both', 'End', 'start' ],
		[ 'start', 'End', 'both' ],
		[ 'end', 'End', 'end' ],
	] )( 'from showing "%s", the %s button leads to "%s", never to no date', ( from, button, to ) => {
		show( { displayType: from } );
		fireEvent.click( screen.getByRole( 'button', { name: button } ) );

		expect( saved.displayType ).toBe( to );
	} );

	it( 'shows only the date chosen under Display, and its format', () => {
		show();
		fireEvent.click( screen.getByRole( 'radio', { name: 'End date only' } ) );

		expect( shownDate() ).toBe( 'July 6, 2099 8:00 pm' );
		expect( screen.queryByLabelText( 'Start date format' ) ).toBeNull();

		fireEvent.click( screen.getByRole( 'radio', { name: 'Start date only' } ) );
		expect( screen.queryByLabelText( 'End date format' ) ).toBeNull();
	} );

	it( 'shows the date in the formats that are typed', () => {
		show( {}, { dateTimeEnd: '2099-07-08 20:00:00' } );
		fireEvent.change( screen.getByLabelText( 'Start date format' ), { target: { value: 'M j' } } );
		fireEvent.change( screen.getByLabelText( 'End date format' ), { target: { value: 'M j, Y' } } );

		expect( shownDate() ).toBe( 'Jul 6 to Jul 8, 2099' );
	} );

	it( 'turns the time zone and the viewer\'s own time on and off', () => {
		show();
		const viewerTime = screen.getByRole( 'checkbox', { name: 'Show viewer local time' } );
		const timezone = screen.getByRole( 'checkbox', { name: 'Append time zone' } );

		expect( viewerTime ).toBeDisabled();

		fireEvent.click( timezone );
		fireEvent.click( viewerTime );
		expect( saved ).toMatchObject( { showTimezone: 'yes', showViewerTime: true } );
		expect( viewerTime ).toBeChecked();

		fireEvent.click( timezone );
		expect( saved.showTimezone ).toBe( 'no' );
		expect( viewerTime ).not.toBeChecked();
	} );

	it( "has the event's own date fields only while editing an event", () => {
		const { unmount } = show();

		expect( screen.queryByText( 'Date and time fields' ) ).toBeNull();
		unmount();

		mockState.isEditingEvent = true;
		show();
		expect( screen.getByText( 'Date and time fields' ) ).toBeInTheDocument();
	} );
} );
