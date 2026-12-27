/**
 * External dependencies
 */
import { act, fireEvent, screen } from '@testing-library/react';
import { describe, expect, it, jest, beforeEach } from '@jest/globals';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
jest.mock( '@wordpress/dom-ready', () => jest.fn() );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
let mockIsOpen = true;
let mockChange = null;
let mockTitle = 'Event';
const mockCloseModal = jest.fn();
const mockRemoveNotice = jest.fn();
// Lets a test close and reopen the same modal, as the store would.
const mockOpenListeners = new Set();

/**
 * Open or close the modal, re-rendering it as the store would.
 *
 * @param {boolean} open Whether the modal is open.
 */
async function setOpen( open ) {
	await act( async () => {
		mockIsOpen = open;
		mockOpenListeners.forEach( ( listener ) => listener() );
	} );
}

jest.mock( '@wordpress/data', () => {
	const { useSyncExternalStore } = jest.requireActual( 'react' );
	const stores = {
		'gatherpress/email-modal': {
			isModalOpen: () => mockIsOpen,
			isSaving: () => false,
			getChange: () => mockChange,
		},
		'core/editor': {
			getEditedPostAttribute: () => mockTitle,
			getCurrentPostId: () => 1,
		},
	};

	return {
		select: ( store ) => stores[ store ],
		dispatch: () => ( { removeNotice: mockRemoveNotice } ),
		useSelect: ( callback ) => {
			useSyncExternalStore(
				( listener ) => {
					mockOpenListeners.add( listener );

					return () => mockOpenListeners.delete( listener );
				},
				() => mockIsOpen,
			);

			return callback( ( store ) => stores[ store ] );
		},
		useDispatch: () => ( { closeModal: mockCloseModal } ),
	};
} );
// The real components import rich-text, which registers a data store at load
// time. The modal does not use it, and the data mock above has no stores.
jest.mock( '@wordpress/rich-text', () => ( {} ) );
// The real controls, so focus, group names and the disabled Send button are
// what the browser gets. Only the Modal shell is replaced, with a button
// that closes it the way Escape or the close icon would.
jest.mock( '@wordpress/components', () => ( {
	...jest.requireActual( '@wordpress/components' ),
	Modal: ( { children, onRequestClose } ) => (
		<div>
			<button onClick={ onRequestClose }>Close</button>
			{ children }
		</div>
	),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import domReady from '@wordpress/dom-ready';
import { getFromConfig } from '@src/helpers/editor-settings';
import '@src/modals/email-communication';

// Captured once, when the module above registers its mount callback. It is
// the last module imported, so its call comes after those the real
// components make.
const mountModal = domReady.mock.calls.at( -1 )[ 0 ];

/**
 * Mount the modal into a fresh wrapper element.
 *
 * @since 0.36.1
 */
async function renderModal() {
	document.body.innerHTML =
		'<div id="gatherpress-event-communication-modal"></div>';

	await act( async () => {
		mountModal();
	} );
}

/**
 * Answer the modal's requests: the event's occurrences as it opens, and a send.
 *
 * @param {Array}           dates The occurrences with RSVPs the route returns.
 * @param {Promise<Object>} send  The send's result.
 */
function respond( dates = [], send = Promise.resolve( { success: true } ) ) {
	apiFetch.mockImplementation( ( { path } ) =>
		path.includes( '/email-occurrences' ) ? Promise.resolve( dates ) : send,
	);
}

/**
 * The send requests made, leaving out the occurrences read as the modal opens.
 *
 * @return {Array} The calls.
 */
function sends() {
	return apiFetch.mock.calls.filter( ( [ request ] ) => 'POST' === request.method );
}

/**
 * Coverage for the event communication modal.
 */
describe( 'EventCommunicationModal', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		mockIsOpen = true;
		mockChange = null;
		mockTitle = 'Event';
		respond();
	} );

	it( 'renders nothing and moves no focus while closed', async () => {
		getFromConfig.mockReturnValue( true );
		mockIsOpen = false;

		await renderModal();

		expect( screen.queryByRole( 'textbox' ) ).not.toBeInTheDocument();
		expect( document.body ).toHaveFocus();
	} );

	it( 'offers All Members when the user can email every member', async () => {
		getFromConfig.mockReturnValue( true );

		await renderModal();

		expect( screen.getByLabelText( 'All Members' ) ).toBeInTheDocument();
		expect( getFromConfig ).toHaveBeenCalledWith( 'canEmailAllUsers' );
		expect(
			screen.getByText( /"All Members" includes site users only\./ ),
		).toBeInTheDocument();
	} );

	it( 'hides All Members when the user cannot email every member', async () => {
		getFromConfig.mockReturnValue( false );

		await renderModal();

		expect( screen.queryByLabelText( 'All Members' ) ).not.toBeInTheDocument();
		expect( screen.getByLabelText( 'Attending' ) ).toBeInTheDocument();
		expect( screen.queryByText( /All Members/ ) ).not.toBeInTheDocument();
		expect(
			screen.getByText( /RSVP status options include both site users/ ),
		).toBeInTheDocument();
	} );

	it( 'does nothing on a page without the modal', () => {
		document.body.innerHTML = '';

		expect( () => mountModal() ).not.toThrow();
		expect( document.body ).toBeEmptyDOMElement();
	} );

	it.each( [
		[ 'Picnic', '📅 Picnic' ],
		[ undefined, '📅' ],
	] )( 'suggests a subject from the title %s', async ( title, expected ) => {
		mockTitle = title;

		await renderModal();

		const { placeholder } = screen.getByRole( 'textbox', { name: 'Subject' } );

		expect( placeholder.trim() ).toBe( expected );
	} );

	it( 'focuses Subject, the first field, when it opens', async () => {
		getFromConfig.mockReturnValue( true );

		await renderModal();

		expect( screen.getByRole( 'textbox', { name: 'Subject' } ) ).toHaveFocus();
	} );

	it( 'groups the recipient checkboxes under a Recipients legend', async () => {
		getFromConfig.mockReturnValue( true );

		await renderModal();

		const group = screen.getByRole( 'group', { name: 'Recipients' } );

		expect( group.tagName ).toBe( 'FIELDSET' );
		expect( group ).toHaveAccessibleDescription(
			/Select the recipients for your message/,
		);
		expect(
			[ ...group.querySelectorAll( 'input[type="checkbox"]' ) ].map(
				( input ) => input.labels[ 0 ].textContent,
			),
		).toEqual( [ 'All Members', 'Attending', 'Waiting List', 'Not Attending' ] );
	} );

	it( 'keeps Send focusable and says why when no group is chosen', async () => {
		getFromConfig.mockReturnValue( true );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		await renderModal();

		const send = screen.getByRole( 'button', { name: 'Send Email' } );

		expect( send ).not.toHaveAttribute( 'disabled' );
		expect( send ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( send ).toHaveAccessibleDescription(
			'Choose at least one group of recipients.',
		);
		expect(
			screen.getByText( 'Choose at least one group of recipients.' ),
		).toBeVisible();

		send.focus();
		expect( send ).toHaveFocus();

		fireEvent.click( send );
		expect( confirm ).not.toHaveBeenCalled();

		confirm.mockRestore();
	} );

	it( 'enables Send and drops the hint once a group is chosen', async () => {
		getFromConfig.mockReturnValue( true );
		// Dismiss the confirmation, so nothing is sent.
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( false );

		await renderModal();

		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Attending' ) );
		} );

		const send = screen.getByRole( 'button', { name: 'Send Email' } );

		expect( send ).not.toHaveAttribute( 'aria-disabled' );
		expect( send ).not.toHaveAttribute( 'aria-describedby' );
		expect(
			screen.queryByText( 'Choose at least one group of recipients.' ),
		).not.toBeInTheDocument();

		fireEvent.click( send );
		expect( confirm ).toHaveBeenCalledTimes( 1 );
		expect( sends() ).toEqual( [] );

		confirm.mockRestore();
	} );

	it( 'posts the subject, message and chosen groups once confirmed', async () => {
		getFromConfig.mockReturnValue( true );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		// The request is mocked, so nothing leaves the test.
		await renderModal();

		fireEvent.change( screen.getByRole( 'textbox', { name: 'Subject' } ), {
			target: { value: 'Room change' },
		} );
		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Optional message' } ),
			{ target: { value: 'We moved to room 2.' } },
		);
		fireEvent.click( screen.getByLabelText( 'Attending' ) );

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'POST',
				data: {
					post_id: 1,
					subject: 'Room change',
					message: 'We moved to room 2.',
					send: {
						all: false,
						attending: true,
						waiting_list: false,
						not_attending: false,
					},
				},
			} ),
		);

		confirm.mockRestore();
	} );

	it( 'sends RSVPs of a repeating event to the occurrence chosen', async () => {
		const dates = [
			{ value: '20990105T190000', label: 'January 5, 2099 7:00 pm' },
			{ value: '20990112T190000', label: 'January 12, 2099 7:00 pm' },
		];

		getFromConfig.mockReturnValue( true );
		respond( dates );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		await renderModal();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/gatherpress/v1/event/email-occurrences?post_id=1',
		} );

		const date = screen.getByRole( 'combobox', { name: 'Occurrence' } );

		expect( [ ...date.options ].map( ( option ) => option.textContent ) ).toEqual( [
			'Choose an occurrence',
			'January 5, 2099 7:00 pm',
			'January 12, 2099 7:00 pm',
		] );

		// All Members isn't about RSVPs, so it needs no occurrence.
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'All Members' ) );
		} );

		const send = screen.getByRole( 'button', { name: 'Send Email' } );

		expect( send ).not.toHaveAttribute( 'aria-disabled' );

		// An RSVP group does.
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Attending' ) );
		} );

		expect( send ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( send ).toHaveAccessibleDescription( 'Choose an occurrence for these recipients.' );

		fireEvent.click( send );
		expect( confirm ).not.toHaveBeenCalled();

		await act( async () => {
			fireEvent.change( date, { target: { value: '20990112T190000' } } );
		} );

		expect( send ).not.toHaveAttribute( 'aria-disabled' );

		await act( async () => {
			fireEvent.click( send );
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: expect.objectContaining( { recurrence_id: '20990112T190000' } ),
			} ),
		);
		expect( date ).toHaveValue( '' );

		confirm.mockRestore();
	} );

	it( 'offers no occurrence for an event without occurrences', async () => {
		getFromConfig.mockReturnValue( true );

		await renderModal();

		expect( screen.queryByRole( 'combobox', { name: 'Occurrence' } ) ).not.toBeInTheDocument();

		respond( { not: 'a list' } );
		await renderModal();

		expect( screen.queryByRole( 'combobox', { name: 'Occurrence' } ) ).not.toBeInTheDocument();
	} );

	it( 'says when the occurrences can\'t be loaded, sends no occurrence, and loads them on Try again', async () => {
		getFromConfig.mockReturnValue( true );
		respond( [ { value: '20990105T190000', label: 'January 5, 2099 7:00 pm' } ] );

		await renderModal();
		await act( async () => {
			fireEvent.change( screen.getByRole( 'combobox', { name: 'Occurrence' } ), {
				target: { value: '20990105T190000' },
			} );
		} );

		// Reopened, the occurrences fail to load.
		apiFetch.mockImplementation( () => Promise.reject( new Error( 'offline' ) ) );
		await setOpen( false );
		await setOpen( true );

		expect( screen.getByText( 'The occurrences couldn\'t be loaded.' ) ).toBeVisible();
		expect( screen.queryByRole( 'combobox', { name: 'Occurrence' } ) ).not.toBeInTheDocument();

		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Attending' ) );
		} );

		const send = screen.getByRole( 'button', { name: 'Send Email' } );

		expect( send ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( send ).toHaveAccessibleDescription( 'Load the occurrences to send to these recipients.' );

		// While the retry is loading, RSVPs still can't be sent without an occurrence.
		let loaded;

		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					loaded = resolve;
				} ),
		);
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		} );

		expect( send ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( send ).toHaveAccessibleDescription( 'Loading the occurrences…' );

		await act( async () => {
			loaded( [ { value: '20990105T190000', label: 'January 5, 2099 7:00 pm' } ] );
		} );

		expect( screen.queryByText( 'The occurrences couldn\'t be loaded.' ) ).not.toBeInTheDocument();
		expect( send ).toHaveAccessibleDescription( 'Choose an occurrence for these recipients.' );
		expect( screen.getByRole( 'combobox', { name: 'Occurrence' } ) ).toHaveValue( '' );
	} );

	it( 'ignores the occurrences from an earlier opening', async () => {
		getFromConfig.mockReturnValue( true );

		let first;

		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					first = resolve;
				} ),
		);
		await renderModal();

		respond( [ { value: '20990112T190000', label: 'January 12, 2099 7:00 pm' } ] );
		await setOpen( false );
		await setOpen( true );

		await act( async () => {
			first( [] );
		} );

		expect( screen.getByRole( 'combobox', { name: 'Occurrence' } ) ).toBeInTheDocument();

		// A failure from an earlier opening is ignored too.
		let failFirst;

		apiFetch.mockImplementationOnce(
			() =>
				new Promise( ( resolve, reject ) => {
					failFirst = reject;
				} ),
		);
		await setOpen( false );
		await setOpen( true );
		await setOpen( false );
		await setOpen( true );

		await act( async () => {
			failFirst( new Error( 'offline' ) );
		} );

		expect( screen.getByRole( 'combobox', { name: 'Occurrence' } ) ).toBeInTheDocument();
		expect( screen.queryByText( 'The occurrences couldn\'t be loaded.' ) ).not.toBeInTheDocument();
	} );

	it( 'says why a send failed, and clears it once one succeeds', async () => {
		getFromConfig.mockReturnValue( true );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		respond( [], Promise.reject( { message: 'Choose an occurrence to email its RSVPs.' } ) );
		await renderModal();

		fireEvent.click( screen.getByLabelText( 'Attending' ) );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( screen.getByText( 'Choose an occurrence to email its RSVPs.' ) ).toBeVisible();

		respond( [], Promise.reject( {} ) );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( screen.getByText( 'The email couldn\'t be sent. Try again.' ) ).toBeVisible();

		respond();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( screen.queryByText( 'The email couldn\'t be sent. Try again.' ) ).not.toBeInTheDocument();

		confirm.mockRestore();
	} );

	it( 'keeps a chosen occurrence on reopening while the event offers it, and drops it once not', async () => {
		const january5 = { value: '20990105T190000', label: 'January 5, 2099 7:00 pm' };
		const january12 = { value: '20990112T190000', label: 'January 12, 2099 7:00 pm' };

		getFromConfig.mockReturnValue( true );
		respond( [ january5, january12 ] );

		await renderModal();
		await act( async () => {
			fireEvent.change( screen.getByRole( 'combobox', { name: 'Occurrence' } ), {
				target: { value: '20990105T190000' },
			} );
		} );

		await setOpen( false );
		await setOpen( true );

		expect( screen.getByRole( 'combobox', { name: 'Occurrence' } ) ).toHaveValue( '20990105T190000' );

		respond( [ january12 ] );
		await setOpen( false );
		await setOpen( true );

		expect( screen.getByRole( 'combobox', { name: 'Occurrence' } ) ).toHaveValue( '' );

		// The dropped occurrence isn't what a send would use.
		await act( async () => {
			fireEvent.click( screen.getByLabelText( 'Attending' ) );
		} );

		expect( screen.getByRole( 'button', { name: 'Send Email' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'sends All Members alone without an occurrence, even with one chosen', async () => {
		getFromConfig.mockReturnValue( true );
		respond( [ { value: '20990105T190000', label: 'January 5, 2099 7:00 pm' } ] );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		await renderModal();
		await act( async () => {
			fireEvent.change( screen.getByRole( 'combobox', { name: 'Occurrence' } ), {
				target: { value: '20990105T190000' },
			} );
			fireEvent.click( screen.getByLabelText( 'All Members' ) );
		} );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( sends()[ 0 ][ 0 ].data.recurrence_id ).toBeUndefined();

		confirm.mockRestore();
	} );

	it( 'says a send the server didn\'t queue failed', async () => {
		getFromConfig.mockReturnValue( true );
		respond( [], Promise.resolve( { success: false } ) );
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		await renderModal();
		fireEvent.click( screen.getByLabelText( 'Attending' ) );
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( screen.getByText( 'The email couldn\'t be sent. Try again.' ) ).toBeVisible();

		confirm.mockRestore();
	} );
	it( 'keeps an ordinary message in the fields when it closes', async () => {
		getFromConfig.mockReturnValue( true );

		await renderModal();

		fireEvent.change( screen.getByRole( 'textbox', { name: 'Subject' } ), {
			target: { value: 'Draft' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );

		expect( mockCloseModal ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'textbox', { name: 'Subject' } ) ).toHaveValue(
			'Draft',
		);
	} );
} );

/**
 * Coverage for the modal opened for a change the last save detected.
 */
describe( 'EventCommunicationModal for a change', () => {
	const change = {
		keys: [ 'datetime_start' ],
		headline: 'The start date or time changed.',
		subject: 'Book Club: The start date or time changed.',
		message: 'Start: was 6:00 pm, now 7:00 pm.',
		attendees: 12,
		offer_not_attending: true,
		show_notice: true,
		token: 'abc123',
	};

	beforeEach( () => {
		jest.clearAllMocks();
		getFromConfig.mockReturnValue( true );
		mockIsOpen = true;
		mockChange = change;
	} );

	it( 'fills in the message and names who gets it', async () => {
		await renderModal();

		expect( screen.getByRole( 'textbox', { name: 'Subject' } ) ).toHaveValue(
			change.subject,
		);
		expect( screen.getByRole( 'textbox', { name: 'Message' } ) ).toHaveValue(
			change.message,
		);

		const group = screen.getByRole( 'group', { name: 'Recipients' } );

		expect( group ).toHaveAccessibleDescription(
			'This message goes to 12 people who are attending or on the waiting list, even if they turned off event updates.',
		);
		expect( screen.queryByLabelText( 'All Members' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'Attending' ) ).not.toBeInTheDocument();
		expect(
			screen.getByLabelText(
				'Also tell people who are not attending, if they get event updates',
			),
		).not.toBeChecked();
		expect(
			screen.getByRole( 'button', { name: 'Send Email' } ),
		).not.toHaveAttribute( 'aria-disabled' );
	} );

	it( 'uses the singular for one attendee', async () => {
		mockChange = { ...change, attendees: 1 };

		await renderModal();

		expect(
			screen.getByRole( 'group', { name: 'Recipients' } ),
		).toHaveAccessibleDescription(
			'This message goes to 1 person who is attending or on the waiting list, even if they turned off event updates.',
		);
	} );

	it( 'does not offer not attending for a change that is not about the occurrence', async () => {
		mockChange = { ...change, keys: [ 'venue' ], offer_not_attending: false };

		await renderModal();

		expect(
			screen.queryByLabelText(
				'Also tell people who are not attending, if they get event updates',
			),
		).not.toBeInTheDocument();
	} );

	it( 'sends it as a change and removes the notice', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		apiFetch.mockResolvedValue( { success: true } );

		await renderModal();

		fireEvent.click(
			screen.getByLabelText(
				'Also tell people who are not attending, if they get event updates',
			),
		);

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				data: {
					post_id: 1,
					subject: change.subject,
					message: change.message,
					send: {
						all: false,
						attending: true,
						waiting_list: true,
						not_attending: true,
					},
					change: true,
					change_token: 'abc123',
				},
			} ),
		);
		expect( mockRemoveNotice ).toHaveBeenCalledWith(
			'gatherpress_event_communication',
		);
		expect( mockCloseModal ).toHaveBeenCalledTimes( 1 );

		confirm.mockRestore();
	} );

	it( 'sends a change to one occurrence for its event and date', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );

		mockChange = { ...change, keys: [ 'status' ], post_id: 4, recurrence_id: '20990112T190000' };
		apiFetch.mockResolvedValue( { success: true } );

		await renderModal();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( apiFetch.mock.calls.at( -1 )[ 0 ].data ).toMatchObject( {
			post_id: 4,
			recurrence_id: '20990112T190000',
			change: true,
		} );

		confirm.mockRestore();
	} );

	it( 'disables Send while the message is sending, and enables it after', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		let finish;
		apiFetch.mockReturnValue(
			new Promise( ( resolve ) => {
				finish = resolve;
			} ),
		);

		await renderModal();

		const button = screen.getByRole( 'button', { name: 'Send Email' } );

		await act( async () => {
			fireEvent.click( button );
		} );

		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );

		await act( async () => {
			finish( { success: false } );
		} );

		expect( button ).not.toHaveAttribute( 'aria-disabled' );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		confirm.mockRestore();
	} );

	it( 'keeps the modal open when the server reports no success', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		apiFetch.mockResolvedValue( { success: false } );

		await renderModal();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect( mockCloseModal ).not.toHaveBeenCalled();
		expect( mockRemoveNotice ).not.toHaveBeenCalled();
		expect(
			screen.getByText( 'The email couldn\'t be sent. Try again.' ),
		).toBeInTheDocument();

		confirm.mockRestore();
	} );

	it( 'shows the error the server returns', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		apiFetch.mockRejectedValue( {
			message:
				'There is no change to tell attendees about. Save a change to the event first.',
		} );

		await renderModal();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect(
			screen.getByText(
				'There is no change to tell attendees about. Save a change to the event first.',
			),
		).toBeInTheDocument();
		expect( mockCloseModal ).not.toHaveBeenCalled();

		confirm.mockRestore();
	} );

	it( 'shows a general error when the server gives no message', async () => {
		const confirm = jest.spyOn( window, 'confirm' ).mockReturnValue( true );
		apiFetch.mockRejectedValue( {} );

		await renderModal();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Send Email' } ) );
		} );

		expect(
			screen.getByText( 'The email couldn\'t be sent. Try again.' ),
		).toBeInTheDocument();

		confirm.mockRestore();
	} );

	it( 'clears the filled-in message when it closes', async () => {
		await renderModal();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Close' } ) );
		} );

		expect( mockCloseModal ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'textbox', { name: 'Subject' } ) ).toHaveValue(
			'',
		);
	} );
} );
