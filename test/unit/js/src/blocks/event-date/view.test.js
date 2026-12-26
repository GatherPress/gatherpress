/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { getContext, store } from '@wordpress/interactivity';

jest.mock(
	'@wordpress/interactivity',
	() => {
		let registered;

		return {
			store: ( name, definition ) => {
				registered ??= definition;

				return registered;
			},
			getContext: jest.fn(),
		};
	},
	{ virtual: true },
);

/**
 * Internal dependencies
 */
import '@src/blocks/event-date/view';
import { getViewerTimezone } from '@src/blocks/event-date/viewer-time';

describe( "The viewer's own time on an event's date", () => {
	const { state } = store( 'gatherpress' );
	let context;

	beforeEach( () => {
		jest.spyOn( Intl.DateTimeFormat.prototype, 'resolvedOptions' ).mockReturnValue( { timeZone: 'Europe/Berlin' } );
		context = {
			startGmt: '2099-07-06 22:00:00',
			endGmt: '2099-07-07 00:00:00',
			eventTimezone: 'America/New_York',
			rangeFormat: 'Your time: %1$s to %2$s',
			singleFormat: 'Your time: %s',
		};
		getContext.mockReturnValue( context );
	} );

	it( 'is a tooltip the keyboard reaches and a screen reader reads', () => {
		expect( state.viewerTimeLabel ).toMatch( /^Your time: .+ to .+/ );
		expect( state.hasViewerTime ).toBe( true );
		expect( state.viewerTimeTabIndex ).toBe( '0' );
		expect( state.viewerTimeSrLabel ).toBe( ` (${ state.viewerTimeLabel })` );
	} );

	it( 'follows the event when the page changes without a reload', () => {
		const before = state.viewerTimeLabel;

		getContext.mockReturnValue( { ...context, startGmt: '2099-07-06 21:00:00' } );

		expect( state.viewerTimeLabel ).not.toBe( before );
	} );

	it.each( [
		[ "is the event's own", { startGmt: '2099-07-06 22:00:00', eventTimezone: 'Europe/Berlin' } ],
		[ 'has no event', undefined ],
		[ 'has an event without dates', {} ],
	] )( 'adds nothing when it %s', ( reason, value ) => {
		getContext.mockReturnValue( value );

		expect( getViewerTimezone() ).toBe( 'Europe/Berlin' );
		expect( state.viewerTimeLabel ).toBe( '' );
		expect( state.hasViewerTime ).toBe( false );
		expect( state.viewerTimeTabIndex ).toBeUndefined();
		expect( state.viewerTimeSrLabel ).toBe( '' );
	} );
} );
