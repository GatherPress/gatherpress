/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

jest.mock( '@wordpress/block-editor', () => ( { useBlockProps: ( props ) => props } ) );

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/occurrence-selector-control/edit';

describe( 'Occurrence Selector Button Edit', () => {
	it.each( [
		[ 'previous', '‹' ],
		[ 'next', '›' ],
	] )( 'points to the %s occurrences', ( direction, arrow ) => {
		const { container } = render( <Edit attributes={ { direction } } /> );

		expect( container.firstChild.className ).toBe( `gatherpress--is-${ direction }` );
		expect( container.textContent ).toBe( arrow );
	} );
} );
