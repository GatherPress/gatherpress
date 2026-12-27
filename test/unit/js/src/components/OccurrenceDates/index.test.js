/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import OccurrenceDates from '@src/components/OccurrenceDates';

jest.mock( '@wordpress/data', () => ( { useDispatch: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@src/helpers/editor', () => ( { getStartOfWeek: () => 1, is12HourTime: () => true } ) );
jest.mock( '@src/helpers/datetime', () => ( {
	createMomentWithTimezone: ( date ) => jest.requireActual( 'moment' ).utc( date ),
	dateTimeDatabaseFormat: 'YYYY-MM-DD HH:mm:ss',
	dateLabelFormat: () => 'MMMM D, YYYY',
	dateTimeLabelFormat: () => 'MMMM D, YYYY h:mm a',
	toDayEnd: ( date ) => `${ date.slice( 0, 10 ) } 23:59:59`,
	toDayStart: ( date ) => `${ date.slice( 0, 10 ) } 00:00:00`,
} ) );
jest.mock( '@src/helpers/event', () => ( {
	getOccurrenceSeries: ( select ) => select( 'core/editor' ).getCurrentPostAttribute( 'gatherpress_series' ),
} ) );
jest.mock( '@wordpress/components', () => {
	const { forwardRef } = jest.requireActual( 'react' );
	// Pickers that pick January 14 at 6:00 pm.
	const picker = ( name ) => ( { currentDate, onChange, is12Hour, startOfWeek } ) => (
		<button
			type="button"
			data-current={ currentDate }
			data-hours={ is12Hour ? 12 : undefined }
			data-week={ startOfWeek }
			onClick={ () => onChange( '2099-01-14T18:00:00' ) }
		>
			{ name }
		</button>
	);

	return {
		Button: forwardRef( ( { children, variant: _variant, accessibleWhenDisabled: _accessible, ...props }, ref ) => (
			<button type="button" ref={ ref } { ...props }>
				{ children }
			</button>
		) ),
		DatePicker: picker( 'Date picker' ),
		DateTimePicker: picker( 'Date and time picker' ),
		Dropdown: ( { renderToggle, renderContent } ) => (
			<div>
				{ renderToggle( { isOpen: true, onToggle: () => {} } ) }
				{ renderContent() }
			</div>
		),
		Flex: ( { children } ) => <div>{ children }</div>,
		FlexItem: ( { children } ) => <div>{ children }</div>,
		PanelRow: ( { children } ) => <div>{ children }</div>,
		__experimentalVStack: ( { children } ) => <div>{ children }</div>,
	};
} );

const SCHEDULED = {
	start: '2099-01-12 19:00:00',
	end: '2099-01-12 20:00:00',
	date: 'January 12, 2099 7:00 pm',
	seconds: 3600,
};
const MOVED = { start: '2099-01-13 19:00:00', end: '2099-01-13 20:00:00' };
const NONE = { start: '', end: '' };
const NOTE = /people attending or on the waiting list get an email/;

describe( 'OccurrenceDates', () => {
	const editPost = jest.fn();
	const unlockPostSaving = jest.fn();

	/**
	 * Have the editor hold an occurrence.
	 *
	 * @param {Object}      options        Options.
	 * @param {Object|null} options.series Its event, as `gatherpress_series`.
	 * @param {Object|null} options.own    Its dates, as edited.
	 * @param {Object|null} options.saved  Its dates, as saved.
	 *
	 * @return {void}
	 */
	const editing = ( { series, own = NONE, saved = NONE } = {} ) => {
		const attributes = {
			gatherpress_dates: saved,
			gatherpress_series:
				undefined === series
					? { scheduled: SCHEDULED, occurrence: { is_all_day: false }, notifies: true }
					: series,
		};

		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getCurrentPostAttribute: ( name ) => attributes[ name ],
				getEditedPostAttribute: () => own,
			} ) ),
		);
	};

	beforeEach( () => {
		editPost.mockReset();
		unlockPostSaving.mockReset();
		useDispatch.mockReturnValue( { editPost, unlockPostSaving } );
		editing();
	} );

	it.each( [ [ null ], [ {} ] ] )( 'shows nothing without an occurrence on the schedule: %p', ( series ) => {
		editing( { series } );

		expect( render( <OccurrenceDates /> ).container ).toBeEmptyDOMElement();
	} );

	it( 'shows the scheduled dates of an occurrence that has not moved', () => {
		render( <OccurrenceDates /> );

		expect(
			screen.getByRole( 'button', { name: 'Date & time start January 12, 2099 7:00 pm' } ),
		).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Date & time end January 12, 2099 8:00 pm' } ) ).toBeInTheDocument();
		expect( screen.queryByText( /^Scheduled for/ ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Use the scheduled date' } ) ).not.toBeInTheDocument();
		expect( screen.queryByText( NOTE ) ).not.toBeInTheDocument();
	} );

	it( 'moves the occurrence, keeping its length, with a new start', () => {
		render( <OccurrenceDates /> );

		const [ picker ] = screen.getAllByRole( 'button', { name: 'Date and time picker' } );

		expect( picker ).toHaveAttribute( 'data-current', SCHEDULED.start );
		expect( picker ).toHaveAttribute( 'data-hours', '12' );
		expect( picker ).toHaveAttribute( 'data-week', '1' );

		fireEvent.click( picker );

		expect( editPost ).toHaveBeenCalledWith( {
			gatherpress_dates: { start: '2099-01-14 18:00:00', end: '2099-01-14 19:00:00' },
		} );
		expect( unlockPostSaving ).toHaveBeenCalled();
	} );

	it( 'changes only the end with a later end', () => {
		render( <OccurrenceDates /> );
		fireEvent.click( screen.getAllByRole( 'button', { name: 'Date and time picker' } )[ 1 ] );

		expect( editPost ).toHaveBeenCalledWith( {
			gatherpress_dates: { start: SCHEDULED.start, end: '2099-01-14 18:00:00' },
		} );
	} );

	it( 'has no times for an all-day occurrence', () => {
		const scheduled = { start: '2099-01-12 00:00:00', end: '2099-01-12 23:59:59', date: 'January 12, 2099' };

		editing( { series: { scheduled, occurrence: { is_all_day: true } } } );
		render( <OccurrenceDates /> );

		expect( screen.getByRole( 'button', { name: 'Date start January 12, 2099' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Date end January 12, 2099' } ) ).toBeInTheDocument();

		fireEvent.click( screen.getAllByRole( 'button', { name: 'Date picker' } )[ 0 ] );

		expect( editPost ).toHaveBeenCalledWith( {
			gatherpress_dates: { start: '2099-01-14 00:00:00', end: '2099-01-14 23:59:59' },
		} );
	} );

	it( 'says when a moved occurrence was scheduled, and puts it back', () => {
		editing( { own: MOVED, saved: MOVED } );
		render( <OccurrenceDates /> );

		expect(
			screen.getByRole( 'button', { name: 'Date & time start January 13, 2099 7:00 pm' } ),
		).toBeInTheDocument();
		expect( screen.getByText( 'Scheduled for January 12, 2099 7:00 pm.' ) ).toBeInTheDocument();
		expect( screen.queryByText( NOTE ) ).not.toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Use the scheduled date' } ) );

		expect( editPost ).toHaveBeenCalledWith( { gatherpress_dates: NONE } );
	} );

	it( 'keeps no dates of its own when the scheduled ones are picked', () => {
		const scheduled = { start: '2099-01-14 18:00:00', end: '2099-01-14 19:00:00', date: 'January 14, 2099 6:00 pm' };

		editing( { series: { scheduled }, own: MOVED } );
		render( <OccurrenceDates /> );
		fireEvent.click( screen.getAllByRole( 'button', { name: 'Date and time picker' } )[ 0 ] );

		expect( editPost ).toHaveBeenCalledWith( { gatherpress_dates: NONE } );
	} );

	it( 'reads missing dates as the scheduled ones', () => {
		editing( { own: null, saved: null } );
		render( <OccurrenceDates /> );

		expect(
			screen.getByRole( 'button', { name: 'Date & time start January 12, 2099 7:00 pm' } ),
		).toBeInTheDocument();
		expect( screen.queryByText( NOTE ) ).not.toBeInTheDocument();
	} );

	it( 'says attendees get an email about a new start, when they do', () => {
		editing( { own: MOVED } );

		const { unmount } = render( <OccurrenceDates /> );

		expect( screen.getByText( NOTE ) ).toBeInTheDocument();
		unmount();

		editing( { own: MOVED, series: { scheduled: SCHEDULED, notifies: false } } );
		render( <OccurrenceDates /> );

		expect( screen.queryByText( NOTE ) ).not.toBeInTheDocument();
	} );
} );
