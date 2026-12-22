/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import WindowDateHelp from '@src/components/WindowDateHelp';

describe( 'WindowDateHelp', () => {
	it( 'explains the brackets and links to the date formats', () => {
		render( <WindowDateHelp state="not_open_yet" /> );

		expect( screen.getByText( /\[F j, Y\], shows when RSVPs open/ ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'https://wordpress.org/documentation/article/customize-date-and-time-format/',
		);
	} );

	it( 'says closed for the Closed status', () => {
		render( <WindowDateHelp state="closed" /> );

		expect( screen.getByText( /shows when RSVPs closed/ ) ).toBeInTheDocument();
	} );
} );
