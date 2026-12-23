/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => (
		<div data-testid="date" data-context={ JSON.stringify( value ) }>{ children }</div>
	),
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'block' } ),
	useInnerBlocksProps: ( props ) => ( { ...props, 'data-testid': 'editable' } ),
	__experimentalUseBlockPreview: ( { props } ) => ( { ...props, 'data-testid': 'preview' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) => <p>{ children }</p>,
	PanelBody: ( { children } ) => <div>{ children }</div>,
	RangeControl: ( { label, value, onChange } ) => (
		<input type="number" aria-label={ label } value={ value } onChange={ ( e ) => onChange( Number( e.target.value ) ) } />
	),
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ ( e ) => onChange( e.target.checked ) } />
	),
} ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '@src/helpers/event', () => ( { DISABLED_FIELD_OPACITY: 0.3, findEventPostById: jest.fn() } ) );
jest.mock( '@src/helpers/rest', () => ( { useOnReplace: jest.fn(), useRestRecords: jest.fn() } ) );

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/date-selector/edit';
import { findEventPostById } from '@src/helpers/event';
import { useOnReplace, useRestRecords } from '@src/helpers/rest';

const date = ( day ) => ( { recurrence_id: `202701${ day }T190000`, timezone: 'UTC' } );
const attributes = { numberOfDates: 10, includePast: false };
const eventContext = { postId: 5, postType: 'gatherpress_event' };
const refetch = jest.fn();

const respond = ( result ) => useRestRecords.mockReturnValue( { records: null, failed: false, refetch, ...result } );
const renderEdit = ( props ) => {
	const setAttributes = jest.fn();

	render( <Edit attributes={ attributes } context={ eventContext } clientId="a" setAttributes={ setAttributes } { ...props } /> );

	return setAttributes;
};

describe( 'Date Selector Edit', () => {
	let supports;

	beforeEach( () => {
		jest.clearAllMocks();
		supports = { 'gatherpress-event-date': true };
		useSelect.mockImplementation( ( callback ) =>
			callback( ( store ) =>
				'core' === store
					? {
						getPostType: ( type ) => ( 'gatherpress_event' === type ? { supports } : undefined ),
						getEntityRecord: () => ( { modified: 'now' } ),
					}
					: { getBlocks: () => [] },
			),
		);
		respond( {} );
	} );

	it( 'edits the template in the active date and previews the others', () => {
		respond( { records: { active: date( 12 ).recurrence_id, dates: [ date( 11 ), date( 12 ) ] } } );
		renderEdit();

		const dates = screen.getAllByTestId( 'date' );

		expect( dates[ 0 ].querySelector( '[data-testid="preview"]' ) ).not.toBeNull();
		expect( dates[ 1 ].querySelector( '[data-testid="editable"]' ).className ).toContain( 'gatherpress--is-active' );
		expect( JSON.parse( dates[ 0 ].dataset.context ) ).toEqual( {
			...eventContext,
			'gatherpress/occurrence': { ...date( 11 ), post_id: 5 },
		} );
		expect( useOnReplace ).toHaveBeenCalledWith( 'now', refetch );
	} );

	it( 'asks for the dates around the one its context shows', () => {
		renderEdit( {
			context: { ...eventContext, 'gatherpress/occurrence': { post_id: 5, recurrence_id: '20270111T190000' } },
		} );

		const path = useRestRecords.mock.calls[ 0 ][ 0 ];

		expect( path ).toContain( '/gatherpress/v1/event/nearby-dates?post_id=5' );
		expect( path ).toContain( 'recurrence_id=20270111T190000' );
		expect( path ).toContain( 'count=10' );
	} );

	it( 'shows another event\'s dates with an override', () => {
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
	] )( 'shows only the template for %s', ( label, props ) => {
		findEventPostById.mockReturnValue( null );
		renderEdit( props );

		expect( useRestRecords ).toHaveBeenCalledWith( null );
		expect( screen.getAllByTestId( 'editable' ) ).toHaveLength( 1 );
		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '' );
	} );

	it( 'dims for an event that does not repeat, and says why', () => {
		respond( { records: { active: '', dates: [] } } );
		renderEdit();

		expect( screen.getByTestId( 'block' ).style.opacity ).toBe( '0.3' );
		expect( screen.getByText( /does not repeat/ ) ).toBeTruthy();
	} );

	it( 'says when the dates could not be loaded', () => {
		respond( { records: [], failed: true } );
		renderEdit();

		expect( screen.getByText( 'The dates could not be loaded.' ) ).toBeTruthy();
		expect( screen.queryByText( /does not repeat/ ) ).toBeNull();
	} );

	it( 'updates its settings', () => {
		const setAttributes = renderEdit();

		fireEvent.change( screen.getByLabelText( 'Number of dates' ), { target: { value: '4' } } );
		fireEvent.click( screen.getByLabelText( 'Include past dates' ) );

		expect( setAttributes ).toHaveBeenCalledWith( { numberOfDates: 4 } );
		expect( setAttributes ).toHaveBeenCalledWith( { includePast: true } );
	} );
} );
