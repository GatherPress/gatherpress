/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import DateTimeRangePanel from '@src/panels/event-settings/datetime-range';

jest.mock( '@src/components/DateTimeRange', () => () => <p>Dates</p> );
jest.mock( '@src/components/ShowTimezone', () => () => <p>Timezone</p> );
jest.mock( '@src/components/EventStatus', () => () => <p>Status</p> );

describe( 'DateTimeRangePanel', () => {
	it( 'shows the date fields, the time zone display and the status', () => {
		render( <DateTimeRangePanel /> );

		expect( screen.getByText( 'Dates' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Timezone' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Status' ) ).toBeInTheDocument();
	} );
} );
