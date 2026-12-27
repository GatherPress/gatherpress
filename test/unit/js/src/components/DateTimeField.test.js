/**
 * External dependencies
 */
import { describe, expect, it } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import DateTimeField from '@src/components/DateTimeField';

/**
 * Coverage for the date and time field's focus. The rest is covered through the event's start and end.
 *
 * @since TBD
 */
describe( 'DateTimeField', () => {
	const field = ( props ) => (
		<DateTimeField id="end" label="End" value="2026-12-07 20:00:00" timezone="UTC" onChange={ () => {} } { ...props } />
	);

	it( 'takes focus as it appears only when asked to', () => {
		const { unmount } = render( field() );

		expect( screen.getByRole( 'button', { name: /^End/ } ) ).not.toHaveFocus();
		unmount();

		render( field( { focusOnMount: true } ) );
		expect( screen.getByRole( 'button', { name: /^End/ } ) ).toHaveFocus();
	} );
} );
