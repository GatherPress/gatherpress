/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { renderHook } from '@testing-library/react';

let mockBlocks;

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );
// Gives new objects each time, as the block editor does.
jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) =>
		callback( () => ( { getBlocks: ( clientId ) => structuredClone( mockBlocks[ clientId ] ?? [] ) } ) ),
} ) );

/**
 * Internal dependencies
 */
import { useCalendarDayTemplate } from '@src/blocks/calendar/hooks/use-calendar-day-template';

describe( 'useCalendarDayTemplate', () => {
	beforeEach( () => {
		// Jsdom has no structuredClone().
		globalThis.structuredClone ??= ( value ) => JSON.parse( JSON.stringify( value ) );
		mockBlocks = {
			calendar: [ { clientId: 'week', attributes: { dayStartHour: 9 } } ],
			week: [ { clientId: 'day', attributes: { slotHeight: 60 } } ],
			day: [ { name: 'core/paragraph' } ],
		};
	} );

	it( 'gives the week and day blocks the previews copy', () => {
		const { result } = renderHook( () => useCalendarDayTemplate( 'calendar' ) );

		expect( result.current ).toEqual( {
			dayClientId: 'day',
			dayInnerBlocks: [ { name: 'core/paragraph' } ],
			dayBlockAttributes: { slotHeight: 60 },
			weekBlockAttributes: { dayStartHour: 9 },
		} );
	} );

	it( 'gives a new value only when a block changes, so the previews are not built again', () => {
		const { result, rerender } = renderHook( () => useCalendarDayTemplate( 'calendar' ) );
		const first = result.current;

		rerender();
		expect( result.current ).toBe( first );

		mockBlocks.day = [ { name: 'core/heading' } ];
		rerender();
		expect( result.current ).not.toBe( first );
		expect( result.current.dayInnerBlocks ).toEqual( [ { name: 'core/heading' } ] );
	} );

	it( 'gives empty values while a block is missing', () => {
		mockBlocks.calendar = [ { clientId: 'gone' } ];
		const none = { dayClientId: '', dayInnerBlocks: [], dayBlockAttributes: {}, weekBlockAttributes: {} };

		expect( renderHook( () => useCalendarDayTemplate( 'calendar' ) ).result.current ).toEqual( none );

		mockBlocks = {};
		expect( renderHook( () => useCalendarDayTemplate( 'calendar' ) ).result.current ).toEqual( none );
	} );
} );
