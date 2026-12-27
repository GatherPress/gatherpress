/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import Preview, { PREVIEW_DELAY, blockedNote, changeSummary, coverage, emailNote } from '@src/components/RepeatSchedule/Preview';
import { choiceFor, occurrenceWithRsvps } from '@src/components/RepeatSchedule/RsvpChoices';

jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children } ) => <div role="note">{ children }</div>,
	SelectControl: ( { label, help, value: selected, options, onChange } ) => (
		<div>
			<select aria-label={ label } value={ selected } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>{ option.label }</option>
				) ) }
			</select>
			<span>{ help }</span>
		</div>
	),
	__experimentalText: ( { children, isDestructive } ) => (
		<p data-destructive={ isDestructive ? 'true' : undefined }>{ children }</p>
	),
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
} ) );

const value = { pattern: { frequency: 'WEEKLY', interval: 2 } };
const none = { total: 0, occurrences: [] };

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

describe( 'emailNote', () => {
	const sentence = 'A few minutes after you save, people attending or on the waiting list get an email if their date is moved, removed or brought back.';
	const withRsvps = { id: 'a', label: 'A', rsvps: 2 };

	it( 'says who is emailed only when somebody is', () => {
		expect( emailNote( { notifies: true } ) ).toBe( sentence );
		expect( emailNote( { notifies: false } ) ).toBe( '' );
	} );

	it( 'is shown and announced with the preview', async () => {
		jest.useFakeTimers();
		speak.mockClear();
		mockEditor( {} );
		apiFetch.mockResolvedValue( {
			removed: { total: 1, occurrences: [ withRsvps ] },
			moved: none,
			added: none,
			through: null,
			notifies: true,
		} );

		render( <Preview value={ value } /> );
		await settle();

		expect( screen.getByText( sentence ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith(
			`Saving this change removes 1 occurrence, moves 0 occurrences and adds 0 occurrences. ${ sentence }`,
		);
		jest.useRealTimers();
	} );
} );

describe( 'blockedNote', () => {
	const sentence = 'Some added dates were on the schedule before, and still have RSVPs, comments or edits of their own. The occurrences that would have moved to them are removed instead.';

	it( 'says why occurrences are removed only when a date blocks one', () => {
		expect( blockedNote( { blocked: true } ) ).toBe( sentence );
		expect( blockedNote( { blocked: false } ) ).toBe( '' );
	} );

	it( 'is shown and announced, with the RSVPs the added date has', async () => {
		jest.useFakeTimers();
		speak.mockClear();
		mockEditor( {} );
		apiFetch.mockResolvedValue( {
			removed: { total: 1, occurrences: [ { id: 'a', label: 'A', rsvps: 0 } ] },
			moved: none,
			added: { total: 1, occurrences: [ { id: 'b', label: 'B', rsvps: 2 } ] },
			through: null,
			notifies: false,
			blocked: true,
		} );

		render( <Preview value={ value } /> );
		await settle();

		expect( screen.getByText( sentence ) ).toBeInTheDocument();
		expect( screen.getByText( 'B (2 RSVPs)' ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith(
			`Saving this change removes 1 occurrence, moves 0 occurrences and adds 1 occurrence. ${ sentence }`,
		);
		jest.useRealTimers();
	} );
} );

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

	it( 'asks once edits stop, with what a save would send, and lists the occurrences', async () => {
		apiFetch.mockResolvedValue( {
			removed: {
				total: 12,
				occurrences: [
					{ id: '20990112T190000', label: 'January 12, 2099 7:00 pm', rsvps: 3 },
					{ id: '20990126T190000', label: 'January 26, 2099 7:00 pm', rsvps: 0 },
				],
			},
			moved: {
				total: 1,
				occurrences: [
					{
						from: { id: '20990119T190000', label: 'January 19, 2099 7:00 pm', rsvps: 1 },
						to: { id: '20990120T190000', label: 'January 20, 2099 7:00 pm', rsvps: 0 },
					},
				],
			},
			added: { total: 1, occurrences: [ { id: '20990202T190000', label: 'February 2, 2099 7:00 pm', rsvps: 0 } ] },
		} );

		const { container } = render( <Preview value={ value } /> );

		// Nothing is asked until the delay passes, and the panel says an answer is on its way.
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( container ).toHaveTextContent( /^Loading the preview\.$/ );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();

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
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Some removed occurrences have RSVPs.' );
		expect( screen.getByText( 'Remove these occurrences' ) ).toBeInTheDocument();
		expect( screen.getByText( 'January 12, 2099 7:00 pm (3 RSVPs)' ) ).toHaveAttribute( 'data-destructive', 'true' );
		expect( screen.getByText( 'January 26, 2099 7:00 pm' ) ).not.toHaveAttribute( 'data-destructive' );
		expect( screen.getByText( 'And 10 more occurrences.' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'January 19, 2099 7:00 pm (1 RSVP) to January 20, 2099 7:00 pm' ),
		).not.toHaveAttribute( 'data-destructive' );
		expect( screen.getByText( 'Add these occurrences' ) ).toBeInTheDocument();
		expect( screen.getByText( 'February 2, 2099 7:00 pm' ) ).not.toHaveAttribute( 'data-destructive' );
		expect( screen.getByRole( 'list', { name: 'Remove these occurrences' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'list', { name: 'Move these occurrences, with their RSVPs' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'list', { name: 'Add these occurrences' } ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Saving this change removes 12 occurrences, moves 1 occurrence and adds 1 occurrence.' );
	} );

	it( 'keeps the last result, and its warning, until the next one arrives', async () => {
		const changes = {
			removed: { total: 1, occurrences: [ { id: '20990112T190000', label: 'January 12, 2099 7:00 pm', rsvps: 3 } ] },
			moved: none,
			added: none,
		};
		let resolveNext;

		apiFetch
			.mockResolvedValueOnce( changes )
			.mockImplementationOnce( () => new Promise( ( resolve ) => {
				resolveNext = resolve;
			} ) );

		const { rerender } = render( <Preview value={ value } /> );

		await settle();

		const warning = screen.getByRole( 'note' );

		rerender( <Preview value={ { pattern: { frequency: 'WEEKLY', interval: 3 } } } /> );
		await settle();

		// Asked again, but still showing the last result, with the same warning, marked as out of date.
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByRole( 'note' ) ).toBe( warning );
		expect( screen.getByText( 'January 12, 2099 7:00 pm (3 RSVPs)' ) ).toBeInTheDocument();
		expect( screen.getByText( /^Updating the preview\./ ) ).toBeInTheDocument();

		await act( async () => {
			resolveNext( { removed: none, moved: none, added: none } );
		} );

		expect( screen.queryByText( /^Updating the preview\./ ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Saving this change keeps every upcoming occurrence.' ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenLastCalledWith( 'Saving this change keeps every upcoming occurrence.' );
	} );

	it( 'marks a refusal as out of date while the next answer is on its way', async () => {
		let resolveNext;

		apiFetch
			.mockRejectedValueOnce( { message: 'The end date has passed.' } )
			.mockImplementationOnce( () => new Promise( ( resolve ) => {
				resolveNext = resolve;
			} ) );

		const { rerender } = render( <Preview value={ value } /> );

		await settle();
		expect( screen.queryByText( /^Updating the preview\./ ) ).not.toBeInTheDocument();

		rerender( <Preview value={ { pattern: null } } /> );
		expect( screen.getByText( 'The end date has passed.' ) ).toBeInTheDocument();
		expect( screen.getByText( /^Updating the preview\./ ) ).toBeInTheDocument();

		await settle();
		await act( async () => {
			resolveNext( { removed: none, moved: none, added: none } );
		} );

		expect( screen.queryByText( 'The end date has passed.' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( /^Updating the preview\./ ) ).not.toBeInTheDocument();
	} );

	it( 'marks an empty refusal as out of date while the next answer is on its way', async () => {
		apiFetch.mockRejectedValueOnce( undefined ).mockImplementationOnce( () => new Promise( () => {} ) );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();
		expect( container ).toBeEmptyDOMElement();

		rerender( <Preview value={ { pattern: null } } /> );
		expect( container ).toHaveTextContent( /^Updating the preview\.$/ );
	} );

	it( 'asks once for edits made before the delay passes, with the last of them', async () => {
		const last = { pattern: { frequency: 'WEEKLY', interval: 4 } };

		apiFetch.mockResolvedValue( { removed: none, moved: none, added: none } );

		const { rerender } = render( <Preview value={ value } /> );

		await act( async () => {
			jest.advanceTimersByTime( PREVIEW_DELAY - 1 );
		} );
		rerender( <Preview value={ { pattern: { frequency: 'WEEKLY', interval: 3 } } } /> );
		await act( async () => {
			jest.advanceTimersByTime( PREVIEW_DELAY - 1 );
		} );
		rerender( <Preview value={ last } /> );
		await settle();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.gatherpress_repeat ).toBe( last );
	} );

	it( 'asks nothing once closed before the delay passes', async () => {
		const { unmount } = render( <Preview value={ value } /> );

		unmount();
		await settle();

		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'asks again when the event\'s occurrences or all-day flag change', async () => {
		apiFetch.mockResolvedValue( { removed: none, moved: none, added: none } );

		const { rerender } = render( <Preview value={ value } /> );

		await settle();

		mockEditor( { gatherpress_datetime: '{"dateTimeStart":"2099-01-06 19:00:00"}', gatherpress_is_all_day: 1 } );
		rerender( <Preview value={ value } /> );
		await settle();

		mockEditor( { gatherpress_datetime: '{"dateTimeStart":"2099-01-06 19:00:00"}', gatherpress_is_all_day: 0 } );
		rerender( <Preview value={ value } /> );
		await settle();

		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data.meta ).toEqual( {
			gatherpress_datetime: '{"dateTimeStart":"2099-01-06 19:00:00"}',
			gatherpress_is_all_day: true,
		} );
		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.meta.gatherpress_is_all_day ).toBe( false );
	} );

	it( 'says how far it compared when it couldn\'t compare every occurrence', async () => {
		const through = 'December 17, 2031 7:00 pm';

		apiFetch
			.mockResolvedValueOnce( { removed: none, moved: none, added: none, through } )
			.mockResolvedValueOnce( {
				removed: { total: 1, occurrences: [ { id: '20990112T190000', label: 'January 12, 2099 7:00 pm', rsvps: 0 } ] },
				moved: none,
				added: none,
				through,
			} );

		const { rerender } = render( <Preview value={ value } /> );

		await settle();
		expect( screen.getByText( `Saving this change keeps every occurrence through ${ through }.` ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenLastCalledWith( `Saving this change keeps every occurrence through ${ through }.` );

		rerender( <Preview value={ { pattern: null } } /> );
		await settle();
		expect( screen.getByText( 'Saving this change will:' ) ).toBeInTheDocument();
		expect( screen.getByText( `This preview covers occurrences through ${ through }.` ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenLastCalledWith(
			`Saving this change removes 1 occurrence, moves 0 occurrences and adds 0 occurrences. This preview covers occurrences through ${ through }.`,
		);
	} );

	it( 'says when a change keeps every occurrence, without a warning, and clears once the change is gone', async () => {
		apiFetch.mockResolvedValue( { removed: none, moved: none, added: none } );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();

		expect( screen.getByText( 'Saving this change keeps every upcoming occurrence.' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();

		rerender( <Preview value={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'reads a response without groups as keeping every occurrence', async () => {
		apiFetch.mockResolvedValue( {} );
		mockEditor( undefined );

		render( <Preview value={ value } /> );
		await settle();

		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.meta ).toEqual( {
			gatherpress_datetime: undefined,
			gatherpress_is_all_day: false,
		} );
		expect( screen.getByText( 'Saving this change keeps every upcoming occurrence.' ) ).toBeInTheDocument();
	} );

	it( 'shows why a save would be refused, and nothing for an error without a message', async () => {
		apiFetch.mockRejectedValueOnce( { message: 'The end date has passed.' } );

		const { container, rerender } = render( <Preview value={ value } /> );

		await settle();
		expect( screen.getByText( 'The end date has passed.' ) ).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith( 'The end date has passed.' );

		apiFetch.mockRejectedValueOnce( undefined );
		rerender( <Preview value={ { pattern: null } } /> );
		await settle();

		expect( container ).toBeEmptyDOMElement();
		expect( speak ).toHaveBeenCalledTimes( 1 );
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
		expect( screen.queryByText( /keeps every upcoming occurrence/ ) ).not.toBeInTheDocument();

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

describe( 'RSVP choices', () => {
	const first = {
		id: '20990112T190000',
		label: 'January 12',
		rsvps: 3,
		targets: { next: { id: '20990201T190000', label: 'February 1' }, same_month: null },
	};
	const second = { ...first, id: '20990119T190000', label: 'January 19', rsvps: 1 };
	const show = async ( occurrences, choices ) => {
		const onChoose = jest.fn();

		apiFetch.mockResolvedValue( { removed: { total: occurrences.length, occurrences }, moved: none, added: none } );
		render( <Preview value={ value } choices={ choices } onChoose={ onChoose } /> );
		await settle();

		return onChoose;
	};

	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
		mockEditor( {} );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'keeps RSVPs until a choice is made, and offers one for the change and each occurrence', async () => {
		const onChoose = await show( [ first, second ], null );

		expect( screen.getByRole( 'note' ) ).toBeInTheDocument();
		expect( screen.getAllByText( 'RSVPs stay with this removed occurrence.' ) ).toHaveLength( 2 );
		expect( screen.queryByText( /get an email/ ) ).not.toBeInTheDocument();

		const selects = screen.getAllByRole( 'combobox' );

		expect( selects.map( ( select ) => select.value ) ).toEqual( [ 'keep', '', '' ] );

		fireEvent.change( selects[ 0 ], { target: { value: 'next' } } );
		expect( onChoose ).toHaveBeenLastCalledWith( { default: 'next' } );

		fireEvent.change( selects[ 1 ], { target: { value: 'cancel' } } );
		expect( onChoose ).toHaveBeenLastCalledWith( { occurrences: { [ first.id ]: 'cancel' } } );
	} );

	it( 'says where RSVPs go, that people are emailed, and drops the warning once none stay', async () => {
		const choices = { default: 'next', occurrences: { [ second.id ]: 'same_month' } };
		const onChoose = await show( [ first, second ], choices );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'RSVPs move to February 1.' ) ).toBeInTheDocument();
		expect( screen.getByText( /no occurrence to move to/ ) ).toBeInTheDocument();
		expect( screen.getByText( /get an email/ ) ).toBeInTheDocument();

		fireEvent.change( screen.getAllByRole( 'combobox' )[ 2 ], { target: { value: '' } } );
		expect( onChoose ).toHaveBeenLastCalledWith( { default: 'next', occurrences: {} } );
	} );

	it( 'keeps warning when some of an occurrence\'s RSVPs stay whatever is chosen', async () => {
		await show( [ { ...first, kept: 1 } ], { default: 'cancel' } );

		expect( screen.getByRole( 'note' ) ).toBeInTheDocument();
	} );

	it( 'offers nothing for RSVPs that can\'t move, which still warn', async () => {
		await show( [ first, { ...second, targets: undefined } ], { default: 'cancel' } );

		expect( screen.getByText( 'RSVPs are canceled.' ) ).toBeInTheDocument();
		expect( screen.getAllByRole( 'combobox' ) ).toHaveLength( 2 );
		expect( screen.getByRole( 'note' ) ).toBeInTheDocument();
	} );
} );

describe( 'changeSummary', () => {
	it( 'counts each kind of occurrence, and says when every occurrence stays', () => {
		expect( changeSummary( { removed: { total: 1 }, moved: { total: 2 }, added: { total: 0 } } ) ).toBe(
			'Saving this change removes 1 occurrence, moves 2 occurrences and adds 0 occurrences.',
		);
		expect( changeSummary( { added: { total: 3 } } ) ).toBe(
			'Saving this change removes 0 occurrences, moves 0 occurrences and adds 3 occurrences.',
		);
		expect( changeSummary( {} ) ).toBe( 'Saving this change keeps every upcoming occurrence.' );
	} );
} );

describe( 'coverage', () => {
	it( 'says how far the preview compared, and nothing when it compared every occurrence', () => {
		expect( coverage( 'June 1, 2031' ) ).toBe( 'This preview covers occurrences through June 1, 2031.' );
		expect( coverage( null ) ).toBe( '' );
	} );
} );

describe( 'occurrenceWithRsvps', () => {
	it( 'adds an occurrence\'s RSVPs only when it has some', () => {
		expect( occurrenceWithRsvps( { label: 'June 1', rsvps: 0 } ) ).toBe( 'June 1' );
		expect( occurrenceWithRsvps( { label: 'June 1', rsvps: 2 } ) ).toBe( 'June 1 (2 RSVPs)' );
	} );
} );

describe( 'choiceFor', () => {
	it( 'prefers the occurrence\'s own choice, then the whole change\'s, then keeping', () => {
		const choices = { default: 'next', occurrences: { A: 'cancel' } };

		expect( choiceFor( choices, 'A' ) ).toBe( 'cancel' );
		expect( choiceFor( choices, 'B' ) ).toBe( 'next' );
		expect( choiceFor( { default: 'next' }, 'A' ) ).toBe( 'next' );
		expect( choiceFor( {}, 'A' ) ).toBe( 'keep' );
		expect( choiceFor( null, 'A' ) ).toBe( 'keep' );
	} );
} );
