/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

let mockContext;
let mockEditor;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => {
		mockContext = value;
		return children;
	},
	InspectorControls: ( { children } ) => <td data-testid="inspector">{ children }</td>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'day' } ),
	useInnerBlocksProps: ( props ) => ( { ...props, children: <p>Inner blocks</p> } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: ( callback ) => callback( () => mockEditor ),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	RangeControl: ( { label, value, onChange } ) => (
		<input type="range" min="32" max="120" step="4" aria-label={ label } value={ value } onChange={ ( event ) => onChange( Number( event.target.value ) ) } />
	),
} ) );
jest.mock( '@wordpress/date', () => ( { date: () => '2026-12-16' } ) );
jest.mock( '@src/blocks/calendar/utils/day-number', () => ( {
	findDayNumberBlock: ( blocks ) => blocks.find( ( { name } ) => 'day-number' === name ),
} ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/calendar-day/edit';

const DAY = { 'gatherpress/dayDate': '2026-12-16', 'gatherpress/dayNumber': 16 };

const renderDay = ( context, props = {} ) =>
	render(
		<table>
			<tbody>
				<tr>
					<Edit attributes={ {} } clientId="day" context={ context } { ...props } />
				</tr>
			</tbody>
		</table>,
	);

const cell = () => screen.getByTestId( 'day' );

describe( 'Calendar Day Edit', () => {
	beforeEach( () => {
		mockEditor = {
			isBlockSelected: () => false,
			hasSelectedInnerBlock: () => false,
			getBlocks: () => [],
		};
	} );

	it( 'shows the day, with its number when no block does', () => {
		renderDay( DAY );

		expect( cell().className ).toContain( 'gatherpress--is-today' );
		expect( cell().textContent ).toBe( '16Inner blocks' );

		mockEditor.getBlocks = () => [ { name: 'day-number' } ];
		document.body.innerHTML = '';
		renderDay( DAY );

		expect( cell().textContent ).toBe( 'Inner blocks' );
	} );

	it( 'gives its blocks the day\'s own values', () => {
		renderDay( { ...DAY, 'gatherpress/dayPosts': [ { id: 5 } ], 'gatherpress/numRibbonSlots': 2 }, { attributes: { slotHeight: 60 } } );

		expect( mockContext ).toMatchObject( {
			'gatherpress/dayDate': '2026-12-16',
			'gatherpress/dayNumber': 16,
			'gatherpress/dayPosts': [ { id: 5 } ],
			'gatherpress/numRibbonSlots': 2,
			'gatherpress/slotHeight': 60,
		} );
		expect( cell().style.getPropertyValue( '--gatherpress-num-ribbon-slots' ) ).toBe( '2' );
	} );

	it( 'gives them defaults outside a calendar', () => {
		renderDay( undefined, { attributes: undefined } );

		expect( mockContext ).toEqual( {
			'gatherpress/dayDate': '',
			'gatherpress/dayNumber': 1,
			'gatherpress/dayPosts': [],
			'gatherpress/isEmpty': false,
			'gatherpress/isToday': false,
			'gatherpress/weekday': '',
			'gatherpress/isWeekend': false,
			'gatherpress/enableTimeGrid': false,
			'gatherpress/numRibbonSlots': 0,
			'gatherpress/dayStartHour': 8,
			'gatherpress/dayEndHour': 20,
			'gatherpress/slotHeight': 48,
		} );
	} );

	it( 'fades a day without events, until it or a block in it is selected', () => {
		const faded = () => cell().className.includes( 'gatherpress--is-inactive-empty-day' );

		const { unmount } = renderDay( DAY );
		expect( faded() ).toBe( true );
		unmount();

		const second = renderDay( { ...DAY, 'gatherpress/dayPosts': [ { id: 5 } ] } );
		expect( faded() ).toBe( false );
		second.unmount();

		mockEditor.isBlockSelected = () => true;
		const third = renderDay( DAY );
		expect( faded() ).toBe( false );
		third.unmount();

		mockEditor.isBlockSelected = () => false;
		mockEditor.hasSelectedInnerBlock = () => true;
		renderDay( DAY );
		expect( faded() ).toBe( false );
	} );

	it( 'is an empty cell outside the month', () => {
		renderDay( { 'gatherpress/isEmpty': true } );

		expect( cell().childElementCount ).toBe( 0 );
	} );

	it( 'lets the organizer change the height of an hour in a time grid', () => {
		const setAttributes = jest.fn();
		const grid = {
			...DAY,
			'gatherpress/viewType': 'day',
			'gatherpress/enableTimeGrid': true,
			query: { orderby: 'datetime' },
		};

		const { unmount } = renderDay( grid, { setAttributes } );
		const height = screen.getByRole( 'slider' );

		expect( height.value ).toBe( '48' );
		fireEvent.change( height, { target: { value: '80' } } );
		expect( setAttributes ).toHaveBeenCalledWith( { slotHeight: 80 } );
		unmount();

		// Without the date order, there is no time grid.
		renderDay( { ...grid, 'gatherpress/viewType': 'week', query: {} } );
		expect( screen.queryByRole( 'slider' ) ).toBeNull();
	} );
} );
