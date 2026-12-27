/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import EventStatus from '@src/components/EventStatus';

jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn(),
} ) );

// The date's event, as the helper reads it; the helper has its own tests.
jest.mock( '@src/helpers/event', () => ( {
	getOccurrenceSeries: ( selectFn ) => selectFn( 'core/editor' ).getCurrentPostAttribute?.( 'gatherpress_series' ) ?? null,
} ) );

jest.mock( '@wordpress/components', () => ( {
	SelectControl: ( { label, value, onChange, options, help, disabled } ) => (
		<div>
			<label htmlFor="mock-event-status-select">{ label }</label>
			<select
				id="mock-event-status-select"
				value={ value }
				disabled={ disabled }
				onChange={ ( e ) => onChange( e.target.value ) }
			>
				{ ( options || [] ).map( ( option ) => (
					<option key={ option.value } value={ option.value }>
						{ option.label }
					</option>
				) ) }
			</select>
			<p>{ help }</p>
		</div>
	),
} ) );

// The vocabulary PHP publishes through the editor settings, which the status
// helper reads. Stated here so these tests exercise the real lookup.
const mockStatuses = {
	scheduled: {
		label: 'Scheduled',
		description: 'Event is planned and confirmed to take place.',
	},
	canceled: { label: 'Canceled', description: 'Event will not take place.' },
	postponed: { label: 'Postponed', description: 'Event is delayed.' },
	rescheduled: {
		label: 'Rescheduled',
		description: 'Event date and time have been changed.',
	},
	'moved-online': {
		label: 'Moved online',
		description: 'Event venue has changed to an online meeting.',
	},
};

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) =>
		'eventStatuses' === key ? mockStatuses : undefined,
} ) );

describe( 'EventStatus component', () => {
	const mockEditPost = jest.fn();
	const mockUnlockPostSaving = jest.fn();

	beforeEach( () => {
		jest.clearAllMocks();
		useDispatch.mockReturnValue( {
			editPost: mockEditPost,
			unlockPostSaving: mockUnlockPostSaving,
		} );
	} );

	it( 'renders with default scheduled status', () => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEditedPostAttribute: () => undefined,
			} ) ),
		);

		render( <EventStatus /> );

		const select = screen.getByLabelText( 'Event status' );
		expect( select ).toBeInTheDocument();
		expect( select.value ).toBe( 'scheduled' );
	} );

	it( 'renders with stored canceled status', () => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEditedPostAttribute: () => 'canceled',
			} ) ),
		);

		render( <EventStatus /> );

		const select = screen.getByLabelText( 'Event status' );
		expect( select.value ).toBe( 'canceled' );
	} );

	it( 'dispatches editPost and unlockPostSaving on status change', () => {
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEditedPostAttribute: () => 'scheduled',
			} ) ),
		);

		render( <EventStatus /> );

		const select = screen.getByLabelText( 'Event status' );
		fireEvent.change( select, { target: { value: 'postponed' } } );

		expect( mockEditPost ).toHaveBeenCalledWith( {
			gatherpress_status: 'postponed',
		} );
		expect( mockUnlockPostSaving ).toHaveBeenCalledTimes( 1 );
	} );

	/**
	 * Have the editor hold one occurrence of an event.
	 *
	 * @since TBD
	 *
	 * @param {string} status      The occurrence's status.
	 * @param {string} eventStatus The event's status.
	 *
	 * @return {void}
	 */
	const editingOccurrence = ( status, eventStatus ) =>
		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getEditedPostAttribute: () => status,
				getCurrentPostAttribute: () => ( { id: 4, status: eventStatus } ),
			} ) ),
		);

	it( 'sets the status of one occurrence', () => {
		editingOccurrence( 'canceled', 'scheduled' );
		render( <EventStatus /> );

		const select = screen.getByLabelText( 'Occurrence status' );

		expect( select.value ).toBe( 'canceled' );
		expect( select ).toBeEnabled();
		expect( screen.getByRole( 'option', { name: 'Same as the event (Scheduled)' } ).value ).toBe( '' );
		expect( screen.getByText( 'Event will not take place.' ) ).toBeInTheDocument();
	} );

	it( 'follows the event until the occurrence has a status of its own', () => {
		editingOccurrence( '', 'postponed' );
		render( <EventStatus /> );

		expect( screen.getByLabelText( 'Occurrence status' ).value ).toBe( '' );
		expect( screen.getByRole( 'option', { name: 'Same as the event (Postponed)' } ) ).toBeInTheDocument();
		expect( screen.getByText( 'Event is delayed.' ) ).toBeInTheDocument();
	} );

	it( 'keeps an occurrence of a canceled event scheduled', () => {
		editingOccurrence( 'scheduled', 'canceled' );
		render( <EventStatus /> );

		const select = screen.getByLabelText( 'Occurrence status' );

		expect( select ).toBeEnabled();
		expect( select.value ).toBe( 'scheduled' );
		expect( screen.getByText( 'Event is planned and confirmed to take place.' ) ).toBeInTheDocument();
	} );

	it( "names an event's status by its slug when the site no longer has it", () => {
		editingOccurrence( '', 'retired' );
		render( <EventStatus /> );

		expect( screen.getByRole( 'option', { name: 'Same as the event (retired)' } ) ).toBeInTheDocument();
	} );
} );
