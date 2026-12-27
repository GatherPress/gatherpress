/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ShowTimezone from '@src/components/ShowTimezone';

let mockMeta;
const mockEditPost = jest.fn();
const mockUnlockPostSaving = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { editPost: mockEditPost, unlockPostSaving: mockUnlockPostSaving } ),
	useSelect: ( callback ) => callback( () => ( { getEditedPostAttribute: () => mockMeta } ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	SelectControl: ( { label, value, onChange, children } ) => (
		<select aria-label={ label } value={ value } onChange={ ( event ) => onChange( event.target.value ) }>
			{ children }
		</select>
	),
} ) );

it( "follows the block and the site until the event chooses, and saves the event's choice", () => {
	const { rerender } = render( <ShowTimezone /> );
	const select = screen.getByRole( 'combobox', { name: 'Append time zone' } );

	expect( select.selectedOptions[ 0 ].textContent ).toBe( 'Default' );

	fireEvent.change( select, { target: { value: 'never' } } );
	expect( mockEditPost ).toHaveBeenCalledWith( { meta: { gatherpress_show_timezone: 'never' } } );
	expect( mockUnlockPostSaving ).toHaveBeenCalled();

	mockMeta = { gatherpress_show_timezone: 'always' };
	rerender( <ShowTimezone /> );
	expect( select.selectedOptions[ 0 ].textContent ).toBe( 'Always' );
} );
