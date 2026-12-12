/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import Preview, { PREVIEW_DELAY, dateWithRsvps } from '@src/components/RepeatSchedule/Preview';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) => <div role="note">{ children }</div>,
	__experimentalText: ( { children, isDestructive } ) => (
		<p data-destructive={ isDestructive ? 'true' : undefined }>{ children }</p>
	),
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
} ) );

const value = { pattern: { frequency: 'WEEKLY', interval: 2 } };
const none = { total: 0, dates: [] };

/**
 * Points the mocked editor at an event's edited meta.
 *
 * @since TBD
 *
 * @param {Object|undefined} meta The edited meta.
 *
 * @return {void}
 */
const mockEditor = ( meta ) => {
	useSelect.mockImplementation( ( callback ) =>
		callback( () => ( {
			getCurrentPostId: () => 42,
			getEditedPostAttribute: () => meta,
		} ) ),
	);
};

/**
 * Lets the delay pass and the request settle.
 *
 * @since TBD
 *
 * @return {Promise<void>} Once settled.
 */
const settle = async () => {
	await act( async () => {
		jest.advanceTimersByTime( PREVIEW_DELAY );
	} );
};

describe( 'RepeatSchedule Preview', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
		mockEditor( { gatherpress_datetime: '{"dateTimeStart":"2099-01-05 19:00:00"}', gatherpress_is_all_day: 1 } );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows nothing and asks nothing without a change', async () => {
		const { container } = render( <Preview value={ null } /> );

		await settle();

		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'asks once edits stop, with what a save would send, and lists the dates', async () => {
		apiFetch.mockResolvedValue( {
			removed: {
				total: 12,
				dates: [
					{ id: '20990112T190000', label: 'January 12, 2099 7:00 pm', rsvps: 3 },
					{ id: '20990126T190000', label: 'January 26, 2099 7:00 pm', rsvps: 0 },
				],
			},
			moved: {
				total: 1,
				dates: [
					{
						from: { id: '20990119T190000', label: 'January 19, 2099 7:00 pm', rsvps: 1 },
						to: { id: '20990120T190000', label: 'January 20, 2099 7:00 pm', rsvps: 0 },
					},
				],
			},
			added: { total: 1, dates: [ { id: '20990202T190000', label: 'February 2, 2099 7:00 pm', rsvps: 0 } ] },
		} );

		const { container } = render( <Preview value={ value } /> );

		// Nothing until the delay passes.
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container ).toBeEmptyDOMElement();

		await settle();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/gatherpress/v1/event/repeat-preview',
			method: 'POST',
			data: {
				post_id: 42,
				gatherpress_repeat: value,
				meta: { gatherpress_datetime: '{"dateTimeStart":"2099-01-05 19:00:00"}', gatherpress_is_all_day: true },
			},
		} );
		expect( screen.getByText( 'Saving this change will:' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Some removed dates have RSVPs.' );
		expect( screen.getByText( 'Remove these dates' ) ).toBeInTheDocument();
		expect( screen.getByText( 'January 12, 2099 7:00 pm (3 RSVPs)' ) ).toHaveAttribute( 'data-destructive', 'true' );
		expect( screen.getByText( 'January 26, 2099 7:00 pm' ) ).not.toHaveAttribute( 'data-destructive' );
		expect( screen.getByText( 'And 10 more dates.' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'January 19, 2099 7:00 pm (1 RSVP) to January 20, 2099 7:00 pm' ),
		).not.toHaveAttribute( 'data-destructive' );
		expect( screen.getByText( 'Add these dates' ) ).toBeInTheDocument();
		expect( screen.getByText( 'February 2, 2099 7:00 pm' ) ).not.toHaveAttribute( 'data-destructive' );
	} );

	it( 'says when a change keeps every date, without a warning, and clears once the change is gone', async () => {
		apiFetch.mockResolvedValue( { removed: none, moved: none, added: none } );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();

		expect( screen.getByText( 'Saving this change keeps every upcoming date.' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();

		rerender( <Preview value={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'reads a response without groups as keeping every date', async () => {
		apiFetch.mockResolvedValue( {} );
		mockEditor( undefined );

		render( <Preview value={ value } /> );
		await settle();

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.meta ).toEqual( {
			gatherpress_datetime: undefined,
			gatherpress_is_all_day: false,
		} );
		expect( screen.getByText( 'Saving this change keeps every upcoming date.' ) ).toBeInTheDocument();
	} );

	it( 'shows why a save would be refused, and nothing for an error without a message', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'The end date has passed.' } );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();
		expect( screen.getByText( 'The end date has passed.' ) ).toBeInTheDocument();

		apiFetch.mockRejectedValueOnce( undefined );
		rerender( <Preview value={ { pattern: null } } /> );
		await settle();

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'ignores a response to an earlier edit, and asks again for the latest', async () => {
		let resolveFirst;

		apiFetch
			.mockImplementationOnce( () => new Promise( ( resolve ) => {
				resolveFirst = resolve;
			} ) )
			.mockRejectedValueOnce( { message: 'Latest.' } );

		const { rerender } = render( <Preview value={ value } /> );

		await settle();
		rerender( <Preview value={ { pattern: null } } /> );

		// The first answer comes after the edit that replaced it.
		await act( async () => {
			resolveFirst( { removed: none, moved: none, added: none } );
		} );
		expect( screen.queryByText( /keeps every upcoming date/ ) ).not.toBeInTheDocument();

		await settle();
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByText( 'Latest.' ) ).toBeInTheDocument();
	} );

	it( 'ignores a refusal of an earlier edit', async () => {
		let rejectFirst;

		apiFetch.mockImplementationOnce( () => new Promise( ( resolve, reject ) => {
			rejectFirst = reject;
		} ) );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();
		rerender( <Preview value={ null } /> );

		await act( async () => {
			rejectFirst( { message: 'Too late.' } );
		} );

		expect( container ).toBeEmptyDOMElement();
	} );
} );

describe( 'dateWithRsvps', () => {
	it( 'adds a date\'s RSVPs only when it has some', () => {
		expect( dateWithRsvps( { label: 'June 1', rsvps: 0 } ) ).toBe( 'June 1' );
		expect( dateWithRsvps( { label: 'June 1', rsvps: 2 } ) ).toBe( 'June 1 (2 RSVPs)' );
	} );
} );
