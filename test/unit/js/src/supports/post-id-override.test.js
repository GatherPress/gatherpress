/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import '@src/supports/post-id-override';
import addToCalendar from '@src/blocks/add-to-calendar/block.json';
import eventDate from '@src/blocks/event-date/block.json';
import onlineEvent from '@src/blocks/online-event/block.json';
import onlineEventLink from '@src/blocks/online-event-link/block.json';
import rsvpResponse from '@src/blocks/rsvp-response/block.json';

/**
 * The attributes of the block being edited.
 *
 * @since TBD
 * @type {Object|null}
 */
let mockAttributes;
const mockUpdateBlockAttributes = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useSelect: ( callback ) => callback( () => ( { getBlockAttributes: () => mockAttributes } ) ),
	useDispatch: () => ( { updateBlockAttributes: mockUpdateBlockAttributes } ),
} ) );
jest.mock( '@wordpress/blocks', () => ( {
	getBlockType: ( name ) => ( {
		'gatherpress/event-date': { supports: { gatherpress: { postIdOverride: true } } },
		'gatherpress/icon': { supports: {} },
		'other/block': { supports: { gatherpress: { postIdOverride: true } } },
	}[ name ] ),
} ) );
jest.mock( '@wordpress/compose', () => ( { createHigherOrderComponent: ( wrap ) => wrap } ) );
jest.mock( '@wordpress/block-editor', () => ( { InspectorAdvancedControls: ( { children } ) => children } ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromConfig: () => [ 'gatherpress_event' ] } ) );
jest.mock( '@src/components/EventSelect', () => ( { label, value, postTypes, onChange } ) => (
	<input
		aria-label={ label }
		data-post-types={ postTypes }
		value={ value }
		onChange={ ( event ) => onChange( event.target.value ) }
	/>
) );

/**
 * A block's settings once it's registered.
 *
 * @since TBD
 *
 * @param {Object} settings The settings in its block.json.
 *
 * @return {Object} The registered settings.
 */
const register = ( settings ) => applyFilters( 'blocks.registerBlockType', { ...settings }, settings.name );

/**
 * Shows a block in the editor.
 *
 * @since TBD
 *
 * @param {string} name The block's name.
 *
 * @return {HTMLElement|null} The field to choose an event with, if the block has it.
 */
const eventField = ( name ) => {
	const BlockEdit = applyFilters( 'editor.BlockEdit', () => <p>The block</p> );

	render( <BlockEdit name={ name } clientId="block" /> );
	expect( screen.getByText( 'The block' ) ).toBeTruthy();

	return screen.queryByLabelText( 'Post ID Override' );
};

describe( 'A block that can be set to an event', () => {
	beforeEach( () => {
		mockAttributes = { postId: 10 };
		mockUpdateBlockAttributes.mockClear();
	} );

	it( 'has an attribute for the event, and others are left alone', () => {
		expect( register( eventDate ).attributes ).toEqual( { ...eventDate.attributes, postId: { type: 'number' } } );
		expect( register( onlineEventLink ) ).toEqual( onlineEventLink );
	} );

	it.each( [ [ addToCalendar ], [ onlineEvent ], [ rsvpResponse ] ] )(
		"leaves the blocks in it their Query Loop row's event: $name",
		( metadata ) => {
			const { postId, ...others } = metadata.providesContext;

			// The page still reads it from block.json.
			expect( postId ).toBe( 'postId' );
			expect( register( metadata ).providesContext ).toEqual( others );
			expect( metadata.providesContext.postId ).toBe( 'postId' );
		},
	);

	it( 'has a field to choose the event, and to clear it', () => {
		const field = eventField( 'gatherpress/event-date' );

		expect( field.value ).toBe( '10' );
		expect( field.dataset.postTypes ).toBe( 'gatherpress_event' );

		fireEvent.change( field, { target: { value: '20' } } );
		expect( mockUpdateBlockAttributes ).toHaveBeenLastCalledWith( 'block', { postId: 20 } );

		fireEvent.change( field, { target: { value: '' } } );
		expect( mockUpdateBlockAttributes ).toHaveBeenLastCalledWith( 'block', { postId: '' } );
	} );

	it( 'has an empty field until it is set', () => {
		mockAttributes = null;

		expect( eventField( 'gatherpress/event-date' ).value ).toBe( '' );
	} );

	it.each( [ 'gatherpress/icon', 'gatherpress/unknown', 'other/block' ] )( "isn't %s", ( name ) => {
		expect( eventField( name ) ).toBeNull();
	} );
} );
