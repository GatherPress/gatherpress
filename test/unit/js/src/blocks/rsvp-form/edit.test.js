/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-form/edit';

let mockNeverCloses;
let mockInnerBlocks;
let mockMeta;
let mockEvent;
let mockSettings;
let mockIsTemplate;
const mockReplaceInnerBlocks = jest.fn();

jest.mock( '@wordpress/block-editor', () => ( {
	BlockControls: ( { children } ) => <div>{ children }</div>,
	InnerBlocks: ( { template, allowedBlocks } ) => (
		<div data-testid="blocks" data-template={ JSON.stringify( template ) } data-allowed={ allowedBlocks.join() } />
	),
	InspectorControls: ( { children } ) => <div>{ children }</div>,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'form' } ),
	store: 'core/block-editor',
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => <div>{ children }</div>,
	SelectControl: ( { value, options, onChange } ) => (
		<select aria-label="Preview" value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>{ option.label }</option>
			) ) }
		</select>
	),
	ToolbarButton: ( { text, onClick } ) => <button onClick={ onClick }>{ text }</button>,
	ToolbarGroup: ( { children } ) => children,
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { replaceInnerBlocks: mockReplaceInnerBlocks } ),
	useSelect: ( callback ) =>
		callback( () => ( { getBlocks: () => [], getBlock: () => mockInnerBlocks && { innerBlocks: mockInnerBlocks }, getBlockParents: () => [], getEditedPostAttribute: () => mockMeta } ) ),
} ) );
jest.mock( '@wordpress/blocks', () => ( {
	createBlock: ( ...block ) => block,
	getBlockTypes: () => [ { name: 'core/paragraph' }, { name: 'gatherpress/rsvp-form' } ],
} ) );
jest.mock( '@wordpress/hooks', () => ( { applyFilters: ( name, value ) => value } ) );
jest.mock( '@src/blocks/rsvp-form/templates/standard-rsvp-form', () => [
	[ 'core/group', { tagName: 'div' }, [ [ 'core/paragraph', { content: 'Hello' } ] ] ],
] );
jest.mock( '@src/components/WindowDateHelp', () => () => null );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: ( { patterns, onPick } ) => <button onClick={ () => onPick( patterns[ 0 ] ) }>Pick a first pattern</button>,
	PatternChooserModal: ( { patterns, onPick, onClose } ) => (
		<dialog open>
			<button onClick={ () => onPick( patterns[ 0 ] ) }>Pick another pattern</button>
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
	getEventMeta: ( select, postId ) => ( { ...mockEvent, postId } ),
	hasValidEventId: ( select, postId ) => 5 === postId,
	isOpenRsvpEnabled: ( isEnabled ) => isEnabled,
	isRsvpEnabledForEvent: ( mode, isEnabled ) => 'enabled' === mode && isEnabled,
} ) );
jest.mock( '@src/supports/window-date', () => {
	const { useEffect } = require( '@wordpress/element' );

	return {
		WindowDateProvider: ( { preview, children } ) => (
			<>
				<output>{ preview }</output>
				{ children }
			</>
		),
		useUnsetStates: () => ( { not_open_yet: false, closed: mockNeverCloses } ),
		useUnsetStateReset: ( unsetStates, current, reset ) =>
			useEffect( () => {
				if ( unsetStates[ current ] ) {
					reset();
				}
			} ),
	};
} );

describe( 'RSVP Form block edit', () => {
	const block = () => (
		<Edit
			attributes={ { patternPicked: true } }
			clientId="form"
			context={ { postId: 5 } }
			setAttributes={ jest.fn() }
		/>
	);

	beforeEach( () => {
		mockNeverCloses = false;
		mockInnerBlocks = null;
		mockMeta = {};
		mockEvent = { guestLimit: 2, enableRsvp: true, enableAnonymousRsvp: true };
		mockSettings = {};
		mockIsTemplate = false;
		mockReplaceInnerBlocks.mockClear();
	} );

	it( 'tells its blocks which state is previewed, and leaves Closed when Closes is cleared', () => {
		const { rerender } = render( block() );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'default' );

		fireEvent.change( screen.getByLabelText( 'Preview' ), { target: { value: 'closed' } } );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'closed' );

		mockNeverCloses = true;
		rerender( block() );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent( 'default' );
		expect( screen.queryByText( /^Closed/ ) ).not.toBeInTheDocument();
	} );

	const STANDARD = [ [ 'core/group', { tagName: 'div' }, [ [ 'core/paragraph', { content: 'Hello' }, [] ] ] ] ];
	const renderForm = ( attributes = { patternPicked: true }, context = { postId: 5 } ) => {
		const setAttributes = jest.fn();

		return {
			setAttributes,
			...render( <Edit attributes={ attributes } clientId="form" context={ context } setAttributes={ setAttributes } /> ),
		};
	};
	const isFaded = ( ...args ) => {
		const { unmount } = renderForm( ...args );
		const { opacity } = screen.getByTestId( 'form' ).style;

		unmount();

		return '0.3' === opacity;
	};
	const styleOf = ( id ) => document.getElementById( id ).textContent;

	it( 'starts with a choice of patterns, and fills the form with the chosen one', () => {
		const { setAttributes } = renderForm( {} );

		expect( screen.queryByText( 'Choose pattern' ) ).not.toBeInTheDocument();
		expect( screen.queryByTestId( 'blocks' ) ).not.toBeInTheDocument();

		fireEvent.click( screen.getByText( 'Pick a first pattern' ) );

		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'form', STANDARD );
		expect( setAttributes ).toHaveBeenCalledWith( { patternPicked: true } );
	} );

	it( 'keeps the blocks of a form made before there were patterns', () => {
		mockInnerBlocks = [ { clientId: 'a', name: 'core/paragraph', attributes: {} } ];
		renderForm( {} );

		expect( screen.queryByText( 'Pick a first pattern' ) ).not.toBeInTheDocument();
		expect( screen.getByTestId( 'blocks' ).dataset.template ).toBeUndefined();
		// A form can't hold another form.
		expect( screen.getByTestId( 'blocks' ).dataset.allowed ).toBe( 'core/paragraph' );
	} );

	it( 'fills a form inserted as already picked with the standard one', () => {
		renderForm();

		expect( JSON.parse( screen.getByTestId( 'blocks' ).dataset.template )[ 0 ][ 0 ] ).toBe( 'core/group' );
	} );

	it( 'offers other patterns in its toolbar', () => {
		renderForm();
		fireEvent.click( screen.getByText( 'Choose pattern' ) );
		fireEvent.click( screen.getByText( 'Pick another pattern' ) );
		expect( mockReplaceInnerBlocks ).toHaveBeenCalledWith( 'form', STANDARD );

		fireEvent.click( screen.getByText( 'Close' ) );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'is faded when a viewer gets no form', () => {
		expect( isFaded() ).toBe( false );
		// An event chosen in the block comes first.
		expect( isFaded( { patternPicked: true, postId: 7 } ) ).toBe( true );
		expect( isFaded( { patternPicked: true, postId: '' } ) ).toBe( false );
		expect( isFaded( undefined, null ) ).toBe( true );

		mockMeta = { gatherpress_enable_open_rsvp: 0 };
		expect( isFaded() ).toBe( true );
		mockMeta = { gatherpress_enable_open_rsvp: null };
		expect( isFaded() ).toBe( false );
		mockMeta = undefined;
		expect( isFaded() ).toBe( false );

		mockSettings = { enableOpenRsvp: false };
		expect( isFaded() ).toBe( true );
		mockSettings = { rsvpMode: 'disabled' };
		expect( isFaded() ).toBe( true );

		// A template has no event to check.
		mockIsTemplate = true;
		expect( isFaded() ).toBe( false );
	} );

	it( 'hides the blocks that the previewed state hides, however deep', () => {
		const hidden = ( clientId, visibility, innerBlocks ) => ( {
			clientId,
			innerBlocks,
			attributes: { metadata: { gatherpressRsvpFormVisibility: visibility } },
		} );

		mockInnerBlocks = [
			{ clientId: 'group', innerBlocks: [ hidden( 'thanks', { onSuccess: 'show' } ) ] },
			hidden( 'fields', { onSuccess: 'hide' }, [] ),
		];

		const { unmount } = renderForm();
		const id = 'gatherpress-form-visibility-form';

		expect( styleOf( id ) ).toBe( '#block-thanks { display: none !important; }' );

		fireEvent.change( screen.getByLabelText( 'Preview' ), { target: { value: 'success' } } );
		expect( styleOf( id ) ).toBe( '#block-fields { display: none !important; }' );

		unmount();
		expect( document.getElementById( id ) ).toBeNull();
	} );

	it( 'fades the fields the event does not use', () => {
		const id = 'gatherpress-rsvp-form-visibility-form';
		const { unmount } = renderForm();

		expect( styleOf( id ) ).toBe( '' );
		unmount();

		mockEvent = { guestLimit: 0, enableRsvp: true, enableAnonymousRsvp: false };
		renderForm();

		expect( styleOf( id ) ).toContain( '.gatherpress-rsvp-field-guests { opacity: 0.3; }' );
		expect( styleOf( id ) ).toContain( '.gatherpress-rsvp-field-anonymous { opacity: 0.3; }' );
	} );
} );
