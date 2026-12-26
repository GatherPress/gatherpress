/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-count/edit';
import { getEventMeta, getShownOccurrence } from '@src/helpers/event';

/**
 * Whether the block is in a template.
 *
 * @since TBD
 * @type {boolean}
 */
let mockIsTemplate;

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () => ( { useSelect: ( callback ) => callback() } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => children,
	useBlockProps: ( props ) => ( { ...props, 'data-testid': 'count' } ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	SelectControl: ( { label, value, options, onChange } ) => (
		<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ options.map( ( option ) => <option key={ option.value } value={ option.value }>{ option.label }</option> ) }
		</select>
	),
	Spinner: () => <p>Loading</p>,
	TextControl: ( { label, value, onChange } ) => (
		<input aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
} ) );
jest.mock( '@src/helpers/editor', () => ( { isInFSETemplate: () => mockIsTemplate } ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: jest.fn() } ) );
jest.mock( '@src/helpers/event', () => ( {
	DISABLED_FIELD_OPACITY: 0.3,
	getEventMeta: jest.fn(),
	getRsvpResponsesPath: ( postId, recurrenceId ) => `${ postId }/${ recurrenceId }`,
	getShownOccurrence: jest.fn(),
	hasValidEventId: ( select, postId ) => [ 10, 20 ].includes( postId ),
	isRsvpEnabledForEvent: ( mode, enableRsvp ) => 'enabled' === mode && enableRsvp,
	usePostTypeSupports: ( support, postType ) => 'gatherpress_event' === postType,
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
	const [ changes, setChanges ] = useState( {} );

	return (
		<Edit
			attributes={ {
				status: 'attending',
				singularLabel: '%d attendee',
				pluralLabel: '%d attendees',
				...attributes,
				...changes,
			} }
			setAttributes={ ( change ) => setChanges( { ...changes, ...change } ) }
			context={ context }
		/>
	);
};

const EVENT = { postId: 10, postType: 'gatherpress_event' };
const PAGE = { postId: 3, postType: 'page' };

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
const show = async ( context = EVENT, attributes = {} ) => {
	let result;

	await act( async () => {
		result = render( <Block context={ context } attributes={ attributes } /> );
	} );

	return result;
};

/**
 * What the block says.
 *
 * @since TBD
 *
 * @return {string} The text.
 */
const text = () => screen.getByTestId( 'count' ).textContent;

beforeEach( () => {
	mockIsTemplate = false;
	getEventMeta.mockReturnValue( { enableRsvp: true } );
	getShownOccurrence.mockReturnValue( null );
	apiFetch.mockReset().mockImplementation( async ( { path } ) => ( {
		data: path.startsWith( '20/' )
			? { attending: { count: 5 }, waiting_list: { count: 0 } }
			: { attending: { count: 3 }, waiting_list: { count: 1 }, not_attending: { count: 2 } },
	} ) );
} );

describe( 'The RSVP Count block in the editor', () => {
	it( 'counts the response chosen, with the label that fits', async () => {
		await show();
		expect( text() ).toBe( '3 attendees' );

		fireEvent.change( screen.getByLabelText( 'RSVP Status' ), { target: { value: 'waiting_list' } } );
		fireEvent.change( screen.getByLabelText( 'Singular Label' ), { target: { value: '%d is waiting' } } );
		expect( text() ).toBe( '1 is waiting' );

		fireEvent.change( screen.getByLabelText( 'RSVP Status' ), { target: { value: 'not_attending' } } );
		fireEvent.change( screen.getByLabelText( 'Plural Label' ), { target: { value: '%d can’t come' } } );
		expect( text() ).toBe( '2 can’t come' );
	} );

	it( 'counts the RSVPs of the event it is set to, also on a page', async () => {
		const { unmount } = await show( PAGE, { postId: 20 } );

		expect( text() ).toBe( '5 attendees' );
		expect( screen.getByTestId( 'count' ) ).toHaveStyle( { opacity: 1 } );
		unmount();

		await show( EVENT, { postId: 20 } );
		expect( text() ).toBe( '5 attendees' );
	} );

	it( 'counts the RSVPs of the occurrence shown', async () => {
		getShownOccurrence.mockReturnValue( '20990112T190000' );
		await show( { ...EVENT, queryId: 1 } );

		expect( apiFetch ).toHaveBeenCalledWith( { path: '10/20990112T190000' } );
	} );

	it.each( [ [ 'on a page', PAGE ], [ 'without a context', undefined ] ] )(
		'is dimmed and counts nothing %s',
		async ( place, context ) => {
			// Not a default parameter, so that no context stays none.
			await act( async () => {
				render( <Block context={ context } /> );
			} );

			expect( text() ).toBe( '0 attendees' );
			expect( apiFetch ).not.toHaveBeenCalled();
			expect( screen.getByTestId( 'count' ) ).toHaveStyle( { opacity: 0.3 } );
		},
	);

	it( 'is dimmed for an event that takes no RSVPs, but not in a template', async () => {
		getEventMeta.mockReturnValue( { enableRsvp: false } );
		const { unmount } = await show();

		expect( screen.getByTestId( 'count' ) ).toHaveStyle( { opacity: 0.3 } );
		unmount();

		mockIsTemplate = true;
		await show();
		expect( screen.getByTestId( 'count' ) ).toHaveStyle( { opacity: 1 } );
	} );

	it( "shows only the current event's RSVPs when it changes", async () => {
		const answers = [];

		apiFetch.mockImplementation( () => new Promise( ( resolve, reject ) => answers.push( { resolve, reject } ) ) );

		const { rerender } = await show();

		expect( text() ).toBe( 'Loading' );

		await act( async () => rerender( <Block context={ { ...EVENT, postId: 20 } } /> ) );
		await act( async () => answers[ 0 ].resolve( { data: { attending: { count: 3 } } } ) );
		expect( text() ).toBe( 'Loading' );

		await act( async () => answers[ 1 ].resolve( { data: { attending: { count: 5 } } } ) );
		expect( text() ).toBe( '5 attendees' );

		// The next event's RSVPs fail to load, after an answer nobody waits for anymore.
		await act( async () => rerender( <Block context={ { ...EVENT, postId: 30 } } /> ) );
		await act( async () => rerender( <Block context={ EVENT } /> ) );
		await act( async () => answers[ 2 ].reject( new Error( 'Too late' ) ) );
		expect( text() ).toBe( 'Loading' );

		await act( async () => answers[ 3 ].reject( new Error( 'Offline' ) ) );
		expect( text() ).toBe( '0 attendees' );
	} );
} );
