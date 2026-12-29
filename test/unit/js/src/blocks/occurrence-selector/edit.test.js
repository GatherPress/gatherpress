/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div data-testid="date" data-context={ JSON.stringify( value ) }>{ children }</div>
	),
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: () => <div data-testid="inner" />,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'block' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/blocks', () => ( { createBlocksFromInnerBlocksTemplate: ( template ) => template } ) );
jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) => <p>{ children }</p>,
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RangeControl: ( { label, max, value, onChange } ) => (
		<input type="number" max={ max } aria-label={ label } value={ value } onChange={ ( e ) => onChange( Number( e.target.value ) ) } />
	),
	ToolbarButton: ( { text, onClick } ) => <button onClick={ onClick }>{ text }</button>,
	ToolbarGroup: ( { children } ) => <div>{ children }</div>,
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ ( e ) => onChange( e.target.checked ) } />
	),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( { useDispatch: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: ( { patterns, onPick } ) => <button onClick={ () => onPick( patterns[ 0 ] ) }>Picker</button>,
	PatternChooserModal: ( { patterns, onPick, onClose } ) => (
		<div data-testid="modal">
			<button onClick={ () => onPick( patterns[ 1 ] ) }>Pick</button>
			<button onClick={ onClose }>Close</button>
		</div>
	),
} ) );
jest.mock( '@src/helpers/event', () => ( { DISABLED_FIELD_OPACITY: 0.3, findEventPostById: jest.fn() } ) );
jest.mock( '@src/helpers/rest', () => ( { useOnReplace: jest.fn(), useRestRecords: jest.fn() } ) );

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/occurrence-selector/edit';
import { PATTERNS } from '@src/blocks/occurrence-selector/patterns';
import { findEventPostById } from '@src/helpers/event';
import { useOnReplace, useRestRecords } from '@src/helpers/rest';
import { printConfig } from '../../../print-config';

const date = ( day ) => ( { recurrence_id: `202701${ day }T190000`, timezone: 'UTC' } );
const attributes = { numberOfOccurrences: 10, includePast: false };
const eventContext = { postId: 5, postType: 'gatherpress_event' };
const refetch = jest.fn();
const replaceInnerBlocks = jest.fn();

const respond = ( result ) => useRestRecords.mockReturnValue( { records: null, failed: false, refetch, ...result } );
const renderEdit = ( props ) => {
	const setAttributes = jest.fn();

	render( <Edit attributes={ attributes } context={ eventContext } clientId="a" setAttributes={ setAttributes } { ...props } /> );

	return setAttributes;
};

describe( 'Occurrence Selector Edit', () => {
	let supports;
	let blockCount;
	let postTypeObject;
	let record;

	beforeEach( () => {
		jest.clearAllMocks();
		blockCount = 1;
		useDispatch.mockReturnValue( { replaceInnerBlocks } );
		supports = { 'gatherpress-event-date': true };
		postTypeObject = { supports };
		record = { modified: 'now' };
		useSelect.mockImplementation( ( callback ) =>
			callback( ( store ) =>
				'core' === store
					? {
						getPostType: ( type ) => ( 'gatherpress_event' === type ? postTypeObject : undefined ),
						getEntityRecord: () => record,
					}
					: { getBlockCount: () => blockCount },
			),
		);
		respond( {} );
	} );

	it.each( [
		[ 'the server sends', { occurrenceMaxCount: 8 }, '8' ],
		[ 'of its own on a page without the server\'s', {}, '50' ],
	] )( 'offers up to the number of occurrences %s', ( name, values, most ) => {
		printConfig( values );
		renderEdit();

		expect( screen.getByLabelText( 'Number of occurrences' ).max ).toBe( most );
	} );

	it( 'hands the event and its occurrences to its inner blocks', () => {
		const records = { active: date( 12 ).recurrence_id, occurrences: [ date( 11 ), date( 12 ) ] };

		respond( { records } );
		renderEdit();

		expect( JSON.parse( screen.getByTestId( 'date' ).dataset.context ) ).toEqual( {
			'gatherpress/nearbyOccurrences': { ...records, ...eventContext },
		} );
		expect( screen.getByTestId( 'inner' ) ).toBeTruthy();
		expect( useOnReplace ).toHaveBeenCalledWith( 'now', refetch );
	} );

	it( 'keeps the occurrences while a changed setting loads, but not for another event', () => {
		const records = { active: date( 12 ).recurrence_id, occurrences: [ date( 12 ) ] };
		const shown = () => JSON.parse( screen.getByTestId( 'date' ).dataset.context )[ 'gatherpress/nearbyOccurrences' ];
		const props = { attributes, clientId: 'a', setAttributes: jest.fn() };

		respond( { records } );
		const { rerender } = render( <Edit { ...props } context={ eventContext } /> );

		respond( {} );
		rerender( <Edit { ...props } context={ eventContext } attributes={ { ...attributes, numberOfOccurrences: 4 } } /> );
		expect( shown().occurrences ).toEqual( records.occurrences );

		rerender( <Edit { ...props } context={ { ...eventContext, postId: 6 } } /> );
		expect( shown() ).toBeUndefined();

		rerender( <Edit { ...props } context={ { postId: 5, postType: 'page' } } /> );
		expect( shown() ).toBeUndefined();
	} );

	it.each( [
		[ 'a post type still loading', undefined ],
		[ 'a post type without supports', {} ],
		[ 'a post type without occurrences', { supports: {} } ],
	] )( 'asks for no occurrences for %s', ( label, type ) => {
		postTypeObject = type;
		renderEdit();

		expect( useRestRecords ).toHaveBeenCalledWith( null );
	} );

	it( 'asks for the occurrences of an event still loading', () => {
		record = undefined;
		renderEdit();

		expect( useRestRecords ).toHaveBeenCalledWith( expect.stringContaining( 'post_id=5' ) );
		expect( useOnReplace ).toHaveBeenCalledWith( undefined, refetch );
	} );

	it( 'offers patterns while it is empty', () => {
		blockCount = 0;
		renderEdit();

		expect( screen.queryByTestId( 'inner' ) ).toBeNull();
		expect( screen.queryByText( 'Choose pattern' ) ).toBeNull();
		fireEvent.click( screen.getByText( 'Picker' ) );
		expect( replaceInnerBlocks ).toHaveBeenCalledWith( 'a', PATTERNS[ 0 ].template );
	} );

	it( 'changes the pattern from the toolbar', () => {
		renderEdit();
		expect( screen.queryByTestId( 'modal' ) ).toBeNull();
		fireEvent.click( screen.getByText( 'Choose pattern' ) );
		fireEvent.click( screen.getByText( 'Pick' ) );
		expect( replaceInnerBlocks ).toHaveBeenCalledWith( 'a', PATTERNS[ 1 ].template );
		fireEvent.click( screen.getByText( 'Close' ) );
		expect( screen.queryByTestId( 'modal' ) ).toBeNull();
	} );

	it( 'asks for the occurrences around the one its context shows', () => {
		renderEdit( {
			context: { ...eventContext, 'gatherpress/occurrence': { post_id: 5, recurrence_id: '20270111T190000' } },
		} );

		const path = useRestRecords.mock.calls[ 0 ][ 0 ];

		expect( path ).toContain( '/gatherpress/v1/event/nearby-occurrences?post_id=5' );
		expect( path ).toContain( 'recurrence_id=20270111T190000' );
		expect( path ).toContain( 'count=10' );
	} );

	it( 'shows another event\'s occurrences with an override', () => {
		findEventPostById.mockReturnValue( { type: 'gatherpress_event' } );
		renderEdit( {
			attributes: { ...attributes, postId: 9 },
			context: { postId: 5, postType: 'page', 'gatherpress/occurrence': { post_id: 5, recurrence_id: 'x' } },
		} );

		const path = useRestRecords.mock.calls[ 0 ][ 0 ];

		expect( path ).toContain( 'post_id=9' );
		expect( path ).not.toContain( 'recurrence_id' );
	} );

	it.each( [
		[ 'an override that is not found', { attributes: { ...attributes, postId: 9 } } ],
		[ 'a template, which has no event', { context: undefined } ],
		[ 'an event type without a post', { context: { postType: 'gatherpress_event' } } ],
	] )( 'asks for no occurrences for %s', ( label, props ) => {
		findEventPostById.mockReturnValue( null );
		renderEdit( props );

		expect( useRestRecords ).toHaveBeenCalledWith( null );
		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '' );
	} );

	it( 'dims for an event that does not repeat, and says why', () => {
		respond( { records: { active: '', occurrences: [] } } );
		renderEdit();

		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '0.3' );
		expect( screen.getByText( /does not repeat/ ) ).toBeTruthy();
	} );

	it( 'says when the occurrences could not be loaded', () => {
		respond( { records: [], failed: true } );
		renderEdit();

		expect( screen.getByText( 'The occurrences could not be loaded.' ) ).toBeTruthy();
		expect( screen.queryByText( /does not repeat/ ) ).toBeNull();
	} );

	it( 'updates its settings', () => {
		const setAttributes = renderEdit();

		fireEvent.change( screen.getByLabelText( 'Number of occurrences' ), { target: { value: '4' } } );
		fireEvent.click( screen.getByLabelText( 'Include past occurrences' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { numberOfOccurrences: 4 } );
		expect( setAttributes ).toHaveBeenCalledWith( { includePast: true } );
	} );
} );
