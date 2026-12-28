/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import { usePostTypeSupports } from '@src/helpers/event';
import { RepeatSchedulePanel } from '@src/panels/repeat-schedule';

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { title, children } ) => (
		<section aria-label={ title }>{ children }</section>
	),
} ) );
jest.mock( '@src/helpers/event', () => ( { usePostTypeSupports: jest.fn() } ) );
jest.mock( '@src/components/RepeatSchedule', () => () => <p>Repeat controls</p> );
jest.mock( '@src/components/RepeatSchedule/OccurrenceSearch', () => () => <p>Occurrence search</p> );
jest.mock( '@src/components/RepeatSchedule/KeptTitle', () => () => <p>Kept title</p> );
jest.mock( '@src/components/RepeatSchedule/UnfinishedRsvps', () => () => <p>Unfinished RSVPs</p> );

describe( 'Repeat schedule panel', () => {
	it( 'shows the repeat controls and the occurrence search in their own panel on an event', () => {
		usePostTypeSupports.mockReturnValue( true );
		render( <RepeatSchedulePanel /> );

		const panel = screen.getByRole( 'region', { name: 'Repeat schedule' } );

		expect( panel ).toHaveTextContent( 'Repeat controls' );
		expect( panel ).toHaveTextContent( 'Occurrence search' );
		// Outside the panel, so it runs with the panel closed.
		expect( panel ).not.toHaveTextContent( 'Unfinished RSVPs' );
		expect( screen.getByText( 'Unfinished RSVPs' ) ).toBeInTheDocument();
		expect( panel ).not.toHaveTextContent( 'Kept title' );
		expect( screen.getByText( 'Kept title' ) ).toBeInTheDocument();
	} );

	it( 'shows nothing on a post type without event dates', () => {
		usePostTypeSupports.mockReturnValue( false );
		const { container } = render( <RepeatSchedulePanel /> );

		expect( container ).toBeEmptyDOMElement();
	} );
} );
