/**
 * External dependencies
 */
import { afterAll, describe, expect, it, jest, beforeEach } from '@jest/globals';
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import '@testing-library/jest-dom';
import moment from 'moment';
import 'moment-timezone';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import RepeatSchedule from '@src/components/RepeatSchedule';
import { printConfig } from '../../print-config';

// A Proxy replaces only the two hooks, since the helpers need the real store.
jest.mock( '@wordpress/data', () => {
	const mockActual = jest.requireActual( '@wordpress/data' );
	const mockHooks = {
		useDispatch: jest.fn(),
		useSelect: jest.fn(),
	};

	return new Proxy( mockActual, {
		get: ( target, prop ) =>
			prop in mockHooks ? mockHooks[ prop ] : target[ prop ],
	} );
} );

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// The preview asks the server, and has tests of its own; here only what it's given matters.
const mockPreviewed = jest.fn();

jest.mock( '@src/components/RepeatSchedule/Preview', () => ( { value, choices, onChoose } ) => (
	<>
		{ void mockPreviewed( value ) }
		<output data-testid="repeat-preview">{ JSON.stringify( value ) }</output>
		<output data-testid="repeat-choices">{ JSON.stringify( choices ) }</output>
		<button type="button" onClick={ () => onChoose( { default: 'next' } ) }>Choose next</button>
	</>
) );

// The venue control has tests of its own too.
jest.mock( '@src/components/RepeatSchedule/RuleVenue', () => ( { venue, onChange } ) => (
	<input aria-label="Venue" value={ venue } onChange={ ( e ) => onChange( Number( e.target.value ) ) } />
) );

jest.mock( '@wordpress/components', () => {
	const mockReact = jest.requireActual( 'react' );

	const BaseControl = ( { label, help, children } ) => (
		<div role="group" aria-label={ label }>
			{ children }
			{ help }
		</div>
	);

	BaseControl.VisualLabel = ( { as: Tag = 'span', children } ) => <Tag>{ children }</Tag>;

	return {
		BaseControl,
		Button: mockReact.forwardRef( ( {
			children,
			icon,
			label,
			onClick,
			isPressed,
			id,
			'aria-label': ariaLabel,
			'aria-labelledby': labeledBy,
			'aria-describedby': describedBy,
		}, ref ) => (
			<button
				ref={ ref }
				id={ id }
				type="button"
				aria-label={ label ?? ariaLabel }
				aria-labelledby={ labeledBy }
				aria-describedby={ describedBy }
				aria-pressed={ isPressed }
				onClick={ onClick }
			>
				{ icon }
				{ children }
			</button>
		) ),
		DatePicker: ( { currentDate, isInvalidDate, onChange } ) => (
			<input
				type="date"
				aria-label="Pick an occurrence"
				// The predicate itself, so a test can ask about any occurrence.
				ref={ ( el ) => el && Object.assign( el, { isInvalidDate } ) }
				data-past-invalid={ String( isInvalidDate( new Date( '2000-01-01T12:00:00' ) ) ) }
				value={ currentDate }
				onChange={ ( e ) => onChange( `${ e.target.value }T00:00:00` ) }
			/>
		),
		DateTimePicker: ( { currentDate, isInvalidDate, onChange } ) => (
			<input
				aria-label="Pick a date and time"
				ref={ ( el ) => el && Object.assign( el, { isInvalidDate } ) }
				value={ currentDate }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
		),
		Flex: ( { children } ) => <div>{ children }</div>,
		FlexItem: ( { children } ) => <div>{ children }</div>,
		PanelRow: ( { children } ) => <div>{ children }</div>,
		Dropdown: ( { renderToggle, renderContent } ) => (
			<div>
				{ renderToggle( { isOpen: false, onToggle: () => {} } ) }
				{ renderContent() }
			</div>
		),
		Notice: ( { children } ) => <div role="note">{ children }</div>,
		RadioControl: ( { label, selected, options, onChange } ) => (
			<fieldset aria-label={ label }>
				{ options.map( ( option ) => (
					<input
						key={ option.value }
						type="radio"
						aria-label={ option.label }
						checked={ selected === option.value }
						// On click, so picking the option already chosen still reports it.
						readOnly
						onClick={ () => onChange( option.value ) }
					/>
				) ) }
			</fieldset>
		),
		SelectControl: mockReact.forwardRef( ( { label, value, options, onChange }, ref ) => (
			<select ref={ ref } aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
		) ),
		__experimentalHStack: ( { children, role, 'aria-label': label } ) => (
			<div role={ role } aria-label={ label }>
				{ children }
			</div>
		),
		__experimentalVStack: ( { children } ) => <div>{ children }</div>,
		__experimentalText: ( { children, id } ) => <p id={ id }>{ children }</p>,
		__experimentalInputControlSuffixWrapper: ( { children } ) => <span>{ children }</span>,
		__experimentalNumberControl: ( { label, max, value, suffix, onChange } ) => (
			<span>
				<input aria-label={ label } type="number" max={ max } value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
				{ suffix }
			</span>
		),
		__experimentalToggleGroupControl: ( { label, help, value, onChange, children } ) => (
			<fieldset aria-label={ label }>
				{ mockReact.Children.map( children, ( child ) => (
					<button
						type="button"
						aria-pressed={ value === child.props.value }
						onClick={ () => onChange( child.props.value ) }
					>
						{ child.props.label }
					</button>
				) ) }
				{ help && <p>{ help }</p> }
			</fieldset>
		),
		__experimentalToggleGroupControlOption: () => null,
	};
} );

const past = JSON.stringify( { dateTimeStart: '2020-01-06 19:00:00', timezone: 'UTC' } );
const future = JSON.stringify( { dateTimeStart: '2099-01-05 19:00:00', timezone: 'UTC' } );
// Only the occurrence is faked, at a fixed moment, so a run across midnight can't move tomorrow.
const FAKED_DATE_ONLY = {
	now: new Date( '2026-12-06T12:00:00Z' ),
	doNotFake: [
		'hrtime',
		'nextTick',
		'performance',
		'queueMicrotask',
		'requestAnimationFrame',
		'cancelAnimationFrame',
		'requestIdleCallback',
		'cancelIdleCallback',
		'setImmediate',
		'clearImmediate',
		'setInterval',
		'clearInterval',
		'setTimeout',
		'clearTimeout',
	],
};

jest.useFakeTimers( FAKED_DATE_ONLY );

const tomorrow = moment().tz( 'UTC' ).add( 1, 'day' ).format( 'YYYY-MM-DD' );
const weekly = {
	frequency: 'WEEKLY',
	interval: 1,
	weekdays: [ 'MO' ],
	month_day: null,
	ordinal_weekday: null,
	ends_on: null,
	times: [ '19:00' ],
	duration: 90,
	starts_on: '2020-01-06',
};

/**
 * Points the mocked stores at an editor state.
 *
 * @since TBD
 *
 * @param {Object} state The saved and edited field, status, saved and edited JSON, occurrences, and saved and edited
 *                       all-day flag.
 *
 * @return {void}
 */
const mockEditor = ( state ) => {
	const {
		saved = null,
		edited = saved,
		status = 'draft',
		json = future,
		editedJson = json,
		start = '2099-01-05 19:00:00',
		end = '2099-01-05 20:30:00',
		isAllDay = false,
		savedAllDay = isAllDay,
	} = state;
	const current = {
		gatherpress_repeat: saved,
		status,
		meta: { gatherpress_datetime: json, gatherpress_is_all_day: savedAllDay },
	};

	useSelect.mockImplementation( ( callback ) =>
		callback( ( store ) =>
			'core/editor' === store
				? {
					getCurrentPostAttribute: ( key ) => current[ key ],
					getEditedPostAttribute: ( key ) =>
						'meta' === key ? { gatherpress_datetime: editedJson, gatherpress_is_all_day: isAllDay } : edited,
				}
				: {
					getDateTimeStart: () => start,
					getDateTimeEnd: () => end,
					getTimezone: () => 'UTC',
				},
		),
	);
};

afterAll( () => {
	jest.useRealTimers();
} );

describe( 'RepeatSchedule component', () => {
	const mockEditPost = jest.fn();
	const mockLock = jest.fn();
	const mockUnlock = jest.fn();
	const openControls = () => fireEvent.click( screen.getByRole( 'button', { name: 'Change the schedule' } ) );
	const lastSaved = () => mockEditPost.mock.calls.at( -1 )[ 0 ].gatherpress_repeat;

	beforeEach( () => {
		jest.clearAllMocks();
		useDispatch.mockReturnValue( {
			editPost: mockEditPost,
			lockPostSaving: mockLock,
			unlockPostSaving: mockUnlock,
		} );
	} );

	it( 'leaves a schedule it can\'t show alone, with a note', () => {
		mockEditor( { saved: { pattern: weekly, showable: false } } );
		render( <RepeatSchedule /> );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'can\'t be changed here' );
		expect( screen.queryByLabelText( 'Repeats' ) ).not.toBeInTheDocument();
	} );

	it( 'starts a draft repeating from its start date, without a change date', () => {
		mockEditor( { saved: { pattern: null, showable: true } } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'Does not repeat.' ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'WEEKLY' } } );

		// January 5, 2099 is a Monday.
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { frequency: 'WEEKLY', weekdays: [ 'MO' ] } ),
		} );
		expect( lastSaved().pattern ).not.toHaveProperty( 'times' );
		expect( lastSaved().pattern ).not.toHaveProperty( 'duration' );
	} );

	it( 'keeps to the largest interval the server allows', () => {
		mockEditor( { saved: { pattern: weekly } } );
		render( <RepeatSchedule /> );

		const type = ( value ) =>
			fireEvent.change( screen.getByLabelText( 'Every how many weeks' ), { target: { value } } );

		type( '5000' );
		expect( lastSaved().pattern.interval ).toBe( 1000 );

		cleanup();
		printConfig( { repeatMaxInterval: 12 } );
		render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Every how many weeks' ) ).toHaveAttribute( 'max', '12' );
		type( '5000' );
		expect( lastSaved().pattern.interval ).toBe( 12 );
	} );

	it( 'edits a draft\'s interval, weekdays and end date, without sending a time or length', () => {
		mockEditor( { saved: { pattern: weekly, showable: true } } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Monday' } ) ).toHaveAttribute( 'aria-pressed', 'true' );
		expect( screen.getByRole( 'button', { name: 'Monday' } ) ).toHaveTextContent( 'M' );
		expect( screen.getByText( 'Choose at least one day.' ) ).toBeInTheDocument();
		expect( screen.getByText( 'week' ) ).toBeInTheDocument();

		// The last day chosen stays chosen, and says why.
		expect( screen.getByRole( 'button', { name: 'Monday' } ) ).toHaveAttribute( 'aria-describedby' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Monday' } ) );
		expect( mockEditPost ).not.toHaveBeenCalled();
		expect( speak ).toHaveBeenCalledWith( 'Choose at least one day.' );

		fireEvent.change( screen.getByLabelText( 'Every how many weeks' ), { target: { value: '0' } } );
		expect( lastSaved().pattern.interval ).toBe( 1 );
		expect( lastSaved().pattern ).not.toHaveProperty( 'times' );
		expect( lastSaved().pattern ).not.toHaveProperty( 'duration' );

		fireEvent.change( screen.getByLabelText( 'Every how many weeks' ), { target: { value: '2' } } );
		expect( lastSaved().pattern.interval ).toBe( 2 );

		expect( screen.getByRole( 'button', { name: 'Friday' } ) ).not.toHaveAttribute( 'aria-describedby' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Friday' } ) );
		expect( lastSaved().pattern.weekdays ).toEqual( [ 'MO', 'FR' ] );

		fireEvent.click( screen.getByText( 'On a date' ) );
		expect( lastSaved().pattern.ends_on ).toBe( '2099-04-05' );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: '' } } );
		expect( lastSaved() ).toEqual( { pattern: null } );
	} );

	it( 'previews an unsaved change, and nothing without one or with an end before the first occurrence', () => {
		const edited = { pattern: { ...weekly, interval: 2 } };

		mockEditor( { saved: { pattern: weekly, showable: true } } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		mockEditor( { saved: { pattern: weekly, showable: true }, edited } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( JSON.stringify( edited ) );

		mockEditor( { saved: { pattern: weekly, showable: true }, edited: { pattern: { ...weekly, ends_on: '2099-01-01' } } } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );
	} );

	it( 'previews the saved pattern when only an unstarted series\' occurrences or all-day flag are edited', () => {
		const saved = { pattern: weekly, showable: true };
		const moved = JSON.stringify( { dateTimeStart: '2099-01-06 19:00:00', timezone: 'UTC' } );
		const followed = JSON.stringify( { pattern: weekly } );

		mockEditor( { saved, editedJson: moved } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( followed );

		mockEditor( { saved, isAllDay: true, savedAllDay: false } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( followed );

		// The meta written back in another form, with the same occurrences, isn't an edit.
		mockEditor( { saved, editedJson: JSON.stringify( { timezone: 'UTC', dateTimeStart: '2099-01-05 19:00:00' } ) } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		// A started series' first occurrence is fixed, and an ended or one-off event has no pattern to follow.
		mockEditor( { saved, status: 'publish', json: past, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		mockEditor( { saved: { pattern: { ...weekly, ends_on: '2098-12-01' }, showable: true, ended: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		mockEditor( { saved: { pattern: null, showable: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		// Nor with an end before the first occurrence.
		mockEditor( { saved: { pattern: { ...weekly, ends_on: '2099-01-01' }, showable: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );
	} );

	it( 'leaves a draft\'s pattern to the server when its occurrences change', () => {
		mockEditor( { saved: { pattern: weekly, showable: true } } );
		const { rerender } = render( <RepeatSchedule /> );

		mockEditor( { saved: { pattern: weekly, showable: true }, start: '2099-01-12 18:00:00' } );
		rerender( <RepeatSchedule /> );

		// The server moves a draft's rules with its occurrences, wherever the occurrences were edited.
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'refuses an end date before the first occurrence, saying so under the field', () => {
		const edited = { pattern: { ...weekly, ends_on: '2099-01-01' } };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited } );
		const { rerender, unmount } = render( <RepeatSchedule /> );

		const error = screen.getByText( /The end date is before the first date/ );
		const endDate = within( screen.getByRole( 'group', { name: 'End date' } ) );

		expect( endDate.getByRole( 'button' ) ).toHaveAttribute( 'aria-describedby', error.id );
		expect( mockLock ).toHaveBeenCalledWith( 'gatherpress-repeat-end' );
		expect( speak ).toHaveBeenCalledWith( error.textContent, 'assertive' );

		mockEditor( { saved: { pattern: weekly, showable: true }, edited: { pattern: { ...weekly, ends_on: '2099-02-01' } } } );
		rerender( <RepeatSchedule /> );

		expect( screen.queryByText( /The end date is before the first date/ ) ).not.toBeInTheDocument();
		expect( mockUnlock ).toHaveBeenCalledWith( 'gatherpress-repeat-end' );

		mockUnlock.mockClear();
		unmount();
		expect( mockUnlock ).toHaveBeenCalledWith( 'gatherpress-repeat-end' );
	} );

	it( 'says a started change\'s end is before the new schedule starts', () => {
		const edited = { pattern: { ...weekly, ends_on: '2000-01-01' }, from: tomorrow };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( /The end date is before the new schedule starts/ ) ).toBeInTheDocument();
	} );

	it( 'locks saving over an early end only while the controls show', () => {
		const early = { pattern: { ...weekly, ends_on: '2099-01-01' } };

		// The editor can't show this schedule, so nothing here can fix the end, and the server decides.
		mockEditor( { saved: { pattern: weekly, showable: false }, edited: early } );
		const { unmount } = render( <RepeatSchedule /> );

		expect( mockLock ).not.toHaveBeenCalled();
		expect( mockUnlock ).toHaveBeenCalledWith( 'gatherpress-repeat-end' );
		expect( speak ).not.toHaveBeenCalled();
		unmount();

		// A started series whose current occurrences differ on all day is read-only too.
		mockEditor( {
			saved: { pattern: { ...weekly, is_all_day: true, times: [] }, showable: true },
			edited: { ...early, from: tomorrow },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( mockLock ).not.toHaveBeenCalled();
	} );

	it( 'reads back an unsaved edit, and changes or clears its end date', () => {
		const edited = { pattern: { ...weekly, weekdays: [ 'MO', 'FR' ], ends_on: '2099-03-01' } };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited } );
		render( <RepeatSchedule /> );

		expect( screen.getByRole( 'button', { name: 'Friday' } ) ).toHaveAttribute( 'aria-pressed', 'true' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Monday' } ) );
		expect( lastSaved().pattern.weekdays ).toEqual( [ 'FR' ] );

		const endDate = within( screen.getByRole( 'group', { name: 'End date' } ) );

		expect( endDate.getByRole( 'button' ) ).toHaveTextContent( '2099' );
		expect( endDate.getByLabelText( 'Pick an occurrence' ) ).toHaveAttribute( 'data-past-invalid', 'true' );

		// The first occurrence and later stay selectable.
		const endInvalid = endDate.getByLabelText( 'Pick an occurrence' ).isInvalidDate;

		expect( endInvalid( new Date( '2099-01-05T12:00:00' ) ) ).toBe( false );
		expect( endInvalid( new Date( '2099-01-06T12:00:00' ) ) ).toBe( false );

		fireEvent.change( endDate.getByLabelText( 'Pick an occurrence' ), { target: { value: '2099-04-01' } } );
		expect( lastSaved().pattern.ends_on ).toBe( '2099-04-01' );

		fireEvent.click( screen.getByText( 'Never' ) );
		expect( lastSaved().pattern.ends_on ).toBeNull();
	} );

	it( 'chooses how a monthly pattern picks its day', () => {
		const monthly = { ...weekly, frequency: 'MONTHLY', weekdays: [], month_day: 5 };

		mockEditor( { saved: { pattern: monthly, showable: true } } );
		render( <RepeatSchedule /> );

		// January 5, 2099 is the first Monday.
		expect( screen.getByLabelText( 'On day 5' ) ).toBeChecked();

		fireEvent.click( screen.getByLabelText( 'On the first Monday' ) );
		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { month_day: null, ordinal_weekday: [ 1, 'MO' ] } ),
		);
	} );

	it( 'keeps a started monthly pattern\'s own day as a choice beside the event\'s own day', () => {
		const monthly = { ...weekly, frequency: 'MONTHLY', weekdays: [], month_day: 30 };
		const edited = { pattern: monthly, from: '2099-01-05' };

		mockEditor( { saved: { pattern: monthly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'On day 30' ) ).toBeChecked();
		expect( screen.getByLabelText( 'On day 5' ) ).not.toBeChecked();

		fireEvent.click( screen.getByLabelText( 'On day 30' ) );
		expect( mockEditPost ).not.toHaveBeenCalled();

		fireEvent.click( screen.getByLabelText( 'On day 5' ) );
		expect( lastSaved().pattern.month_day ).toBe( 5 );
	} );

	it( 'changes a started series from tomorrow by default, with a new time and length', () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, status: 'publish', json: past } );
		render( <RepeatSchedule /> );
		openControls();

		const start = screen.getByLabelText( 'Pick a date and time' );

		expect( screen.getByRole( 'button', { name: /^Date & time start/ } ) ).toHaveAttribute(
			'aria-describedby',
			screen.getByText( 'Occurrences before this date stay as they were.' ).id,
		);

		expect( start ).toHaveValue( `${ tomorrow } 19:00:00` );

		// Tomorrow and later stay selectable.
		const dayAfter = moment.utc( tomorrow ).add( 1, 'day' ).format( 'YYYY-MM-DD' );

		expect( start.isInvalidDate( new Date( '2000-01-01T12:00:00' ) ) ).toBe( true );
		expect( start.isInvalidDate( new Date( `${ tomorrow }T12:00:00` ) ) ).toBe( false );
		expect( start.isInvalidDate( new Date( `${ dayAfter }T12:00:00` ) ) ).toBe( false );

		fireEvent.change( start, { target: { value: '2099-06-01T20:00:00' } } );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { times: [ '20:00' ], duration: 90 } ),
			from: '2099-06-01',
		} );

		// Typed, which can be before tomorrow.
		fireEvent.change( start, { target: { value: '2000-01-01T20:00:00' } } );
		expect( lastSaved().from ).toBe( tomorrow );

		// The event's own dropdown, with its presets.
		expect( screen.getByLabelText( 'Duration' ) ).toHaveValue( '1.5' );
		fireEvent.change( screen.getByLabelText( 'Duration' ), { target: { value: '1' } } );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { times: [ '19:00' ], duration: 60 } ),
			from: tomorrow,
		} );
	} );

	it( 'shows a started series\' current schedule, and its controls only to change it', () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'Current schedule' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
		expect( screen.getByText( '7:00 pm, 1.5 hours' ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Repeats' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: /^Date & time start/ } ) ).not.toBeInTheDocument();

		openControls();

		// The button is gone, so focus moves to the group that took its place.
		expect( screen.getByRole( 'group', { name: 'New schedule' } ) ).toHaveFocus();
		expect( screen.getByRole( 'button', { name: /^Date & time start/ } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Change the schedule' } ) ).not.toBeInTheDocument();
		// Only the current schedule, as nothing has changed yet.
		expect( screen.getAllByText( /Every week on Monday/ ) ).toHaveLength( 1 );
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'says when a started series\' schedule starts, if it is still to', () => {
		const started = { status: 'publish', json: past };

		mockEditor( { ...started, saved: { pattern: { ...weekly, starts_on: tomorrow }, showable: true } } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByText( 'From December 7, 2026: Every week on Monday.' ) ).toBeInTheDocument();

		// One that starts today is under way.
		mockEditor( { ...started, saved: { pattern: { ...weekly, starts_on: '2026-12-06' }, showable: true } } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
	} );

	it( 'doesn\'t take a schedule that only had its end changed for one still to start', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, starts_on: tomorrow }, continues: true, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
	} );

	it( 'keeps a scheduled change canceled when the current schedule is kept', () => {
		const scheduled = { ...weekly, weekdays: [ 'TH' ], starts_on: '2099-02-05' };
		const editor = { saved: { pattern: weekly, scheduled, showable: true }, status: 'publish', json: past };

		mockEditor( editor );
		const { rerender } = render( <RepeatSchedule /> );

		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );

		const cancel = lastSaved();

		mockEditor( { ...editor, edited: cancel } );
		rerender( <RepeatSchedule /> );
		openControls();
		// Nothing about the schedule itself has changed, so there's no new one to sum up.
		expect( screen.queryByText( /^From December 7, 2026/ ) ).not.toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Keep the current schedule' } ) );
		expect( lastSaved() ).toEqual( cancel );
	} );

	it( 'goes back to how a running series repeats after "Does not repeat"', () => {
		const pattern = { ...weekly, weekdays: [ 'TH' ], times: [ '20:00' ], duration: 120 };
		const editor = { saved: { pattern, showable: true }, status: 'publish', json: past };

		mockEditor( { ...editor, edited: { pattern: null, from: tomorrow } } );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'WEEKLY' } } );
		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { weekdays: [ 'TH' ], times: [ '20:00' ], duration: 120 } ),
		);

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );
		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { frequency: 'DAILY', times: [ '20:00' ], duration: 120 } ),
		);
	} );

	it( 'shows a started all-day series\' current schedule without a time', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, is_all_day: true }, showable: true },
			status: 'publish',
			json: past,
			isAllDay: true,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
		expect( screen.queryByText( /7:00 pm/ ) ).not.toBeInTheDocument();
	} );

	it( 'shows a new schedule with its date beside the current one, and puts the current one back', () => {
		const saved = { pattern: weekly, showable: true };
		const started = { saved, status: 'publish', json: past };

		// Already edited, as when the panel is opened again.
		mockEditor( { ...started, edited: { pattern: { ...weekly, interval: 2, times: [ '20:00' ] }, from: '2099-06-01' } } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByText( 'Every week on Monday.' ) ).toBeInTheDocument();
		expect( screen.getByText( 'From June 1, 2099: Every 2 weeks on Monday.' ) ).toBeInTheDocument();
		expect( screen.getByText( '7:00 pm, 1.5 hours' ) ).toBeInTheDocument();
		expect( screen.getByText( '8:00 pm, 1.5 hours' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Keep the current schedule' } ) );
		// The very value that was saved, so the editor has nothing left to save.
		expect( lastSaved() ).toBe( saved );

		mockEditor( started );
		rerender( <RepeatSchedule /> );

		expect( screen.queryByRole( 'group', { name: 'New schedule' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Change the schedule' } ) ).toHaveFocus();
	} );

	it( "changes a started series' venue, and keeps it through a new frequency", () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, status: 'publish', json: past } );
		render( <RepeatSchedule /> );
		openControls();
		fireEvent.change( screen.getByRole( 'textbox', { name: 'Venue' } ), { target: { value: '8' } } );
		expect( lastSaved().pattern.venue ).toBe( 8 );

		const edited = lastSaved();

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		cleanup();
		render( <RepeatSchedule /> );
		expect( screen.getByRole( 'textbox', { name: 'Venue' } ) ).toHaveValue( '8' );
		fireEvent.change( screen.getByRole( 'combobox', { name: 'Repeats' } ), { target: { value: 'DAILY' } } );
		expect( lastSaved().pattern ).toMatchObject( { frequency: 'DAILY', venue: 8 } );

		fireEvent.change( screen.getByRole( 'textbox', { name: 'Venue' } ), { target: { value: '' } } );
		expect( lastSaved().pattern.venue ).toBeUndefined();
	} );

	it( 'names the venue of the current and the scheduled schedule, and only when they have one', () => {
		const later = { ...weekly, starts_on: '2099-06-01', venue: 8, venue_name: 'Park' };
		const started = { status: 'publish', json: past };

		mockEditor( {
			...started,
			saved: { pattern: { ...weekly, venue: 7, venue_name: 'Hall' }, scheduled: later, showable: true },
		} );
		render( <RepeatSchedule /> );
		expect( screen.getByText( 'At Hall' ) ).toBeInTheDocument();
		expect( screen.getByText( 'At Park' ) ).toBeInTheDocument();

		cleanup();
		mockEditor( { ...started, saved: { pattern: weekly, scheduled: { ...later, venue: 0, venue_name: '' }, showable: true } } );
		render( <RepeatSchedule /> );
		expect( screen.queryByText( /^At |venue was deleted/ ) ).not.toBeInTheDocument();

		cleanup();
		mockEditor( { ...started, saved: { pattern: weekly, scheduled: { ...later, venue_name: '' }, showable: true } } );
		render( <RepeatSchedule /> );
		expect( screen.getByText( 'Its venue was deleted, so its dates have none.' ) ).toBeInTheDocument();
	} );

	it( 'keeps the venue of a series that has not started through a new frequency', () => {
		mockEditor( { saved: { pattern: { ...weekly, venue: 8 }, showable: true }, status: 'publish', json: future } );
		render( <RepeatSchedule /> );
		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );
		expect( lastSaved().pattern ).toMatchObject( { frequency: 'DAILY', venue: 8 } );
	} );

	it( 'offers no venue of its own before the series has started', () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, status: 'draft', json: future } );
		render( <RepeatSchedule /> );
		expect( screen.queryByRole( 'textbox', { name: 'Venue' } ) ).not.toBeInTheDocument();
	} );

	it( 'closes the controls once a change is saved, and leaves focus where it is', () => {
		const started = { status: 'publish', json: past };
		const next = { ...weekly, interval: 2 };
		const editor = ( state ) => {
			mockEditor( { ...started, ...state } );

			return (
				<>
					<button type="button">Save</button>
					<RepeatSchedule />
				</>
			);
		};
		const { rerender } = render( editor( { saved: { pattern: weekly, showable: true } } ) );

		openControls();
		rerender( editor( { saved: { pattern: weekly, showable: true }, edited: { pattern: next, from: tomorrow } } ) );
		screen.getByRole( 'button', { name: 'Save' } ).focus();
		rerender( editor( { saved: { pattern: next, showable: true } } ) );

		expect( screen.queryByRole( 'group', { name: 'New schedule' } ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Every 2 weeks on Monday.' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toHaveFocus();
	} );

	it( 'stops a running series from a chosen date', () => {
		const edited = { pattern: null, from: tomorrow };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( 'From December 7, 2026: Does not repeat.' ) ).toBeInTheDocument();

		// A stop has a date, but no time or length.
		expect( screen.getByRole( 'button', { name: /^Date start/ } ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Duration' ) ).not.toBeInTheDocument();
		fireEvent.change( screen.getByLabelText( 'Pick an occurrence' ), { target: { value: '2099-06-01' } } );
		expect( lastSaved() ).toEqual( { pattern: null, from: '2099-06-01' } );
	} );

	it( 'asks when a started event that didn\'t repeat starts to, only once it does', () => {
		const started = { saved: { pattern: null, showable: true }, status: 'publish', json: past };

		mockEditor( started );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.queryByText( 'Current schedule' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: /^Date & time start/ } ) ).not.toBeInTheDocument();

		mockEditor( { ...started, edited: { pattern: weekly, from: tomorrow } } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByRole( 'button', { name: /^Date & time start/ } ) ).toBeInTheDocument();
	} );

	it( 'saves a choice for removed RSVPs with the change, without asking the preview about it', () => {
		const rsvps = { default: 'cancel' };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited: { pattern: weekly, rsvps } } );
		const { unmount } = render( <RepeatSchedule /> );

		expect( JSON.parse( screen.getByTestId( 'repeat-preview' ).textContent ) ).toEqual( { pattern: weekly } );
		expect( screen.getByTestId( 'repeat-choices' ) ).toHaveTextContent( JSON.stringify( rsvps ) );

		// A later edit keeps the choice.
		fireEvent.click( screen.getByRole( 'button', { name: 'Friday' } ) );
		expect( lastSaved().rsvps ).toEqual( rsvps );

		fireEvent.click( screen.getByRole( 'button', { name: 'Choose next' } ) );
		expect( lastSaved().rsvps ).toEqual( { default: 'next' } );
		expect( lastSaved().from ).toBeUndefined();
		unmount();

		// A started series keeps its change date.
		mockEditor( {
			saved: { pattern: weekly, showable: true },
			edited: { pattern: weekly, from: '2099-06-01' },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Choose next' } ) );
		expect( lastSaved() ).toEqual( expect.objectContaining( { from: '2099-06-01', rsvps: { default: 'next' } } ) );
	} );

	it( 'gives the preview the same value when only a choice changes, so it doesn\'t ask again', () => {
		const saved = { pattern: weekly, showable: true };

		mockPreviewed.mockClear();
		mockEditor( { saved, edited: { pattern: weekly } } );
		const { rerender } = render( <RepeatSchedule /> );

		mockEditor( { saved, edited: { pattern: weekly, rsvps: { default: 'next' } } } );
		rerender( <RepeatSchedule /> );

		expect( screen.getByTestId( 'repeat-choices' ) ).toHaveTextContent( 'next' );
		expect( mockPreviewed.mock.calls.length ).toBeGreaterThan( 1 );
		expect( new Set( mockPreviewed.mock.calls.map( ( [ value ] ) => value ) ).size ).toBe( 1 );
	} );

	it( 'keeps the choices and a canceled scheduled change when the change date moves to tomorrow', () => {
		const edited = { pattern: weekly, from: '2000-01-01', scheduled: null, rsvps: { default: 'next' } };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( lastSaved() ).toEqual(
			expect.objectContaining( { from: tomorrow, scheduled: null, rsvps: { default: 'next' } } ),
		);
	} );

	it( 'moves a change date left from before midnight to tomorrow', () => {
		const edited = { pattern: weekly, from: '2000-01-01' };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Pick a date and time' ) ).toHaveValue( `${ tomorrow } 19:00:00` );
		expect( lastSaved().from ).toBe( tomorrow );
	} );

	it( 'keeps a started all-day series\' change date, without a time', () => {
		const allDay = { ...weekly, is_all_day: true, times: [] };
		const edited = { pattern: { ...allDay, times: undefined, duration: undefined }, from: '2099-06-01' };

		mockEditor( {
			saved: { pattern: allDay, showable: true },
			edited,
			status: 'publish',
			json: past,
			isAllDay: true,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByRole( 'button', { name: /^Date start/ } ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Duration' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'From June 1, 2099: Every week on Monday.' ) ).toBeInTheDocument();
	} );

	it( 'reads an edit without a pattern as not repeating, and one without a time or length as having the event\'s', () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, edited: {} } );
		const { unmount } = render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Repeats' ) ).toHaveValue( '' );
		unmount();

		const edited = { pattern: { ...weekly, times: undefined, duration: undefined } };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Pick a date and time' ) ).toHaveValue( `${ tomorrow } 19:00:00` );
		expect( screen.getByLabelText( 'Duration' ) ).toHaveValue( '1.5' );
		// The summary has the values the fields show, beside the current schedule's.
		expect( screen.getAllByText( '7:00 pm, 1.5 hours' ) ).toHaveLength( 2 );
	} );

	it( 'lists a started series\' earlier schedules, also when its current one can\'t be changed', () => {
		const earlier = [ { ...weekly, ends_on: '2020-03-02', is_all_day: false, showable: true } ];
		const toggle = () => screen.queryByRole( 'button', { name: 'Earlier schedules (1)' } );
		const started = { status: 'publish', json: past };

		mockEditor( { ...started, saved: { pattern: weekly, showable: true, earlier } } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( toggle() ).toBeInTheDocument();

		mockEditor( { ...started, saved: { pattern: weekly, showable: false, earlier } } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByText( /can't show as one pattern/ ) ).toBeInTheDocument();
		expect( toggle() ).toBeInTheDocument();

		mockEditor( { ...started, isAllDay: true, saved: { pattern: weekly, showable: true, earlier } } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByText( /differ on all day/ ) ).toBeInTheDocument();
		expect( toggle() ).toBeInTheDocument();

		// A save replaces every rule of a draft, so none of them is kept as its past.
		mockEditor( { saved: { pattern: weekly, showable: true, earlier } } );
		rerender( <RepeatSchedule /> );
		expect( toggle() ).not.toBeInTheDocument();
	} );

	it( 'says when a series ended', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, ends_on: '2020-03-02' }, ended: true, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByText( /This series ended on/ ) ).toBeInTheDocument();
		expect( screen.queryByText( '7:00 pm, 1.5 hours' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'Repeats' ) ).not.toBeInTheDocument();

		openControls();
		expect( screen.getByLabelText( 'Repeats' ) ).toHaveValue( '' );
	} );

	it( 'shows a scheduled change, which can be canceled', () => {
		const scheduled = { ...weekly, weekdays: [ 'TH' ], starts_on: '2099-02-05' };

		mockEditor( {
			saved: { pattern: weekly, scheduled, showable: true },
			status: 'publish',
			json: past,
		} );
		const { unmount } = render( <RepeatSchedule /> );

		expect( screen.getByText( /From .*: Every week on Thursday\./ ) ).toBeInTheDocument();

		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { weekdays: [ 'MO' ] } ),
			from: tomorrow,
			scheduled: null,
		} );
		// The button goes with the change, so focus moves to a control that stays, and the result is said.
		expect( screen.getByRole( 'button', { name: 'Change the schedule' } ) ).toHaveFocus();
		expect( speak ).toHaveBeenCalledWith( 'Scheduled change canceled. Save the event to apply it.' );
		unmount();

		// Once canceled, it isn't shown, and a series set not to repeat cancels with its saved pattern.
		mockEditor( {
			saved: { pattern: weekly, scheduled, showable: true },
			edited: { pattern: null, scheduled: null },
			status: 'publish',
			json: past,
		} );
		const { unmount: unmountCanceled } = render( <RepeatSchedule /> );

		expect( screen.queryByText( 'Cancel this scheduled change' ) ).not.toBeInTheDocument();
		unmountCanceled();

		mockEditor( {
			saved: { pattern: weekly, scheduled, showable: true },
			edited: { pattern: null },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );
		expect( lastSaved().pattern ).toEqual( expect.objectContaining( { weekdays: [ 'MO' ] } ) );
		expect( screen.getByLabelText( 'Repeats' ) ).toHaveFocus();
	} );

	it( 'keeps a canceled scheduled change canceled through later edits', () => {
		const scheduled = { ...weekly, weekdays: [ 'TH' ], starts_on: '2099-02-05' };
		const editable = { ...weekly };
		const editor = {
			saved: { pattern: weekly, scheduled, showable: true },
			status: 'publish',
			json: past,
		};

		delete editable.starts_on;

		mockEditor( editor );
		const { rerender, unmount } = render( <RepeatSchedule /> );

		// Cancel, then edit, in one session: the editor store holds what was canceled.
		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );
		mockEditor( { ...editor, edited: lastSaved() } );
		rerender( <RepeatSchedule /> );

		// Canceling alone leaves the current schedule as it is, so no new one shows.
		expect( screen.queryByRole( 'group', { name: 'New schedule' } ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Cancel this scheduled change' ) ).not.toBeInTheDocument();
		openControls();

		fireEvent.change( screen.getByLabelText( 'Every how many weeks' ), { target: { value: '2' } } );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { interval: 2 } ),
			from: tomorrow,
			scheduled: null,
		} );
		unmount();

		// A change date left from before midnight moves to tomorrow, still canceled.
		mockEditPost.mockClear();
		mockEditor( {
			saved: { pattern: weekly, scheduled, showable: true },
			edited: { pattern: editable, from: '2020-01-01', scheduled: null },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( lastSaved() ).toEqual( { pattern: editable, from: tomorrow, scheduled: null } );
	} );

	it( 'doesn\'t save a schedule it can\'t show again when the occurrences change', () => {
		mockEditor( { saved: { pattern: weekly, showable: false } } );
		const { rerender } = render( <RepeatSchedule /> );

		mockEditor( { saved: { pattern: weekly, showable: false }, start: '2099-01-12 18:00:00' } );
		rerender( <RepeatSchedule /> );

		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'shows the interval\'s unit for each frequency', () => {
		const units = [
			[ { ...weekly, frequency: 'DAILY', weekdays: [] }, 'day' ],
			[ { ...weekly, frequency: 'MONTHLY', weekdays: [], month_day: 5 }, 'month' ],
			[ { ...weekly, frequency: 'YEARLY', weekdays: [], interval: 2 }, 'years' ],
		];

		units.forEach( ( [ pattern, unit ] ) => {
			mockEditor( { saved: { pattern, showable: true } } );
			const { unmount } = render( <RepeatSchedule /> );

			expect( screen.getByText( unit ) ).toBeInTheDocument();
			unmount();
		} );
	} );

	it( 'explains that a series that never ends keeps adding occurrences', () => {
		const help = 'Keeps repeating. New occurrences are added as time goes on.';

		mockEditor( { saved: { pattern: weekly, showable: true } } );
		const { unmount } = render( <RepeatSchedule /> );

		expect( screen.getByText( help ) ).toBeInTheDocument();
		unmount();

		mockEditor( { saved: { pattern: { ...weekly, ends_on: '2099-06-01' }, showable: true } } );
		render( <RepeatSchedule /> );

		expect( screen.queryByText( help ) ).not.toBeInTheDocument();
	} );

	it( 'shows and keeps the series\' own end, as the server reads it, while a change is scheduled', () => {
		const scheduled = { ...weekly, weekdays: [ 'TH' ], starts_on: '2099-02-05', ends_on: null };

		// The server reports the series' end, not the day before the change, so the series never ends.
		mockEditor( {
			saved: { pattern: { ...weekly, ends_on: null }, scheduled, showable: true },
			status: 'publish',
			json: past,
		} );
		const { unmount } = render( <RepeatSchedule /> );

		openControls();
		expect( screen.getByText( 'Never' ) ).toHaveAttribute( 'aria-pressed', 'true' );

		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );
		expect( lastSaved().pattern.ends_on ).toBeNull();
		unmount();

		// A series that ends keeps that end through a cancel.
		mockEditor( {
			saved: { pattern: { ...weekly, ends_on: '2099-06-01' }, scheduled, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		openControls();
		expect( screen.getByText( 'On a date' ) ).toHaveAttribute( 'aria-pressed', 'true' );

		fireEvent.click( screen.getByText( 'Cancel this scheduled change' ) );
		expect( lastSaved().pattern.ends_on ).toBe( '2099-06-01' );
	} );

	it( 'gives a started event\'s new pattern the event\'s own weekday', () => {
		// January 7, 2020 is a Tuesday.
		mockEditor( {
			saved: { pattern: null, showable: true },
			status: 'publish',
			json: past,
			start: '2020-01-07 19:00:00',
		} );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'WEEKLY' } } );
		expect( lastSaved().pattern.weekdays ).toEqual( [ 'TU' ] );
		expect( lastSaved().from ).toBe( tomorrow );
	} );

	it( 'keeps a started change\'s time and length through a new frequency', () => {
		const edited = { pattern: { ...weekly, times: [ '20:00' ], duration: 60 }, from: tomorrow };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );
		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { frequency: 'DAILY', times: [ '20:00' ], duration: 60 } ),
		);
	} );

	it( 'keeps a time and length edited in the same session through a new frequency', () => {
		// Undefined until the first edit, so the editor shows the saved pattern.
		let edited;
		const reflect = () =>
			mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );

		// Each edit shows on the next render, as the editor store would.
		mockEditPost.mockImplementation( ( changes ) => {
			edited = changes.gatherpress_repeat;
			reflect();
		} );
		reflect();

		const { rerender } = render( <RepeatSchedule /> );

		openControls();
		fireEvent.change( screen.getByLabelText( 'Pick a date and time' ), { target: { value: `${ tomorrow }T20:00:00` } } );
		rerender( <RepeatSchedule /> );
		fireEvent.change( screen.getByLabelText( 'Duration' ), { target: { value: '1' } } );
		rerender( <RepeatSchedule /> );
		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );

		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { frequency: 'DAILY', times: [ '20:00' ], duration: 60 } ),
		);
	} );

	it( 'sends no time or length when a draft changes an existing frequency', () => {
		mockEditor( { saved: { pattern: weekly, showable: true } } );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );

		expect( lastSaved().pattern.frequency ).toBe( 'DAILY' );
		expect( lastSaved().pattern ).not.toHaveProperty( 'times' );
		expect( lastSaved().pattern ).not.toHaveProperty( 'duration' );
	} );

	it( 'leaves a started series alone when its current occurrences and first occurrence differ on all day', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, is_all_day: true, times: [] }, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'differ on all day' );
		expect( screen.queryByLabelText( 'Repeats' ) ).not.toBeInTheDocument();
	} );
} );
