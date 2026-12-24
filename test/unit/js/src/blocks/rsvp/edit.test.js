/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { act, fireEvent, render, screen } from '@testing-library/react';

const mockReplaceInnerBlocks = jest.fn();
const mockMarkNotPersistent = jest.fn();
let mockInnerBlocks;
let mockIsAlwaysOpen;
let mockNeverCloses;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: () => null,
	InnerBlocks: () => null,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: () => ( {} ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	SelectControl: ( { value, options, onChange } ) => (
		<select
			aria-label="Status"
			value={ value }
			onChange={ ( event ) => onChange( event.target.value, { event } ) }
		>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	),
	ToolbarButton: () => null,
	ToolbarGroup: () => null,
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( {
		replaceInnerBlocks: mockReplaceInnerBlocks,
		__unstableMarkNextChangeAsNotPersistent: mockMarkNotPersistent,
	} ),
	useSelect: ( callback ) => callback( () => ( { getBlocks: () => mockInnerBlocks } ) ),
} ) );
jest.mock( '@wordpress/blocks', () => ( {
	serialize: ( blocks ) => blocks.join( '' ),
} ) );
jest.mock( '@wordpress/hooks', () => ( { applyFilters: ( name, value ) => value } ) );
jest.mock( '@src/blocks/rsvp/templates/rsvp-button-with-modal', () => ( {
	no_status: [ 'Default button' ],
	not_open_yet: [ 'Default notice' ],
	closed: [ 'Default closed' ],
} ) );
jest.mock( '@src/blocks/rsvp/helpers', () => ( {
	getStatusInnerBlocks: ( serialized, status ) => [ JSON.parse( serialized )[ status ] ],
	parseSerializedInnerBlocks: ( serialized ) => JSON.parse( serialized ),
	templateToBlocks: ( template ) => template,
} ) );
jest.mock( '@src/components/WindowDateHelp', () => () => null );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: () => null,
	PatternChooserModal: () => null,
} ) );
jest.mock( '@src/helpers/occurrence-override', () => ( { getOccurrenceOverride: () => null } ) );
jest.mock( '@src/helpers/editor', () => ( {
	getEditorDocument: () => global.document,
	isInFSETemplate: () => false,
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: () => 'enabled' } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	getEventMeta: () => ( { guestLimit: 0, enableRsvp: true, enableAnonymousRsvp: false } ),
	hasValidEventId: () => true,
	isRsvpEnabledForEvent: () => true,
	usePostTypeSupports: () => true,
} ) );
jest.mock( '@src/supports/window-date', () => {
	const { useEffect } = require( '@wordpress/element' );

	return {
		WindowDateProvider: ( { children } ) => children,
		useUnsetStates: () => ( { not_open_yet: mockIsAlwaysOpen, closed: mockNeverCloses } ),
		useUnsetStateReset: ( unsetStates, current, reset ) =>
			useEffect( () => {
				if ( unsetStates[ current ] ) {
					reset();
				}
			} ),
	};
} );

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp/edit';

describe( 'RSVP block edit', () => {
	let attributes;

	const Block = ( { status } ) => {
		const [ state, setState ] = useState( {
			patternPicked: true,
			selectedStatus: status,
			serializedInnerBlocks: JSON.stringify( { no_status: 'Button', not_open_yet: 'Notice' } ),
		} );

		attributes = state;

		return (
			<Edit
				attributes={ state }
				clientId="rsvp"
				context={ { postId: 5 } }
				setAttributes={ ( next ) => setState( ( current ) => ( { ...current, ...next } ) ) }
			/>
		);
	};

	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
		mockNeverCloses = false;
		mockInnerBlocks = [ 'My notice' ];
		mockReplaceInnerBlocks.mockImplementation( ( clientId, blocks ) => {
			mockInnerBlocks = blocks;
		} );
	} );

	afterEach( () => jest.useRealTimers() );

	it( 'leaves Closed when Closes is cleared', () => {
		mockIsAlwaysOpen = false;
		const { rerender } = render( <Block status="closed" /> );

		expect( screen.getByLabelText( 'Status' ) ).toHaveValue( 'closed' );

		mockNeverCloses = true;
		rerender( <Block status="closed" /> );
		act( () => jest.runAllTimers() );

		expect( attributes.selectedStatus ).toBe( 'no_status' );
		expect( JSON.parse( attributes.serializedInnerBlocks ).closed ).toBe( 'My notice' );
		expect( screen.queryByText( 'Closed' ) ).not.toBeInTheDocument();
	} );

	it( 'leaves Not Open Yet when Opens is cleared, and keeps what was written', () => {
		mockIsAlwaysOpen = false;
		const { rerender } = render( <Block status="not_open_yet" /> );

		expect( screen.getByLabelText( 'Status' ) ).toHaveValue( 'not_open_yet' );

		mockIsAlwaysOpen = true;
		rerender( <Block status="not_open_yet" /> );
		act( () => jest.runAllTimers() );

		expect( screen.getByLabelText( 'Status' ) ).toHaveValue( 'no_status' );
		expect( screen.queryByText( 'Not Open Yet' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Closed' ) ).toBeInTheDocument();
		expect( mockInnerBlocks ).toEqual( [ 'Button' ] );
		expect( JSON.parse( attributes.serializedInnerBlocks ).not_open_yet ).toBe( 'My notice' );
		expect( mockMarkNotPersistent ).toHaveBeenCalledTimes( 3 );

		// With Opens set again, choosing the status brings the text back.
		mockIsAlwaysOpen = false;
		rerender( <Block status="not_open_yet" /> );
		fireEvent.change( screen.getByLabelText( 'Status' ), { target: { value: 'not_open_yet' } } );
		act( () => jest.runAllTimers() );

		expect( screen.getByLabelText( 'Status' ) ).toHaveValue( 'not_open_yet' );
		expect( mockInnerBlocks ).toEqual( [ 'My notice' ] );
	} );

	it( 'keeps what was written when it opens with Opens already empty', () => {
		mockIsAlwaysOpen = true;
		render( <Block status="not_open_yet" /> );
		act( () => jest.runAllTimers() );

		expect( attributes.selectedStatus ).toBe( 'no_status' );
		expect( JSON.parse( attributes.serializedInnerBlocks ).not_open_yet ).toBe( 'My notice' );
	} );

	it( 'keeps choosing a status by hand as its own undo step', () => {
		mockIsAlwaysOpen = false;
		render( <Block status="not_open_yet" /> );
		fireEvent.change( screen.getByLabelText( 'Status' ), { target: { value: 'no_status' } } );
		act( () => jest.runAllTimers() );

		expect( attributes.selectedStatus ).toBe( 'no_status' );
		expect( JSON.parse( attributes.serializedInnerBlocks ).not_open_yet ).toBe( 'My notice' );
		expect( mockMarkNotPersistent ).not.toHaveBeenCalled();
	} );

	it( 'leaves the other statuses alone', () => {
		mockIsAlwaysOpen = true;
		render( <Block status="no_status" /> );
		act( () => jest.runAllTimers() );

		expect( attributes.selectedStatus ).toBe( 'no_status' );
		expect( mockReplaceInnerBlocks ).not.toHaveBeenCalled();
	} );
} );
