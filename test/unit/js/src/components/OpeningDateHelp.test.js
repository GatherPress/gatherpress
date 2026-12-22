/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import OpeningDateHelp from '@src/components/OpeningDateHelp';

describe( 'OpeningDateHelp', () => {
	it( 'explains the brackets and links to the date formats', () => {
		render( <OpeningDateHelp /> );

		expect( screen.getByText( /\[F j, Y\]/ ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'https://wordpress.org/documentation/article/customize-date-and-time-format/',
		);
	} );
} );
