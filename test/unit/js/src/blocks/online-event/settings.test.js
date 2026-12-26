/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useReducer } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/online-event/edit';

/**
 * The online event term's ID.
 *
 * @since TBD
 * @type {number}
 */
const ONLINE_TERM_ID = 99;

/**
 * The post being edited, and what the tests change around it.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = {};
const mockUnlockPostSaving = jest.fn();

jest.mock( '@wordpress/data', () => {
	const select = ( store ) =>
		'core/editor' === store
			? {
				getCurrentPostId: () => mockState.postId,
				getCurrentPostType: () => mockState.postType,
				getCurrentPostAttribute: () => undefined,
				getEditedPostAttribute: ( key ) => mockState.edited[ key ],
				getEditorSettings: () => mockState.settings,
			}
			: {
				getPostType: ( slug ) => ( {
					labels: { singular_name: 'Meetup' },
					supports: 'gatherpress_event' === slug ? { 'gatherpress-online-event': true } : {},
				} ),
				getEntityRecords: () => mockState.savedTerms,
			};

	return {
		select,
		useSelect: ( callback ) => callback( select ),
		useDispatch: () => ( {
			editPost: ( changes ) => {
				Object.assign( mockState.edited, changes );
				mockState.refresh();
			},
			unlockPostSaving: mockUnlockPostSaving,
		} ),
	};
} );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { value, children } ) => <div data-testid="context" data-post={ value.postId }>{ children }</div>,
	InnerBlocks: () => <p>Icon and link</p>,
	InspectorControls: ( { children } ) => children,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'online-event' } ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
	TextControl: ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
	ToggleControl: ( { label, checked, onChange } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } onChange={ () => onChange( ! checked ) } />
	),
	__experimentalVStack: ( { children } ) => children,
} ) );

/**
 * The block in the editor, which shows each change to the post.
 *
 * @since TBD
 *
 * @param {Object} props The block's props.
 *
 * @return {JSX.Element} The block.
 */
const Editor = ( props ) => {
	const [ , refresh ] = useReducer( ( count ) => count + 1, 0 );

	mockState.refresh = refresh;

	return <Edit attributes={ {} } context={ { postId: 10, postType: 'gatherpress_event' } } { ...props } />;
};

/**
 * The switch that makes the event an online one.
 *
 * @since TBD
 *
 * @return {HTMLElement} The switch.
 */
const onlineSwitch = () => screen.getByRole( 'checkbox', { name: 'This is an online Meetup' } );

beforeEach( () => {
	mockUnlockPostSaving.mockClear();
	Object.assign( mockState, {
		postId: 10,
		postType: 'gatherpress_event',
		edited: { _gatherpress_venue: [ 7 ], meta: {} },
		savedTerms: [],
		settings: { gatherpress: { config: { onlineEventTermIds: { gatherpress_venue: ONLINE_TERM_ID } } } },
	} );
} );

describe( "The Online Event block's settings", () => {
	it( 'makes an event online and back again, and keeps its venue', () => {
		render( <Editor /> );
		expect( screen.queryByLabelText( 'Online Meetup link' ) ).toBeNull();
		expect( screen.getByTestId( 'online-event' ) ).toHaveStyle( { opacity: 0.3 } );

		fireEvent.click( onlineSwitch() );
		expect( mockState.edited._gatherpress_venue ).toEqual( [ 7, ONLINE_TERM_ID ] );
		expect( screen.getByTestId( 'online-event' ) ).toHaveStyle( { opacity: 1 } );

		fireEvent.click( onlineSwitch() );
		expect( mockState.edited._gatherpress_venue ).toEqual( [ 7 ] );
	} );

	it( 'makes an event without a venue online', () => {
		mockState.edited._gatherpress_venue = undefined;
		mockState.savedTerms = undefined;
		render( <Editor /> );
		fireEvent.click( onlineSwitch() );

		expect( mockState.edited._gatherpress_venue ).toEqual( [ ONLINE_TERM_ID ] );
	} );

	it( "doesn't add the online term twice", () => {
		// A chosen event that isn't online, in an event that already is.
		mockState.edited._gatherpress_venue = [ 7, ONLINE_TERM_ID ];
		render( <Editor attributes={ { postId: 20 } } /> );
		fireEvent.click( onlineSwitch() );

		expect( mockState.edited._gatherpress_venue ).toEqual( [ 7, ONLINE_TERM_ID ] );
	} );

	it( 'changes nothing on a site without the online term', () => {
		mockState.settings = {};
		render( <Editor /> );
		fireEvent.click( onlineSwitch() );

		expect( mockState.edited._gatherpress_venue ).toEqual( [ 7 ] );
		expect( onlineSwitch() ).not.toBeChecked();
	} );

	it( 'saves the link and lets the event be saved', () => {
		mockState.edited._gatherpress_venue = [ ONLINE_TERM_ID ];
		render( <Editor /> );
		fireEvent.change( screen.getByLabelText( 'Online Meetup link' ), { target: { value: 'https://example.test/join' } } );

		expect( screen.getByLabelText( 'Online Meetup link' ) ).toHaveValue( 'https://example.test/join' );
		expect( mockState.edited.meta ).toEqual( { gatherpress_online_event_link: 'https://example.test/join' } );
		expect( mockUnlockPostSaving ).toHaveBeenCalled();
	} );

	it( 'are hidden in a Query Loop and on a page', () => {
		const { unmount } = render( <Editor context={ { postId: 20, postType: 'gatherpress_event', queryId: 1 } } /> );

		expect( screen.queryByRole( 'checkbox' ) ).toBeNull();
		unmount();

		Object.assign( mockState, { postId: 3, postType: 'page' } );
		render( <Editor context={ {} } /> );
		expect( screen.queryByRole( 'checkbox' ) ).toBeNull();
		expect( screen.getByTestId( 'online-event' ) ).toHaveStyle( { opacity: 0.3 } );
	} );
} );

describe( 'The blocks in an Online Event block', () => {
	it( 'get the event the block is set to', () => {
		render( <Editor attributes={ { postId: 20 } } /> );

		expect( screen.getByTestId( 'context' ) ).toHaveAttribute( 'data-post', '20' );
	} );

	it( 'keep the event around the block when it has none of its own', () => {
		render( <Editor /> );

		expect( screen.getByText( 'Icon and link' ) ).toBeInTheDocument();
		expect( screen.queryByTestId( 'context' ) ).toBeNull();
	} );
} );
