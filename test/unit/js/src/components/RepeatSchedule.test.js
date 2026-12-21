/**
 * External dependencies
 */
import { afterAll, describe, expect, it, jest, beforeEach } from '@jest/globals';
import { fireEvent, render, screen, within } from '@testing-library/react';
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
jest.mock( '@src/components/RepeatSchedule/Preview', () => ( { value } ) => (
	<output data-testid="repeat-preview">{ JSON.stringify( value ) }</output>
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
			disabled,
			'aria-label': ariaLabel,
			'aria-describedby': describedBy,
		}, ref ) => (
			<button
				ref={ ref }
				type="button"
				aria-label={ label ?? ariaLabel }
				aria-describedby={ describedBy }
				aria-pressed={ isPressed }
				// As core's `accessibleWhenDisabled`: still focusable, marked disabled.
				aria-disabled={ disabled || undefined }
				onClick={ onClick }
			>
				{ icon }
				{ children }
			</button>
		) ),
		DatePicker: ( { currentDate, isInvalidDate, onChange } ) => (
			<input
				type="date"
				aria-label="Pick a date"
				// The predicate itself, so a test can ask about any date.
				ref={ ( el ) => el && Object.assign( el, { isInvalidDate } ) }
				data-past-invalid={ String( isInvalidDate( new Date( '2000-01-01T12:00:00' ) ) ) }
				value={ currentDate }
				onChange={ ( e ) => onChange( `${ e.target.value }T00:00:00` ) }
			/>
		),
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
		TextControl: mockReact.forwardRef( ( {
			label,
			value,
			type,
			onChange,
			onBlur,
			'aria-invalid': invalid,
			'aria-describedby': describedBy,
		}, ref ) => (
			<input
				ref={ ref }
				onBlur={ onBlur }
				aria-label={ label }
				aria-invalid={ invalid }
				aria-describedby={ describedBy }
				type={ type }
				value={ value }
				onChange={ ( e ) => onChange( e.target.value ) }
			/>
		) ),
		__experimentalHStack: ( { children, role, 'aria-label': label } ) => (
			<div role={ role } aria-label={ label }>
				{ children }
			</div>
		),
		__experimentalVStack: ( { children } ) => <div>{ children }</div>,
		__experimentalText: ( { children, id } ) => <p id={ id }>{ children }</p>,
		__experimentalInputControlSuffixWrapper: ( { children } ) => <span>{ children }</span>,
		__experimentalNumberControl: ( { label, value, suffix, onChange } ) => (
			<span>
				<input aria-label={ label } type="number" value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
				{ suffix }
			</span>
		),
		__experimentalToggleGroupControl: ( { label, value, onChange, children } ) => (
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
			</fieldset>
		),
		__experimentalToggleGroupControlOption: () => null,
	};
} );

const past = JSON.stringify( { dateTimeStart: '2020-01-06 19:00:00', timezone: 'UTC' } );
const future = JSON.stringify( { dateTimeStart: '2099-01-05 19:00:00', timezone: 'UTC' } );
// Only the date is faked, at a fixed moment, so a run across midnight can't move tomorrow.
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
 * @param {Object} state The saved and edited field, status, saved and edited JSON, dates, and saved and edited all-day flag.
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

	it( 'previews an unsaved change, and nothing without one or with an end before the first date', () => {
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

	it( 'previews the saved pattern when only an unstarted series\' dates or all-day flag are edited', () => {
		const saved = { pattern: weekly, showable: true };
		const moved = JSON.stringify( { dateTimeStart: '2099-01-06 19:00:00', timezone: 'UTC' } );
		const followed = JSON.stringify( { pattern: weekly } );

		mockEditor( { saved, editedJson: moved } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( followed );

		mockEditor( { saved, isAllDay: true, savedAllDay: false } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( followed );

		// The meta written back in another form, with the same dates, isn't an edit.
		mockEditor( { saved, editedJson: JSON.stringify( { timezone: 'UTC', dateTimeStart: '2099-01-05 19:00:00' } ) } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		// A started series' first date is fixed, and an ended or one-off event has no pattern to follow.
		mockEditor( { saved, status: 'publish', json: past, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		mockEditor( { saved: { pattern: { ...weekly, ends_on: '2098-12-01' }, showable: true, ended: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		mockEditor( { saved: { pattern: null, showable: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );

		// Nor with an end before the first date.
		mockEditor( { saved: { pattern: { ...weekly, ends_on: '2099-01-01' }, showable: true }, editedJson: moved } );
		rerender( <RepeatSchedule /> );
		expect( screen.getByTestId( 'repeat-preview' ) ).toHaveTextContent( 'null' );
	} );

	it( 'leaves a draft\'s pattern to the server when its dates change', () => {
		mockEditor( { saved: { pattern: weekly, showable: true } } );
		const { rerender } = render( <RepeatSchedule /> );

		mockEditor( { saved: { pattern: weekly, showable: true }, start: '2099-01-12 18:00:00' } );
		rerender( <RepeatSchedule /> );

		// The server moves a draft's rules with its dates, wherever the dates were edited.
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'refuses an end date before the first date, saying so under the field', () => {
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

	it( 'says a started change\'s end is before the date changes apply from', () => {
		const edited = { pattern: { ...weekly, ends_on: '2000-01-01' }, from: tomorrow };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByText( /The end date is before the date changes apply from/ ) ).toBeInTheDocument();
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

		// A started series whose current dates differ on all day is read-only too.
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
		expect( endDate.getByLabelText( 'Pick a date' ) ).toHaveAttribute( 'data-past-invalid', 'true' );

		// The first date and later stay selectable.
		const endInvalid = endDate.getByLabelText( 'Pick a date' ).isInvalidDate;

		expect( endInvalid( new Date( '2099-01-05T12:00:00' ) ) ).toBe( false );
		expect( endInvalid( new Date( '2099-01-06T12:00:00' ) ) ).toBe( false );

		fireEvent.change( endDate.getByLabelText( 'Pick a date' ), { target: { value: '2099-04-01' } } );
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

		const applyFrom = within( screen.getByRole( 'group', { name: 'Changes apply from' } ) );

		expect( screen.getByText( /Changes apply from a later date/ ) ).toBeInTheDocument();
		expect( applyFrom.getByLabelText( 'Pick a date' ) ).toHaveValue( tomorrow );

		// Tomorrow and later stay selectable.
		const fromInvalid = applyFrom.getByLabelText( 'Pick a date' ).isInvalidDate;
		const dayAfter = moment.utc( tomorrow ).add( 1, 'day' ).format( 'YYYY-MM-DD' );

		expect( fromInvalid( new Date( `${ tomorrow }T12:00:00` ) ) ).toBe( false );
		expect( fromInvalid( new Date( `${ dayAfter }T12:00:00` ) ) ).toBe( false );

		fireEvent.change( screen.getByLabelText( 'Time from then on' ), { target: { value: '20:00' } } );
		expect( lastSaved() ).toEqual( { pattern: expect.objectContaining( { times: [ '20:00' ] } ), from: tomorrow } );

		fireEvent.change( screen.getByLabelText( 'Time from then on' ), { target: { value: '' } } );
		expect( lastSaved().pattern.times ).toEqual( [ '19:00' ] );

		fireEvent.change( screen.getByLabelText( 'Length in minutes' ), { target: { value: '60' } } );
		expect( lastSaved().pattern.duration ).toBe( 60 );

		fireEvent.change( screen.getByLabelText( 'Length in minutes' ), { target: { value: '' } } );
		expect( lastSaved().pattern.duration ).toBe( 0 );

		fireEvent.change( screen.getByLabelText( 'Length in minutes' ), { target: { value: '600000' } } );
		expect( lastSaved().pattern.duration ).toBe( 527040 );

		fireEvent.change( applyFrom.getByLabelText( 'Pick a date' ), { target: { value: '2099-06-01' } } );
		expect( lastSaved().from ).toBe( '2099-06-01' );

		fireEvent.change( applyFrom.getByLabelText( 'Pick a date' ), { target: { value: '2000-01-01' } } );
		expect( lastSaved().from ).toBe( tomorrow );
	} );

	it( 'adds, changes and removes a draft\'s other times of day', () => {
		mockEditor( { saved: { pattern: { ...weekly, times: [ '19:00', '21:00' ] }, showable: true } } );
		render( <RepeatSchedule /> );

		const times = within( screen.getByRole( 'group', { name: 'Other times of day' } ) );

		expect( times.getByLabelText( 'Time 2' ) ).toHaveValue( '21:00' );
		expect( times.getByText( 'Each date gets every time, with the same length.' ) ).toBeInTheDocument();
		expect( mockLock ).not.toHaveBeenCalledWith( 'gatherpress-repeat-times' );

		// A new time comes an hour after the latest; the server puts the start time first.
		fireEvent.click( times.getByRole( 'button', { name: 'Add a time' } ) );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { times: [ '19:00', '21:00', '22:00' ] } ),
		} );
		expect( lastSaved().pattern ).not.toHaveProperty( 'duration' );

		fireEvent.change( times.getByLabelText( 'Time 2' ), { target: { value: '20:15' } } );
		expect( lastSaved().pattern.times ).toEqual( [ '19:00', '20:15' ] );

		// With one time left, the event's start gives it, as before.
		fireEvent.click( times.getByRole( 'button', { name: 'Remove time 2' } ) );
		expect( lastSaved().pattern ).not.toHaveProperty( 'times' );
		expect( speak ).toHaveBeenCalledWith( 'Time removed. Save the event to apply it.' );
	} );

	it( 'refuses other times that aren\'t after the start time, and locks saving', () => {
		// The start moved past a later time.
		mockEditor( {
			saved: { pattern: { ...weekly, times: [ '19:00', '21:00' ] }, showable: true },
			start: '2099-01-05 21:30:00',
		} );
		render( <RepeatSchedule /> );

		const error = 'Each time must be later than the first time and different from the others.';

		expect( screen.getByText( error ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Time 2' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( mockLock ).toHaveBeenCalledWith( 'gatherpress-repeat-times' );

		// Spoken politely when the author leaves the field, not while typing.
		expect( speak ).not.toHaveBeenCalled();
		fireEvent.blur( screen.getByLabelText( 'Time 2' ) );
		expect( speak ).toHaveBeenCalledWith( error );
	} );

	it( 'says nothing on leaving a valid time', () => {
		mockEditor( { saved: { pattern: { ...weekly, times: [ '19:00', '21:00' ] }, showable: true } } );
		render( <RepeatSchedule /> );

		fireEvent.blur( screen.getByLabelText( 'Time 2' ) );
		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'moves focus to the new time, and after a removal to the row before or Add a time', () => {
		const saved = { pattern: { ...weekly, times: [ '19:00', '20:00', '21:00' ] }, showable: true };

		mockEditor( { saved } );
		const { rerender } = render( <RepeatSchedule /> );
		const showLastEdit = () => {
			mockEditor( { saved, edited: lastSaved() } );
			rerender( <RepeatSchedule /> );
		};

		fireEvent.click( screen.getByRole( 'button', { name: 'Add a time' } ) );
		showLastEdit();
		expect( screen.getByLabelText( 'Time 4' ) ).toHaveFocus();

		fireEvent.click( screen.getByRole( 'button', { name: 'Remove time 3' } ) );
		showLastEdit();
		expect( screen.getByLabelText( 'Time 2' ) ).toHaveFocus();

		// The first row's removal moves focus to the row that takes its place.
		fireEvent.click( screen.getByRole( 'button', { name: 'Remove time 2' } ) );
		showLastEdit();
		expect( screen.getByLabelText( 'Time 2' ) ).toHaveFocus();

		fireEvent.click( screen.getByRole( 'button', { name: 'Remove time 2' } ) );
		showLastEdit();
		expect( screen.getByRole( 'button', { name: 'Add a time' } ) ).toHaveFocus();
	} );

	it( 'keeps a draft\'s other times when Repeats changes', () => {
		mockEditor( { saved: { pattern: { ...weekly, times: [ '19:00', '20:00', '21:00' ] }, showable: true } } );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Repeats' ), { target: { value: 'DAILY' } } );
		expect( lastSaved().pattern ).toEqual(
			expect.objectContaining( { frequency: 'DAILY', times: [ '19:00', '20:00', '21:00' ] } ),
		);
		expect( lastSaved().pattern ).not.toHaveProperty( 'duration' );
	} );

	it( 'offers no new time once the latest is 23:00, and no other times all day', () => {
		mockEditor( { saved: { pattern: { ...weekly, times: [ '19:00', '23:00' ] }, showable: true } } );
		const { rerender } = render( <RepeatSchedule /> );

		expect( screen.getByRole( 'button', { name: 'Add a time' } ) ).toHaveAttribute( 'aria-disabled', 'true' );

		mockEditor( { saved: { pattern: { ...weekly, times: [] }, showable: true }, isAllDay: true } );
		rerender( <RepeatSchedule /> );

		expect( screen.queryByRole( 'group', { name: 'Other times of day' } ) ).not.toBeInTheDocument();
	} );

	it( 'keeps a started change\'s other times when its first time changes', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, times: [ '19:00', '21:00' ] }, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		fireEvent.change( screen.getByLabelText( 'Time from then on' ), { target: { value: '18:00' } } );
		expect( lastSaved() ).toEqual( {
			pattern: expect.objectContaining( { times: [ '18:00', '21:00' ] } ),
			from: tomorrow,
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Add a time' } ) );
		expect( lastSaved().pattern.times ).toEqual( [ '19:00', '21:00', '22:00' ] );
	} );

	it( 'moves a change date left from before midnight to tomorrow', () => {
		const edited = { pattern: weekly, from: '2000-01-01' };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect(
			within( screen.getByRole( 'group', { name: 'Changes apply from' } ) ).getByLabelText( 'Pick a date' ),
		).toHaveValue( tomorrow );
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

		expect(
			within( screen.getByRole( 'group', { name: 'Changes apply from' } ) ).getByLabelText( 'Pick a date' ),
		).toHaveValue( '2099-06-01' );
		expect( screen.queryByLabelText( 'Time from then on' ) ).not.toBeInTheDocument();
	} );

	it( 'reads an edit without a pattern as not repeating, and blank time and length fields', () => {
		mockEditor( { saved: { pattern: weekly, showable: true }, edited: {} } );
		const { unmount } = render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Repeats' ) ).toHaveValue( '' );
		unmount();

		const edited = { pattern: { ...weekly, times: undefined, duration: undefined } };

		mockEditor( { saved: { pattern: weekly, showable: true }, edited, status: 'publish', json: past } );
		render( <RepeatSchedule /> );

		expect( screen.getByLabelText( 'Time from then on' ) ).toHaveValue( '' );
		expect( screen.getByLabelText( 'Length in minutes' ) ).toHaveValue( null );
	} );

	it( 'says when a series ended', () => {
		mockEditor( {
			saved: { pattern: { ...weekly, ends_on: '2020-03-02' }, ended: true, showable: true },
			status: 'publish',
			json: past,
		} );
		render( <RepeatSchedule /> );

		expect( screen.getByText( /This series ended on/ ) ).toBeInTheDocument();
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
		expect( screen.getByLabelText( 'Repeats' ) ).toHaveFocus();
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

	it( 'doesn\'t save a schedule it can\'t show again when the dates change', () => {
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

	it( 'shows and keeps the series\' own end, as the server reads it, while a change is scheduled', () => {
		const scheduled = { ...weekly, weekdays: [ 'TH' ], starts_on: '2099-02-05', ends_on: null };

		// The server reports the series' end, not the day before the change, so the series never ends.
		mockEditor( {
			saved: { pattern: { ...weekly, ends_on: null }, scheduled, showable: true },
			status: 'publish',
			json: past,
		} );
		const { unmount } = render( <RepeatSchedule /> );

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

		fireEvent.change( screen.getByLabelText( 'Time from then on' ), { target: { value: '20:00' } } );
		rerender( <RepeatSchedule /> );
		fireEvent.change( screen.getByLabelText( 'Length in minutes' ), { target: { value: '60' } } );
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

	it( 'leaves a started series alone when its current dates and first date differ on all day', () => {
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
