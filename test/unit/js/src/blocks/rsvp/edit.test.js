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
let mockEvent;
let mockSettings;
let mockIsTemplate;
let mockSupportsRsvp;

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: () => <p>Blocks</p>,
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'rsvp' } ),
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
	ToolbarButton: ( { text, onClick } ) => <button onClick={ onClick }>{ text }</button>,
	ToolbarGroup: ( { children } ) => children,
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
// A plugin adds a pattern for a single status.
jest.mock( '@wordpress/hooks', () => ( {
	applyFilters: ( name, value ) =>
		'gatherpress.rsvpPatterns' === name ? [ ...value, { name: 'plain', template: [ 'Plain' ] } ] : value,
} ) );
jest.mock( '@src/blocks/rsvp/templates/rsvp-button-with-modal', () => ( {
	no_status: [ 'Default button' ],
	not_open_yet: [ 'Default notice' ],
	closed: [ 'Default closed' ],
} ) );
jest.mock( '@src/blocks/rsvp/helpers', () => ( {
	getStatusInnerBlocks: ( serialized, status ) => {
		const blocks = JSON.parse( serialized )[ status ];

		return blocks ? [ blocks ] : null;
	},
	parseSerializedInnerBlocks: ( serialized ) => JSON.parse( serialized ),
	templateToBlocks: ( template ) => template,
} ) );
jest.mock( '@src/components/WindowDateHelp', () => () => null );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: ( { patterns, onPick } ) => <button onClick={ () => onPick( patterns[ 0 ] ) }>Pick a first pattern</button>,
	PatternChooserModal: ( { patterns, onPick, onClose } ) => (
		<dialog open>
			<button onClick={ () => onPick( patterns[ 1 ] ) }>Pick another pattern</button>
			<button onClick={ onClose }>Close</button>
		</dialog>
	),
} ) );
jest.mock( '@src/helpers/occurrence-override', () => ( { getOccurrenceOverride: () => null } ) );
jest.mock( '@src/helpers/editor', () => ( {
	getEditorDocument: () => global.document,
	isInFSETemplate: () => mockIsTemplate,
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: ( name ) => mockSettings[ name ] } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	getEventMeta: () => mockEvent,
	hasValidEventId: ( select, postId ) => 5 === postId,
	isRsvpEnabledForEvent: ( mode, isEnabled ) => 'enabled' === mode && isEnabled,
	usePostTypeSupports: () => mockSupportsRsvp,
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
		mockEvent = { guestLimit: 0, enableRsvp: true, enableAnonymousRsvp: false };
		mockSettings = {};
		mockIsTemplate = false;
		mockSupportsRsvp = true;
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

	const renderBlock = ( blockAttributes, context = { postId: 5 } ) => {
		const setAttributes = jest.fn();
		const { unmount } = render(
			<Edit
				attributes={ { selectedStatus: 'no_status', ...blockAttributes } }
				clientId="rsvp"
				context={ context }
				setAttributes={ setAttributes }
			/>,
		);

		return { setAttributes, unmount };
	};

	it( 'starts with a choice of patterns, and fills every status with the chosen one', () => {
		mockIsAlwaysOpen = false;

		const { setAttributes } = renderBlock( {} );

		// Nothing is filled in before the choice.
		act( () => jest.runAllTimers() );
		expect( setAttributes ).not.toHaveBeenCalled();
		expect( screen.queryByText( 'Choose pattern' ) ).not.toBeInTheDocument();

		fireEvent.click( screen.getByText( 'Pick a first pattern' ) );

		const [ [ { patternPicked, serializedInnerBlocks } ] ] = setAttributes.mock.calls;

		expect( patternPicked ).toBe( true );
		expect( JSON.parse( serializedInnerBlocks ) ).toEqual( {
			no_status: 'Default button',
			not_open_yet: 'Default notice',
			closed: 'Default closed',
		} );
		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'rsvp', [ 'Default button' ] );
	} );

	it( 'offers other patterns in its toolbar, even one for a single status', () => {
		const { setAttributes } = renderBlock( { patternPicked: true, selectedStatus: 'attending' } );

		fireEvent.click( screen.getByText( 'Choose pattern' ) );
		fireEvent.click( screen.getByText( 'Pick another pattern' ) );

		expect( JSON.parse( setAttributes.mock.calls[ 0 ][ 0 ].serializedInnerBlocks ) ).toEqual( { attending: 'Plain' } );
		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'rsvp', [ 'Plain' ] );

		fireEvent.click( screen.getByText( 'Close' ) );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'shows a status the pattern leaves out with the pattern\'s own blocks', () => {
		renderBlock( { selectedStatus: 'attending' } );
		mockReplaceInnerBlocks.mockClear();
		fireEvent.click( screen.getByText( 'Pick a first pattern' ) );

		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'rsvp', [ 'Default button' ] );
	} );

	it( 'keeps the blocks on screen for a status that has none yet', () => {
		mockIsAlwaysOpen = false;
		render( <Block status="no_status" /> );
		fireEvent.change( screen.getByLabelText( 'Status' ), { target: { value: 'waiting_list' } } );
		act( () => jest.runAllTimers() );

		expect( attributes.selectedStatus ).toBe( 'waiting_list' );
		expect( mockReplaceInnerBlocks ).not.toHaveBeenCalled();
	} );

	it( 'is faded when a viewer gets no RSVP', () => {
		const isFaded = ( blockAttributes, context ) => {
			const { unmount } = renderBlock( { patternPicked: true, ...blockAttributes }, context );
			const { opacity } = screen.getByTestId( 'rsvp' ).style;

			unmount();

			return '0.3' === opacity;
		};

		expect( isFaded() ).toBe( false );
		expect( isFaded( {}, null ) ).toBe( true );
		// An event chosen in the block comes first.
		expect( isFaded( { postId: 7 } ) ).toBe( true );

		// A post type without RSVPs, also in a Query Loop, unless the block has its own event.
		mockSupportsRsvp = false;
		expect( isFaded() ).toBe( true );
		expect( isFaded( {}, { postId: 5, queryId: 1 } ) ).toBe( true );
		expect( isFaded( { postId: 5 } ) ).toBe( false );

		mockSupportsRsvp = true;
		expect( isFaded( {}, { postId: 5, queryId: 1 } ) ).toBe( false );
		mockSettings = { rsvpMode: 'disabled' };
		expect( isFaded() ).toBe( true );

		// A template has no event to check.
		mockIsTemplate = true;
		expect( isFaded() ).toBe( false );
	} );

	it( 'fades the fields the event does not use', () => {
		const styles = () => document.getElementById( 'gatherpress-rsvp-visibility-rsvp' ).textContent;
		const { unmount } = renderBlock( { patternPicked: true } );

		expect( styles() ).toContain( '.gatherpress-rsvp-field-guests { opacity: 0.3; }' );
		expect( styles() ).toContain( '.gatherpress-rsvp-field-anonymous { opacity: 0.3; }' );
		unmount();

		mockEvent = { guestLimit: 2, enableRsvp: true, enableAnonymousRsvp: true };
		renderBlock( { patternPicked: true } );
		expect( styles() ).toBe( '' );
	} );
} );
