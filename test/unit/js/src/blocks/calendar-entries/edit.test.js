/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

let mockBlock = null;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div
			data-testid="entry"
			data-post={ value.postId ?? '' }
			data-type={ value.postType ?? '' }
			data-occurrence={ JSON.stringify( value[ 'gatherpress/occurrence' ] ?? null ) }
		>
			{ children }
		</div>
	),
	useBlockProps: ( props ) => props,
	useInnerBlocksProps: ( props ) => ( { ...props, 'data-editable': true } ),
	__experimentalUseColorProps: ( { textColor } ) => ( textColor ? { style: { color: textColor } } : {} ),
	__experimentalUseBorderProps: () => ( {} ),
	__experimentalGetShadowClassesAndStyles: () => ( {} ),
	__experimentalUseBlockPreview: ( { blocks } ) => ( {
		className: blocks.length ? 'block-preview' : undefined,
		'data-preview': JSON.stringify( blocks ),
	} ),
	__experimentalGetGapCSSValue: ( value ) => value,
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: ( callback ) => callback( () => ( { getBlock: () => mockBlock } ) ),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/calendar-entries/edit';

const entry = ( day ) => ( {
	id: 5,
	type: 'gatherpress_event',
	gatherpress_recurrence_id: `202612${ day }T180000`,
	meta: {
		gatherpress_datetime_start: `2026-12-${ day } 18:00:00`,
		gatherpress_datetime_end: `2026-12-${ day } 19:00:00`,
		gatherpress_is_all_day: false,
		gatherpress_timezone: 'UTC',
	},
} );

describe( 'Calendar Entries Edit', () => {
	it( 'gives the editable entry and each preview the occurrence it shows', () => {
		const { getAllByTestId } = render(
			<Edit
				attributes={ {} }
				clientId="entries"
				context={ { 'gatherpress/dayPosts': [ entry( 16 ), entry( 23 ), { id: 6, type: 'gatherpress_event' } ] } }
			/>,
		);
		const entries = getAllByTestId( 'entry' );

		expect( entries[ 0 ].querySelector( '[data-editable]' ) ).not.toBeNull();
		expect( entries[ 1 ].querySelector( '[data-preview]' ) ).not.toBeNull();
		expect( entries.map( ( item ) => JSON.parse( item.dataset.occurrence ) ) ).toEqual( [
			{
				post_id: 5,
				recurrence_id: '20261216T180000',
				start: '2026-12-16 18:00:00',
				end: '2026-12-16 19:00:00',
				is_all_day: false,
				timezone: 'UTC',
			},
			{
				post_id: 5,
				recurrence_id: '20261223T180000',
				start: '2026-12-23 18:00:00',
				end: '2026-12-23 19:00:00',
				is_all_day: false,
				timezone: 'UTC',
			},
			null,
		] );
	} );

	it( 'gives an empty day\'s placeholder no event or occurrence', () => {
		const { getAllByTestId } = render( <Edit attributes={ {} } clientId="entries" context={ {} } /> );

		expect( getAllByTestId( 'entry' ).map( ( item ) => [ item.dataset.post, item.dataset.occurrence ] ) ).toEqual( [
			[ '', 'null' ],
		] );
	} );

	it( 'shows nothing in a cell outside the month', () => {
		const { container } = render(
			<Edit attributes={ {} } clientId="entries" context={ { 'gatherpress/isEmpty': true } } />,
		);

		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'places an event of several days across its days', () => {
		const { container } = render(
			<Edit
				attributes={ { textColor: 'red', style: { spacing: { blockGap: '4px' } } } }
				clientId="entries"
				context={ {
					'gatherpress/dayPosts': [
						{ id: 5, totalDays: 4, dayIndex: 2, slot: 1, span: 'middle', rowSpan: 3, isContinued: true, isContinues: true },
					],
				} }
			/>,
		);
		const item = container.querySelector( '.post-5' );

		expect( Array.from( item.classList ) ).toEqual(
			expect.arrayContaining( [
				'gatherpress--is-multi-day',
				'gatherpress--is-span-middle',
				'gatherpress--is-span-continued',
				'gatherpress--is-span-continues',
				'gatherpress--has-multi-col-span',
			] ),
		);
		expect( item.dataset ).toMatchObject( { slot: '1', dayIndex: '2', totalDays: '4', rowSpan: '3' } );
		expect( item.style.getPropertyValue( '--gatherpress-calendar-dot-color' ) ).toBe( 'red' );
		expect( container.querySelector( '.wp-block-gatherpress-calendar-entries' ).style.gap ).toBe( '4px' );
	} );

	it.each( [ [ true ], [ '1' ], [ 1 ], [ 'true' ] ] )( 'knows an all-day event saved as %p', ( value ) => {
		const { container } = render(
			<Edit
				attributes={ {} }
				clientId="entries"
				context={ { 'gatherpress/dayPosts': [ { id: 5, meta: { gatherpress_is_all_day: value } } ] } }
			/>,
		);

		expect( container.querySelector( '.gatherpress--is-all-day' ) ).not.toBeNull();
	} );

	it( 'places a timed event by its hours in a time grid', () => {
		const { container } = render(
			<Edit
				attributes={ {} }
				clientId="entries"
				context={ {
					'gatherpress/enableTimeGrid': true,
					'gatherpress/dayPosts': [
						{ id: 5, isTimed: true, timeRowStart: 5, timeRowEnd: 9, overlapTotal: 2, overlapIndex: 1 },
						{ id: 6, isTimed: true, timeRowStart: 1, timeRowEnd: 3 },
					],
				} }
			/>,
		);
		const placeOf = ( item ) =>
			[ 'event-time-row-start', 'event-time-row-end', 'overlap-total', 'overlap-index' ].map( ( name ) =>
				item.style.getPropertyValue( `--gatherpress-${ name }` ),
			);

		expect( container.querySelector( '.gatherpress--has-time-grid' ) ).not.toBeNull();
		expect( placeOf( container.querySelector( '.post-5' ) ) ).toEqual( [ '5', '9', '2', '1' ] );
		expect( placeOf( container.querySelector( '.post-6' ) ) ).toEqual( [ '1', '3', '1', '0' ] );
		expect( container.querySelector( '.post-6' ).dataset.isTimed ).toBe( 'true' );
	} );

	it( 'leaves the date out of the previews of an event of several days, but keeps it in its modal', () => {
		mockBlock = {
			innerBlocks: [
				{ name: 'gatherpress/event-date' },
				{ name: 'core/post-title' },
				{
					name: 'gatherpress/modal-manager',
					innerBlocks: [
						{ name: 'gatherpress/event-date' },
						{ name: 'gatherpress/modal', innerBlocks: [ { name: 'gatherpress/event-date' } ] },
					],
				},
			],
		};

		const { container } = render(
			<Edit
				attributes={ {} }
				clientId="entries"
				context={ { 'gatherpress/dayPosts': [ { id: 5 }, { id: 6, isAllDay: true }, { id: 7 } ] } }
			/>,
		);
		const [ allDay, short ] = Array.from( container.querySelectorAll( '[data-preview]' ), ( item ) => JSON.parse( item.dataset.preview ) );

		expect( allDay ).toEqual( [
			{ name: 'core/post-title' },
			{
				name: 'gatherpress/modal-manager',
				innerBlocks: [ { name: 'gatherpress/modal', innerBlocks: [ { name: 'gatherpress/event-date' } ] } ],
			},
		] );
		expect( short ).toEqual( mockBlock.innerBlocks );
		mockBlock = null;
	} );

	it( 'takes a post by its ID alone, of the Query Loop\'s post type', () => {
		const { getAllByTestId } = render(
			<Edit attributes={ {} } clientId="entries" context={ { postType: 'gatherpress_event', 'gatherpress/dayPosts': [ 5 ] } } />,
		);

		expect( getAllByTestId( 'entry' )[ 0 ].dataset ).toMatchObject( { post: '5', type: 'gatherpress_event' } );
	} );

	it( 'needs no attributes, span or template', () => {
		const { container } = render(
			<Edit clientId="entries" context={ { 'gatherpress/dayPosts': [ { id: 5, span: '' }, { id: 6 } ] } } />,
		);

		expect( container.querySelector( '.post-5' ).className ).toBe( 'gatherpress-calendar__entry post-5' );
		expect( container.querySelector( '[data-preview]' ).className.trim() ).toBe( 'gatherpress-calendar__entry-template' );
	} );
} );
