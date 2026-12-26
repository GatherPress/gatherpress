/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { createEvent, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useBlockInsertion } from '@src/blocks/venue-detail/hooks/use-block-insertion';

const mockInsertBlocks = jest.fn();
const mockSelectBlock = jest.fn();

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );
jest.mock( '@wordpress/blocks', () => ( { createBlock: ( name ) => ( { name, clientId: 'new' } ) } ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { insertBlocks: mockInsertBlocks, selectBlock: mockSelectBlock } ),
	useSelect: ( callback ) => callback( () => ( { getBlockRootClientId: () => 'root', getBlockIndex: () => 3 } ) ),
} ) );

const paragraph = { name: 'core/paragraph', clientId: 'new' };

describe( 'useBlockInsertion', () => {
	const insertBlocksAfter = jest.fn();
	const Field = ( { text } ) => {
		const { handleKeyDown } = useBlockInsertion( 'detail', insertBlocksAfter );

		return <div role="textbox" tabIndex={ 0 } onKeyDown={ handleKeyDown }>{ text }</div>;
	};
	// Presses a key with the cursor after so many characters, and tells whether the browser would still act on it.
	const press = ( text, cursor, key = {} ) => {
		render( <Field text={ text } /> );

		const field = screen.getByRole( 'textbox' );
		const event = createEvent.keyDown( field, { key: 'Enter', ...key } );

		document.getSelection().removeAllRanges();

		if ( null !== cursor ) {
			document.getSelection().collapse( field.firstChild ?? field, cursor );
		}

		fireEvent( field, event );

		return ! event.defaultPrevented;
	};

	beforeEach( () => jest.clearAllMocks() );

	it( 'adds a paragraph before with Enter at the start', () => {
		expect( press( '555', 0 ) ).toBe( false );
		expect( mockInsertBlocks ).toHaveBeenCalledWith( paragraph, 3, 'root' );
		expect( mockSelectBlock ).toHaveBeenCalledWith( 'new' );
		expect( insertBlocksAfter ).not.toHaveBeenCalled();
	} );

	it( 'adds a paragraph after with Enter at the end', () => {
		press( '555', 3 );
		expect( insertBlocksAfter ).toHaveBeenCalledWith( [ paragraph ] );
		expect( mockInsertBlocks ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'in the middle', 1 ],
		[ 'without a cursor', null ],
	] )( 'adds nothing with Enter %s, not even a line break', ( _, cursor ) => {
		expect( press( '555', cursor ) ).toBe( false );
		expect( mockInsertBlocks ).not.toHaveBeenCalled();
		expect( insertBlocksAfter ).not.toHaveBeenCalled();
	} );

	it( 'leaves other keys alone', () => {
		expect( press( '555', 0, { key: 'a' } ) ).toBe( true );
		expect( mockInsertBlocks ).not.toHaveBeenCalled();
	} );

	it( 'leaves Shift and Enter alone', () => {
		expect( press( '555', 0, { shiftKey: true } ) ).toBe( true );
		expect( mockInsertBlocks ).not.toHaveBeenCalled();
	} );
} );
