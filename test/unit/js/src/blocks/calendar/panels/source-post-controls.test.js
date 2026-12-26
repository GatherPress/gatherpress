/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

let mockRecords;
let mockEventTypes;
const mockGetEntityRecords = jest.fn( () => mockRecords );

jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	useSelect: ( callback ) =>
		callback( () => ( { getEntityRecords: mockGetEntityRecords, isResolving: () => ! mockRecords } ) ),
} ) );
jest.mock( '@wordpress/components', () => {
	const { Children, cloneElement } = jest.requireActual( '@wordpress/element' );
	const Select = ( { label, value, options, onChange, onFilterValueChange, isLoading } ) => (
		<>
			<select aria-label={ label } aria-busy={ isLoading } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
				<option value="">None</option>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
			{ onFilterValueChange && (
				<input aria-label="Search" onChange={ ( event ) => onFilterValueChange( event.target.value ) } />
			) }
		</>
	);

	return {
		SelectControl: Select,
		ComboboxControl: Select,
		__experimentalToggleGroupControl: ( { value, onChange, children } ) => (
			<fieldset data-value={ value }>
				{ Children.map( children, ( option ) => option && cloneElement( option, { onChange } ) ) }
				<button onClick={ () => onChange( undefined ) }>Nothing</button>
			</fieldset>
		),
		__experimentalToggleGroupControlOption: ( { value, label, onChange } ) => (
			<button onClick={ () => onChange( value ) }>{ label }</button>
		),
	};
} );
jest.mock( '@src/blocks/calendar/hooks/use-event-post-types', () => ( { useEventPostTypes: () => mockEventTypes } ) );

/**
 * Internal dependencies
 */
import { SourcePostControls } from '@src/blocks/calendar/panels/source-post-controls';

const optionsOf = ( label ) =>
	Array.from( screen.getByLabelText( label ).options, ( option ) => [ option.value, option.textContent ] ).slice( 1 );

describe( 'SourcePostControls', () => {
	beforeEach( () => {
		mockRecords = [];
		mockEventTypes = [ { slug: 'gatherpress_event', name: 'Events' } ];
		mockGetEntityRecords.mockClear();
	} );

	it( 'offers the current post only when it has event dates', () => {
		const { rerender } = render( <SourcePostControls /> );

		expect( screen.queryByText( 'Current' ) ).toBeNull();
		expect( screen.getByRole( 'group' ).dataset.value ).toBe( 'default' );
		expect( screen.queryByLabelText( 'Source Post' ) ).toBeNull();
		expect( mockGetEntityRecords ).not.toHaveBeenCalled();

		rerender( <SourcePostControls hasCurrentSupport /> );

		expect( screen.getByText( 'Current' ) ).toBeTruthy();
	} );

	it( 'changes the source, but never to none', () => {
		const onSourceChange = jest.fn();

		render( <SourcePostControls hasCurrentSupport onSourceChange={ onSourceChange } /> );
		fireEvent.click( screen.getByText( 'Specific' ) );
		fireEvent.click( screen.getByText( 'Nothing' ) );

		expect( onSourceChange.mock.calls ).toEqual( [ [ 'selected' ] ] );
	} );

	it( 'names each event by its title, or its ID without one', () => {
		mockRecords = [
			{ id: 1, status: 'publish', title: { raw: 'Rock & roll', rendered: 'Rock &#038; roll' } },
			{ id: 2, status: 'future', title: { rendered: 'Jazz &#038; blues' } },
			{ id: 3 },
		];

		render( <SourcePostControls dateRangeSource="selected" postId={ 2 } /> );

		expect( optionsOf( 'Source Post' ) ).toEqual( [ [ '1', 'Rock & roll' ], [ '2', 'Jazz & blues (future)' ], [ '3', '#3' ] ] );
		expect( screen.getByLabelText( 'Source Post' ).value ).toBe( '2' );
		// With one event post type there is none to choose.
		expect( screen.queryByLabelText( 'Post Type' ) ).toBeNull();
	} );

	it( 'picks an event, or none', () => {
		const onPostIdChange = jest.fn();
		mockRecords = [ { id: 1 } ];

		render( <SourcePostControls dateRangeSource="selected" postId={ 1 } onPostIdChange={ onPostIdChange } /> );
		fireEvent.change( screen.getByLabelText( 'Source Post' ), { target: { value: '' } } );
		expect( onPostIdChange ).toHaveBeenLastCalledWith( 0 );
	} );

	it( 'picks an event by a number', () => {
		const onPostIdChange = jest.fn();
		mockRecords = [ { id: 1 } ];

		render( <SourcePostControls dateRangeSource="selected" onPostIdChange={ onPostIdChange } /> );
		fireEvent.change( screen.getByLabelText( 'Source Post' ), { target: { value: '1' } } );

		expect( onPostIdChange ).toHaveBeenLastCalledWith( 1 );
	} );

	it( 'searches as the organizer types, and says when it is loading', () => {
		mockRecords = null;

		render( <SourcePostControls dateRangeSource="selected" /> );

		expect( screen.getByLabelText( 'Source Post' ).getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( mockGetEntityRecords ).toHaveBeenLastCalledWith( 'postType', 'gatherpress_event', expect.not.objectContaining( { search: expect.anything() } ) );

		fireEvent.change( screen.getByLabelText( 'Search' ), { target: { value: 'jazz' } } );

		expect( mockGetEntityRecords ).toHaveBeenLastCalledWith( 'postType', 'gatherpress_event', expect.objectContaining( { search: 'jazz' } ) );
	} );

	it( 'picks the post type when more than one has event dates', () => {
		const onPostTypeChange = jest.fn();
		mockEventTypes = [ { slug: 'gatherpress_event', name: 'Events' }, { slug: 'session' } ];

		const { rerender } = render( <SourcePostControls dateRangeSource="selected" onPostTypeChange={ onPostTypeChange } /> );

		expect( optionsOf( 'Post Type' ) ).toEqual( [ [ 'gatherpress_event', 'Events' ], [ 'session', 'session' ] ] );

		fireEvent.change( screen.getByLabelText( 'Post Type' ), { target: { value: 'session' } } );
		expect( onPostTypeChange ).toHaveBeenCalledWith( 'session' );

		rerender( <SourcePostControls dateRangeSource="selected" sourcePostType="session" /> );
		expect( mockGetEntityRecords ).toHaveBeenLastCalledWith( 'postType', 'session', expect.anything() );
	} );
} );
