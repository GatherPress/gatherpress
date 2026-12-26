/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * Internal dependencies
 */
import { displayDateTime, getDefaultSeparator } from '@src/blocks/event-date/display-date-time';

/**
 * The site's settings, and what the server passes to the editor.
 *
 * @since TBD
 * @type {Object}
 */
let mockSite;

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( name ) => mockSite[ name ],
	getFromSettings: ( name ) => mockSite[ name ],
} ) );

const START = '2027-07-04 10:00:00';
const END = '2027-07-04 12:00:00';
const NEXT_DAY = '2027-07-05 12:00:00';
const ZONE = 'America/New_York';

beforeEach( () => {
	mockSite = {
		dateFormat: 'F j, Y',
		timeFormat: 'g:i a',
		showTimezone: false,
		nonTimeFormatChars: [ 'd', 'D', 'j', 'S', 'l', 'F', 'm', 'M', 'n', 'Y', 'P', 'T', ',' ],
		timeFormatChars: [ 'a', 'A', 'g', 'G', 'h', 'H', 'i', 'P', 'T' ],
	};
} );

describe( "An event's date", () => {
	it( 'names the day once, or both days when it ends on another', () => {
		expect( displayDateTime( START, END, ZONE ) ).toBe( 'July 4, 2027 10:00 am to 12:00 pm' );
		expect( displayDateTime( START, NEXT_DAY, ZONE ) ).toBe( 'July 4, 2027 10:00 am to July 5, 2027 12:00 pm' );
	} );

	it( 'keeps its end on another day when the site\'s format leaves out the day', () => {
		mockSite.dateFormat = 'F Y';

		expect( displayDateTime( START, NEXT_DAY, ZONE ) ).toBe( 'July 2027 10:00 am to July 2027 12:00 pm' );
		expect( displayDateTime( START, END, ZONE ) ).toBe( 'July 2027 10:00 am to 12:00 pm' );
	} );

	it( 'shows only its start or only its end', () => {
		expect( displayDateTime( START, undefined, ZONE ) ).toBe( 'July 4, 2027 10:00 am' );
		expect( displayDateTime( undefined, END, ZONE ) ).toBe( 'July 4, 2027 12:00 pm' );
	} );

	it( "uses the block's own formats and separator", () => {
		expect( displayDateTime( START, NEXT_DAY, ZONE, 'M j', 'M j', 'until' ) ).toBe( 'Jul 4 until Jul 5' );
	} );

	it( 'has no end when its format leaves no time to show on the same day', () => {
		expect( displayDateTime( START, END, ZONE, '', 'F j' ) ).toBe( 'July 4, 2027 10:00 am' );
	} );

	it( 'has no times when it is all day, even with a format that asks for them', () => {
		const allDay = ( end, format ) => displayDateTime( START, end, ZONE, format, format, '', '', true );

		expect( allDay( END, '' ) ).toBe( 'July 4, 2027' );
		expect( allDay( NEXT_DAY, 'M j g:i a' ) ).toBe( 'Jul 4 to Jul 5' );
	} );
} );

describe( "The time zone after an event's date", () => {
	const zone = ( showTimezone, preference, timezone = ZONE, end = END ) =>
		displayDateTime( START, end, timezone, 'g', 'g', '', showTimezone, false, preference )
			.replace( /^10( to 12)? ?/, '' );

	it( "is the event's choice, then the block's, then the site's", () => {
		expect( zone( 'no', 'always' ) ).toBe( 'EDT' );
		expect( zone( 'yes', 'never' ) ).toBe( '' );
		expect( zone( 'yes' ) ).toBe( 'EDT' );
		expect( zone( '' ) ).toBe( '' );

		mockSite.showTimezone = true;
		expect( zone( '' ) ).toBe( 'EDT' );
		expect( zone( 'no' ) ).toBe( '' );
	} );

	it( 'is an offset when the event has one, and works without an end', () => {
		expect( zone( 'yes', '', '+05:30' ) ).toBe( 'GMT+0530' );
		expect( zone( 'yes', '', '-08:00' ) ).toBe( 'GMT-0800' );
		expect( zone( 'yes', '', ZONE, null ) ).toBe( 'EDT' );
	} );
} );

it( 'reads the separator a site filters, even an empty one', () => {
	expect( getDefaultSeparator() ).toBe( 'to' );

	mockSite.datetimeSeparator = '';
	expect( getDefaultSeparator() ).toBe( '' );
} );
