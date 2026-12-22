/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen, within } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import { getSettings, setSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import DateField from '@src/components/RepeatSchedule/DateField';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

jest.mock( '@wordpress/components', () => {
	const BaseControl = ( { label, children } ) => (
		<div role="group" aria-label={ label }>
			{ children }
		</div>
	);

	BaseControl.VisualLabel = ( { as: Tag = 'span', children } ) => <Tag>{ children }</Tag>;

	return {
		BaseControl,
		Button: ( { children, onClick, 'aria-label': label, 'aria-describedby': describedBy } ) => (
			<button type="button" aria-label={ label } aria-describedby={ describedBy } onClick={ onClick }>
				{ children }
			</button>
		),
		DatePicker: ( { currentDate, isInvalidDate, onChange } ) => (
			<input
				type="date"
				aria-label="Pick a date"
				// The predicate itself, so a test can ask about any date.
				ref={ ( el ) => el && Object.assign( el, { isInvalidDate } ) }
				value={ currentDate }
				onChange={ ( e ) => onChange( `${ e.target.value }T00:00:00` ) }
			/>
		),
		// Open from the start, as the fields and the calendar are what's under test.
		Dropdown: ( { renderToggle, renderContent } ) => (
			<div>
				{ renderToggle( { isOpen: true, onToggle: () => {} } ) }
				{ renderContent() }
			</div>
		),
		SelectControl: ( { label, value, options, onChange } ) => (
			<select aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
		),
		// A change here is a number entered, as the real control reports one on Enter or on leaving the field.
		__experimentalNumberControl: ( { label, value, onChange } ) => (
			<input aria-label={ label } type="number" value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
		),
		__experimentalHStack: ( { children } ) => <div data-testid="date-inputs">{ children }</div>,
		__experimentalVStack: ( { children } ) => <div>{ children }</div>,
		__experimentalText: ( { children, id } ) => <p id={ id }>{ children }</p>,
	};
} );

/**
 * Renders the field with an end date of March 15, 2099, no earlier than March 10.
 *
 * @since TBD
 *
 * @param {Object} props Props to override.
 *
 * @return {Object} The render result, and the change handler.
 */
const renderField = ( props = {} ) => {
	const onChange = jest.fn();
	const view = render(
		<DateField label="End date" value="2099-03-15" min="2099-03-10" onChange={ onChange } { ...props } />,
	);

	return { ...view, onChange };
};

/**
 * Enters a value into one of the date's fields.
 *
 * @since TBD
 *
 * @param {string} label The field's label.
 * @param {string} value The value.
 *
 * @return {void}
 */
const enter = ( label, value ) => fireEvent.change( screen.getByLabelText( label ), { target: { value } } );

describe( 'DateField', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'shows the date on its button, and in day, month and year fields', () => {
		renderField( { describedBy: 'an-error' } );

		const button = screen.getByRole( 'button' );

		expect( button ).toHaveTextContent( 'March 15, 2099' );
		expect( button ).toHaveAccessibleName( 'End date: March 15, 2099' );
		expect( button ).toHaveAttribute( 'aria-describedby', 'an-error' );

		const fields = within( screen.getByRole( 'group', { name: 'Date' } ) );

		expect( fields.getByLabelText( 'Day' ) ).toHaveValue( 15 );
		expect( fields.getByLabelText( 'Month' ) ).toHaveValue( '3' );
		expect( fields.getByLabelText( 'Month' ) ).toHaveDisplayValue( 'March' );
		expect( fields.getByLabelText( 'Year' ) ).toHaveValue( 2099 );
		expect( fields.getAllByRole( 'option' ) ).toHaveLength( 12 );
		expect( screen.getByRole( 'group', { name: 'Date' } ) ).not.toHaveAttribute( 'aria-describedby' );
	} );

	it( 'orders the fields as the site\'s date format does', () => {
		const settings = getSettings();
		const labels = () =>
			Array.from( screen.getByTestId( 'date-inputs' ).querySelectorAll( 'input, select' ) ).map( ( field ) =>
				field.getAttribute( 'aria-label' ),
			);

		const { unmount } = renderField();

		expect( labels() ).toEqual( [ 'Month', 'Day', 'Year' ] );
		unmount();

		setSettings( { ...settings, formats: { ...settings.formats, date: 'Y-m-d' } } );
		renderField();

		expect( labels() ).toEqual( [ 'Year', 'Month', 'Day' ] );
		setSettings( settings );
	} );

	it( 'applies a typed year, month or day', () => {
		const { onChange } = renderField();

		enter( 'Year', '2102' );
		expect( onChange ).toHaveBeenLastCalledWith( '2102-03-15' );

		enter( 'Month', '11' );
		expect( onChange ).toHaveBeenLastCalledWith( '2102-11-15' );

		enter( 'Day', '7' );
		expect( onChange ).toHaveBeenLastCalledWith( '2102-11-07' );
		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'takes a day past the month\'s end as its last day', () => {
		const { onChange } = renderField( { value: '2099-03-31' } );

		enter( 'Month', '2' );

		// February 28 is before the earliest date, so it isn't applied, and the day shown is the 28th.
		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.getByLabelText( 'Day' ) ).toHaveValue( 28 );

		enter( 'Month', '4' );
		expect( onChange ).toHaveBeenLastCalledWith( '2099-04-28' );
	} );

	it( 'leaves the date alone when a field is emptied, or holds the date it already has', () => {
		const { onChange } = renderField();

		enter( 'Year', '' );
		enter( 'Day', '0' );
		enter( 'Day', '15' );

		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.getByLabelText( 'Year' ) ).toHaveValue( 2099 );
		expect( screen.getByLabelText( 'Day' ) ).toHaveValue( 15 );
		expect( screen.queryByText( /Enter a date on or after/ ) ).not.toBeInTheDocument();
	} );

	it( 'refuses a typed date before the earliest one, and keeps it to be corrected', () => {
		const { onChange } = renderField();

		enter( 'Day', '5' );

		const error = screen.getByText( 'Enter a date on or after March 10, 2099.' );

		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.getByLabelText( 'Day' ) ).toHaveValue( 5 );
		expect( screen.getByRole( 'group', { name: 'Date' } ) ).toHaveAttribute( 'aria-describedby', error.id );
		expect( speak ).toHaveBeenCalledWith( error.textContent, 'assertive' );

		// The day typed stays, so a later month makes the date meant.
		enter( 'Month', '4' );

		expect( onChange ).toHaveBeenLastCalledWith( '2099-04-05' );
		expect( screen.queryByText( /Enter a date on or after/ ) ).not.toBeInTheDocument();
	} );

	it( 'clears a refused date when the date it has is typed again', () => {
		const { onChange } = renderField();

		enter( 'Day', '5' );
		expect( screen.getByText( /Enter a date on or after/ ) ).toBeInTheDocument();

		enter( 'Day', '15' );

		expect( onChange ).not.toHaveBeenCalled();
		expect( screen.queryByText( /Enter a date on or after/ ) ).not.toBeInTheDocument();
	} );

	it( 'accepts the earliest date itself', () => {
		const { onChange } = renderField();

		enter( 'Day', '10' );

		expect( onChange ).toHaveBeenLastCalledWith( '2099-03-10' );
	} );

	it( 'shows a date picked from the calendar in the fields, over a refused one', () => {
		const { onChange, rerender } = renderField();
		const picker = screen.getByLabelText( 'Pick a date' );

		expect( picker ).toHaveValue( '2099-03-15' );
		expect( picker.isInvalidDate( new Date( '2099-03-09T12:00:00' ) ) ).toBe( true );
		expect( picker.isInvalidDate( new Date( '2099-03-10T12:00:00' ) ) ).toBe( false );

		enter( 'Day', '5' );
		expect( screen.getByText( /Enter a date on or after/ ) ).toBeInTheDocument();

		fireEvent.change( picker, { target: { value: '2099-06-20' } } );
		expect( onChange ).toHaveBeenLastCalledWith( '2099-06-20' );

		rerender( <DateField label="End date" value="2099-06-20" min="2099-03-10" onChange={ onChange } /> );

		expect( screen.getByLabelText( 'Day' ) ).toHaveValue( 20 );
		expect( screen.getByLabelText( 'Month' ) ).toHaveValue( '6' );
		expect( screen.queryByText( /Enter a date on or after/ ) ).not.toBeInTheDocument();
	} );
} );
