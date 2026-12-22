/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn(),
	getFromSettings: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import { getFromConfig } from '@src/helpers/editor-settings';
import { fillOpeningDate, getOpening } from '@src/helpers/opening-date';

const START = '2099-01-05 19:00:00';
const ZONE = 'America/New_York';

describe( 'opening date', () => {
	beforeEach( () => {
		getFromConfig.mockImplementation(
			( key ) =>
				( {
					timeFormatChars: [ 'a', 'A', 'g', 'G', 'h', 'H', 'i', 'P', 'T' ],
					nonTimeFormatChars: [ 'd', 'D', 'j', 'S', 'l', 'F', 'm', 'M', 'n', 'Y', 'P', 'T', ',' ],
				} )[ key ],
		);
	} );

	it( 'counts hours to the minute and days to the start of the day', () => {
		expect( getOpening( '2*1', START, ZONE, true ) ).toEqual( {
			date: '2099-01-05T22:00:00.000Z',
			timezone: ZONE,
			isExact: true,
			showTimezone: true,
		} );
		expect( getOpening( '2*168', START, ZONE, false ) ).toMatchObject( {
			date: '2098-12-22T05:00:00.000Z',
			isExact: false,
		} );
	} );

	it( 'has nothing without an offset or a start', () => {
		expect( getOpening( undefined, START, ZONE ) ).toBeNull();
		expect( getOpening( '', START, ZONE ) ).toBeNull();
		expect( getOpening( '2*1', undefined, ZONE ) ).toBeNull();
		expect( fillOpeningDate( 'On [Y]', null ) ).toBe( 'On [Y]' );
	} );

	it( 'shows only the date when RSVPs open with the day', () => {
		const opening = getOpening( '30*24', START, ZONE, true );

		expect( fillOpeningDate( '<b>[F j, Y g:i a]</b> [g:i a]', opening ) ).toBe(
			'<b>December 6, 2098</b> 12:00 am',
		);
	} );

	it( 'adds the timezone to a time when the event shows it', () => {
		const text = '[F j \\a\\t g:i a], [g:i a P], [F j]';

		expect( fillOpeningDate( text, getOpening( '2*1', START, ZONE, true ) ) ).toBe(
			'January 5 at 5:00 pm EST, 5:00 pm -05:00, January 5',
		);
		expect( fillOpeningDate( '[g:i a]', getOpening( '2*1', START, ZONE, false ) ) ).toBe( '5:00 pm' );
	} );

	it( 'reads a non-breaking space in a format, and brackets in any attribute as they are', () => {
		const opening = getOpening( '30*24', START, ZONE, true );

		expect( fillOpeningDate( '[F&nbsp;j]', opening ) ).toBe( 'December\u00a06' );
		expect( fillOpeningDate( '<a title=">[Y]">[Y]</a>', opening ) ).toBe( '<a title=">[Y]">2098</a>' );
	} );

	it( 'leaves words and tags alone', () => {
		const text = '<a href="?a[Y]=1">[date]</a> [gallery] [x] [1] [US]';

		expect( fillOpeningDate( text, getOpening( '2*1', START, ZONE, true ) ) ).toBe( text );
	} );
} );
