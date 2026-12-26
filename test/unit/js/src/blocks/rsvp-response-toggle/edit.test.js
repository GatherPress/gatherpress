/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/rsvp-response-toggle/edit';

jest.mock( '@wordpress/block-editor', () => ( {
	InspectorControls: ( { children } ) => children,
	RichText: ( { value, onChange } ) => (
		<input aria-label="Link text" value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
	useBlockProps: () => ( {} ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	ToggleControl: ( { label, help, checked, onChange } ) => (
		<>
			<input type="checkbox" aria-label={ label } checked={ checked } onChange={ onChange } />
			<p>{ help }</p>
		</>
	),
} ) );

const attributes = { showAll: 'Show all', showFewer: 'Show fewer' };

it( 'shows only in a list with a limit, since otherwise everyone is listed', () => {
	const { container, rerender } = render( <Edit attributes={ attributes } context={ undefined } /> );

	expect( container.innerHTML ).toBe( '' );

	rerender( <Edit attributes={ attributes } context={ { 'gatherpress/rsvpLimitEnabled': false } } /> );
	expect( container.innerHTML ).toBe( '' );
} );

it( 'changes the text of the link, for showing all and for showing fewer', () => {
	const setAttributes = jest.fn();

	render(
		<Edit
			attributes={ attributes }
			setAttributes={ setAttributes }
			context={ { 'gatherpress/rsvpLimitEnabled': true } }
		/>,
	);

	const text = screen.getByLabelText( 'Link text' );

	expect( text.value ).toBe( 'Show all' );
	expect( screen.getByText( 'Set text for showing all RSVP responses' ) ).toBeTruthy();
	fireEvent.change( text, { target: { value: 'Everyone' } } );
	expect( setAttributes ).toHaveBeenLastCalledWith( { showAll: 'Everyone' } );

	fireEvent.click( screen.getByLabelText( 'Edit display text' ) );
	expect( text.value ).toBe( 'Show fewer' );
	expect( screen.getByText( 'Set text for showing fewer RSVP responses' ) ).toBeTruthy();
	fireEvent.change( text, { target: { value: 'Less' } } );
	expect( setAttributes ).toHaveBeenLastCalledWith( { showFewer: 'Less' } );
} );
