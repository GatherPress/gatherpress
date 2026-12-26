/**
 * External dependencies.
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { renderHook } from '@testing-library/react';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
	useDispatch: jest.fn(),
} ) );

jest.mock( '@wordpress/block-editor', () => ( {
	store: 'core/block-editor',
} ) );

/**
 * WordPress dependencies.
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies.
 */
import { useCalendarSync } from '@src/blocks/calendar/hooks/use-calendar-sync';
import { getCalendarBlockName, getPaginationLabel } from '@src/blocks/calendar/utils/block-sync-utils';

const updateBlockAttributes = jest.fn();

/**
 * Give the calendar block its parent Query blocks, outermost first.
 *
 * @param {Array<string>} parents     Client IDs of the parent Query blocks.
 * @param {Array<Object>} innerBlocks Inner blocks of each Query block.
 *
 * @return {void}
 */
const giveParents = ( parents, innerBlocks = [] ) => {
	useSelect.mockImplementation( ( callback ) =>
		callback( () => ( {
			getBlockParentsByBlockName: () => parents,
			getBlock: ( clientId ) => ( {
				clientId,
				attributes: { metadata: {} },
				innerBlocks,
			} ),
		} ) ),
	);
};

/**
 * Render the hook, then switch the calendar to a week view.
 *
 * @return {void}
 */
const switchToWeekView = () => {
	const { rerender } = renderHook(
		( props ) => useCalendarSync( { clientId: 'calendar', ...props } ),
		{ initialProps: { viewType: 'month', unitCount: 1 } },
	);

	rerender( { viewType: 'week', unitCount: 1 } );
};

describe( 'useCalendarSync', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		useDispatch.mockReturnValue( { updateBlockAttributes } );
	} );

	it( 'names the closest of nested Query blocks', () => {
		giveParents( [ 'outer-query', 'inner-query' ] );

		switchToWeekView();

		expect( updateBlockAttributes ).toHaveBeenCalledTimes( 1 );
		expect( updateBlockAttributes ).toHaveBeenCalledWith( 'inner-query', {
			metadata: { name: getCalendarBlockName( 'week', 1 ) },
		} );
	} );

	it( 'names nothing without a parent Query block', () => {
		giveParents( [] );

		switchToWeekView();

		expect( updateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'leaves the names to the first calendar in the Query block', () => {
		giveParents( [ 'query' ], [
			{ clientId: 'first-calendar', name: 'gatherpress/calendar', innerBlocks: [] },
			{ clientId: 'calendar', name: 'gatherpress/calendar', innerBlocks: [] },
		] );

		switchToWeekView();

		expect( updateBlockAttributes ).not.toHaveBeenCalled();
	} );

	it( 'names the heading and pagination after the calendar, and keeps the rest of their metadata', () => {
		const named = ( clientId, name, innerBlocks = [] ) => ( {
			clientId,
			name,
			innerBlocks,
			attributes: { metadata: { bindings: { content: { source: 'gatherpress/calendar-heading' } } } },
		} );

		giveParents( [ 'query' ], [
			named( 'heading', 'core/heading' ),
			named( 'calendar', 'gatherpress/calendar' ),
			named( 'pagination', 'core/query-pagination', [
				named( 'previous', 'core/query-pagination-previous' ),
				named( 'next', 'core/query-pagination-next' ),
			] ),
		] );

		switchToWeekView();

		const changes = Object.fromEntries( updateBlockAttributes.mock.calls );

		expect( Object.keys( changes ) ).toEqual( [ 'query', 'heading', 'pagination', 'previous', 'next' ] );
		expect( changes.previous.label ).toBe( getPaginationLabel( 'previous', 'week', 1 ) );
		expect( changes.next.label ).toBe( getPaginationLabel( 'next', 'week', 1 ) );
		expect( changes.next.metadata.name ).toBe( changes.next.label );
		expect( changes.heading.metadata ).toEqual( {
			name: getCalendarBlockName( 'week', 1, 'Heading' ),
			bindings: { content: { source: 'gatherpress/calendar-heading' } },
		} );
	} );
} );
