/**
 * External dependencies
 */
import { expect, it, jest } from '@jest/globals';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import UrlRewritePreview from '@src/components/UrlRewritePreview';

it( 'stops listening to the slug when it goes away', () => {
	document.body.innerHTML = '<input name="slug" />';

	const input = document.querySelector( 'input' );
	const add = jest.spyOn( input, 'addEventListener' );
	const remove = jest.spyOn( input, 'removeEventListener' );
	const attrs = { name: 'slug', value: 'event', suffix: 'sample', homeUrl: 'https://example.test' };
	const { rerender, unmount } = render( <UrlRewritePreview attrs={ attrs } /> );

	rerender( <UrlRewritePreview attrs={ attrs } /> );
	expect( add ).toHaveBeenCalledTimes( 1 );

	unmount();
	expect( remove ).toHaveBeenCalledWith( ...add.mock.calls[ 0 ] );
} );
