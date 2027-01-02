/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-response/edit';
import ATTENDEE_GRID from '@src/blocks/rsvp-response/templates/attendee-grid-with-filter';

/**
 * What the tests change around the block, and what the block last did.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = {};

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/blocks', () => ( {
	createBlock: ( name, attributes, innerBlocks ) => ( { name, attributes, innerBlocks } ),
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( {
		replaceInnerBlocks: ( clientId, blocks ) => {
			mockState.innerBlocks = blocks;
		},
	} ),
	useSelect: ( callback ) => callback( () => ( { getBlocks: () => mockState.innerBlocks } ) ),
} ) );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => {
		mockState.innerContext = value;

		return children;
	},
	BlockControls: ( { children } ) => children,
	InnerBlocks: ( { template } ) => <p>{ template ? `Starts with ${ template.length } blocks` : 'Attendees' }</p>,
	InspectorControls: ( { children } ) => children,
	store: 'core/block-editor',
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'rsvp-response' } ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	__experimentalNumberControl: ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
	PanelBody: ( { children } ) => children,
	Spinner: () => <p>Loading</p>,
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ () => onChange( ! checked ) } />
	),
	ToolbarButton: ( { text, onClick } ) => <button onClick={ onClick }>{ text }</button>,
	ToolbarGroup: ( { children } ) => children,
} ) );
jest.mock( '@src/blocks/rsvp-response/rsvp-manager', () => ( { defaultStatus, onResponsesChange } ) => (
	<>
		<p>Managing { defaultStatus }</p>
		<button onClick={ () => onResponsesChange( 'RSVPs after a change' ) }>Change</button>
	</>
) );
jest.mock( '@src/components/PatternPicker', () => ( {
	__esModule: true,
	default: ( { patterns, onPick } ) => <button onClick={ () => onPick( patterns[ 0 ] ) }>Pick</button>,
	PatternChooserModal: ( { patterns, onPick, onClose } ) => (
		<div role="dialog">
			<button
				onClick={ () => {
					onClose();
					onPick( patterns[ 0 ] );
				} }
			>
				{ patterns[ 0 ].title }
			</button>
		</div>
	),
} ) );
jest.mock( '@src/helpers/editor', () => ( {
	getEditorDocument: () => globalThis.document,
	isInFSETemplate: () => mockState.isTemplate,
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: () => undefined } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	getEventMeta: () => ( { enableRsvp: mockState.enableRsvp } ),
	getRsvpResponsesPath: ( postId ) => `responses/${ postId }`,
	getShownOccurrence: () => null,
	hasValidEventId: ( select, postId ) => [ 10, 20 ].includes( postId ),
	isRsvpEnabledForEvent: ( mode, enableRsvp ) => 'enabled' === mode && enableRsvp,
	usePostTypeSupports: ( support, postType = mockState.editing ) => 'gatherpress_event' === postType,
} ) );

/**
 * The block with its saved attributes.
 *
 * @since TBD
 *
 * @param {Object} props            The component's props.
 * @param {Object} props.attributes The attributes to start from.
 * @param {Object} props.context    The block's context.
 *
 * @return {JSX.Element} The block.
 */
const Block = ( { attributes, context } ) => {
	const [ current, setCurrent ] = useState( { rsvpLimitEnabled: false, rsvpLimit: 8, ...attributes } );

	mockState.attributes = current;

	return (
		<Edit
			attributes={ current }
			setAttributes={ ( changes ) => setCurrent( { ...current, ...changes } ) }
			context={ context }
			clientId="response"
		/>
	);
};

const EVENT = { postId: 10, postType: 'gatherpress_event' };
const button = ( name ) => screen.getByRole( 'button', { name } );

/**
 * Shows the block once its RSVPs have loaded.
 *
 * @since TBD
 *
 * @param {Object} context    The block's context.
 * @param {Object} attributes The block's attributes.
 *
 * @return {Promise<Object>} The render result.
 */
const show = async ( context, attributes ) => {
	let result;

	await act( async () => {
		result = render( <Block context={ context } attributes={ attributes } /> );
	} );

	return result;
};

beforeEach( () => {
	Object.assign( mockState, {
		editing: 'gatherpress_event',
		enableRsvp: true,
		innerBlocks: [ { name: 'core/group' } ],
		isTemplate: false,
	} );
	apiFetch.mockReset().mockImplementation( async ( { path } ) => ( { data: `RSVPs of ${ path }` } ) );
} );

describe( 'The RSVPs the RSVP Response block shows', () => {
	it( "are the event's, for the blocks in it", async () => {
		await show( EVENT );

		expect( screen.getByText( 'Attendees' ) ).toBeInTheDocument();
		expect( mockState.innerContext ).toEqual( {
			'gatherpress/rsvpResponses': 'RSVPs of responses/10',
			'gatherpress/rsvpLimitEnabled': false,
			'gatherpress/rsvpLimit': 8,
			postId: 10,
		} );
	} );

	it( 'are those of the event it is set to, on a page', async () => {
		await show( { postId: 3, postType: 'page' }, { postId: 20 } );

		expect( mockState.innerContext[ 'gatherpress/rsvpResponses' ] ).toBe( 'RSVPs of responses/20' );
		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 1 } );
	} );

	it( 'are none on a page or without a context, where it is dimmed', async () => {
		const { unmount } = await show( { postId: 3, postType: 'page' } );

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 0.3 } );
		unmount();

		await show( undefined );
		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 0.3 } );
	} );

	it( 'are dimmed when the event takes no RSVPs, but not in a template', async () => {
		mockState.enableRsvp = false;
		const { unmount } = await show( { ...EVENT, queryId: 1 } );

		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 0.3 } );
		unmount();

		mockState.isTemplate = true;
		await show( EVENT );
		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 1 } );
	} );

	it( 'are only those of the current event when it changes', async () => {
		const answers = [];

		apiFetch.mockImplementation( () => new Promise( ( resolve, reject ) => answers.push( { resolve, reject } ) ) );

		const { rerender } = await show( EVENT );

		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();
		await act( async () => rerender( <Block context={ { ...EVENT, postId: 20 } } /> ) );
		await act( async () => answers[ 0 ].resolve( { data: 'Too late' } ) );
		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();

		await act( async () => rerender( <Block context={ EVENT } /> ) );
		await act( async () => answers[ 1 ].reject( new Error( 'Too late' ) ) );
		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();

		await act( async () => answers[ 2 ].resolve( { data: 'Current' } ) );
		expect( mockState.innerContext[ 'gatherpress/rsvpResponses' ] ).toBe( 'Current' );
	} );

	it( 'say so when they fail to load', async () => {
		apiFetch.mockRejectedValue( new Error( 'Offline' ) );
		await show( EVENT );

		expect( screen.getByText( 'Failed to load RSVP responses.' ) ).toBeInTheDocument();
	} );
} );

describe( "The RSVP Response block's settings", () => {
	it( 'limit how many attendees the list starts with', async () => {
		await show( EVENT );
		expect( screen.queryByLabelText( 'RSVP Display Limit' ) ).toBeNull();

		fireEvent.click( screen.getByLabelText( 'Limit RSVP Display' ) );
		fireEvent.change( screen.getByLabelText( 'RSVP Display Limit' ), { target: { value: '3' } } );
		expect( mockState.innerContext ).toMatchObject( {
			'gatherpress/rsvpLimitEnabled': true,
			'gatherpress/rsvpLimit': 3,
		} );

		fireEvent.change( screen.getByLabelText( 'RSVP Display Limit' ), { target: { value: '' } } );
		expect( mockState.attributes.rsvpLimit ).toBe( 8 );
	} );

	it( 'switch between the attendees and managing them, only while editing an event', async () => {
		const { unmount } = await show( EVENT );

		fireEvent.click( button( 'Edit' ) );
		expect( screen.getByText( 'Managing attending' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Choose pattern' } ) ).toBeNull();

		fireEvent.click( button( 'Preview' ) );
		expect( screen.getByText( 'Attendees' ) ).toBeInTheDocument();
		unmount();

		mockState.editing = 'page';
		await show( EVENT );
		expect( screen.queryByRole( 'button', { name: 'Edit' } ) ).toBeNull();
	} );

	it( "show the attendee manager's changes in the preview", async () => {
		await show( EVENT );

		fireEvent.click( button( 'Edit' ) );
		fireEvent.click( button( 'Change' ) );
		fireEvent.click( button( 'Preview' ) );

		expect( mockState.innerContext[ 'gatherpress/rsvpResponses' ] ).toBe( 'RSVPs after a change' );
	} );
} );

describe( "The RSVP Response block's message for no attendees", () => {
	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'shows instead of the attendees when the organizer asks for it', async () => {
		document.body.innerHTML = `
			<p class="gatherpress-rsvp-response--no-responses">No one yet</p>
			<p class="gatherpress--rsvp-responses">Mia</p>
		`;

		const message = screen.getByText( 'No one yet' );
		const attendees = screen.getByText( 'Mia' );

		await show( EVENT );
		expect( message ).not.toBeVisible();
		expect( attendees ).toBeVisible();

		fireEvent.click( screen.getByLabelText( 'Show Empty RSVP Block' ) );
		expect( message ).toBeVisible();
		expect( attendees ).not.toBeVisible();

		// Also for blocks the editor adds later.
		const later = document.createElement( 'p' );

		later.className = 'gatherpress--rsvp-responses';
		document.body.append( later );
		await waitFor( () => expect( later ).not.toBeVisible() );
	} );
} );

describe( 'Patterns for the RSVP Response block', () => {
	/**
	 * The names of blocks, and of the blocks in them.
	 *
	 * @since TBD
	 *
	 * @param {Array} blocks The blocks, created or in a template.
	 *
	 * @return {Array} The names.
	 */
	const names = ( blocks ) =>
		blocks.map( ( block ) => {
			const [ name, , innerBlocks = [] ] = Array.isArray( block ) ? block : [ block.name, null, block.innerBlocks ];

			return [ name, names( innerBlocks ) ];
		} );

	it( 'fill a new block with the one picked', async () => {
		mockState.innerBlocks = [];
		await show( { postId: 3, postType: 'page' } );
		expect( screen.getByTestId( 'rsvp-response' ) ).toHaveStyle( { opacity: 1 } );

		fireEvent.click( button( 'Pick' ) );
		expect( names( mockState.innerBlocks ) ).toEqual( names( ATTENDEE_GRID ) );
		expect( mockState.attributes.patternPicked ).toBe( true );
	} );

	it( 'can replace what is in the block', async () => {
		await show( EVENT );
		fireEvent.click( button( 'Choose pattern' ) );
		fireEvent.click( button( 'Attendee Grid with Filter' ) );

		expect( names( mockState.innerBlocks ) ).toEqual( names( ATTENDEE_GRID ) );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'are skipped in a new event, whose block starts with the default one', async () => {
		mockState.innerBlocks = [];
		await show( EVENT, { patternPicked: true } );

		expect( screen.getByText( `Starts with ${ ATTENDEE_GRID.length } blocks` ) ).toBeInTheDocument();
	} );
} );
