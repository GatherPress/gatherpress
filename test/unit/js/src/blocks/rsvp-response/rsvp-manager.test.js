/**
 * External dependencies
 */
import {
	afterEach,
	beforeEach,
	describe,
	expect,
	it,
	jest,
} from '@jest/globals';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Mocks — declared before the component import so jest hoists them.
 */
const mockApiFetch = jest.fn();
const mockCreateErrorNotice = jest.fn();

let mockPostId;
let mockUserList;
let mockCanAddMembers;
let mockCanModerateRsvps;

jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( args ) => mockApiFetch( args ),
} ) );

jest.mock( '@wordpress/data', () => ( {
	// The event helpers read stores when they load.
	select: () => ( {} ),
	useDispatch: ( store ) => {
		if ( 'core/notices' === store ) {
			return { createErrorNotice: mockCreateErrorNotice };
		}
		return {};
	},
	// The component calls useSelect twice: first for the post ID, then for
	// the user list. Hand each call the value it expects by inspecting what
	// the callback reads.
	useSelect: ( callback ) => {
		const result = callback( () => ( {
			getCurrentPostId: () => mockPostId,
			getEntityRecords: () => mockUserList,
		} ) );
		return result?.userList !== undefined ? result : mockPostId;
	},
} ) );

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: ( key ) =>
		'canModerateRsvps' === key ? mockCanModerateRsvps : mockCanAddMembers,
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

// Lightweight stand-ins so we don't pull in the full @wordpress/components
// runtime. FormTokenField exposes buttons that drive its onChange the way a
// user adding/removing a token would.
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, onClick } ) => (
		<button type="button" onClick={ onClick }>
			{ children }
		</button>
	),
	Flex: ( { children } ) => <div>{ children }</div>,
	Modal: ( { title, children, onRequestClose } ) => (
		<div role="dialog" aria-label={ title }>
			<button type="button" onClick={ onRequestClose }>
				close
			</button>
			{ children }
		</div>
	),
	SelectControl: ( { onChange } ) => (
		<button
			type="button"
			data-testid="select-control"
			onClick={ () => onChange( 'waiting_list' ) }
		>
			status
		</button>
	),
	FormTokenField: ( { value, onChange, suggestions, help } ) => (
		<div data-testid="token-field">
			{ help && <p data-testid="token-help">{ help }</p> }
			<span data-testid="suggestion-count">{ suggestions.length }</span>
			<span data-testid="token-count">{ value?.length ?? 0 }</span>
			<button
				type="button"
				data-testid="add-token"
				onClick={ () => onChange( [ 'alice' ] ) }
			>
				add
			</button>
			<button
				type="button"
				data-testid="remove-token"
				onClick={ () => onChange( [] ) }
			>
				remove
			</button>
			<button
				type="button"
				data-testid="keep-first-token"
				onClick={ () => onChange( value.slice( 0, 1 ) ) }
			>
				keep first
			</button>
		</div>
	),
} ) );

/**
 * Internal dependencies
 */
import RsvpManager from '@src/blocks/rsvp-response/rsvp-manager';

/**
 * Builds a populated responses payload with one attending member.
 *
 * @param {Object[]} attending Records for the attending bucket.
 * @return {Object} A responses object shaped like the REST payload.
 */
function responsesWith( attending = [] ) {
	return {
		attending: { records: attending },
		waiting_list: { records: [] },
		not_attending: { records: [] },
	};
}

const ATTENDEE = { userId: 5, name: 'Alice' };

describe( 'RsvpManager', () => {
	const defaultProps = {
		defaultStatus: 'attending',
		setDefaultStatus: jest.fn(),
	};

	beforeEach( () => {
		mockApiFetch.mockReset();
		mockCreateErrorNotice.mockReset();
		mockPostId = 123;
		mockUserList = [ { id: 5, username: 'alice' } ];
		mockCanAddMembers = true;
		mockCanModerateRsvps = false;
	} );

	afterEach( () => {
		jest.clearAllMocks();
	} );

	it( 'fetches nothing and renders nothing without a post ID', () => {
		mockPostId = 0;

		const { container } = render( <RsvpManager { ...defaultProps } /> );

		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'renders nothing when the responses fetch is not a success', async () => {
		mockApiFetch.mockResolvedValue( { success: false } );

		const { container } = render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () => expect( mockApiFetch ).toHaveBeenCalled() );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'passes a new RSVP status to setDefaultStatus', async () => {
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		fireEvent.click( await screen.findByTestId( 'select-control' ) );

		expect( defaultProps.setDefaultStatus ).toHaveBeenCalledWith(
			'waiting_list',
		);
	} );

	it( 'removes only the members whose tokens were removed', async () => {
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [ ATTENDEE, { userId: 6, name: 'Bob' } ] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '2' ),
		);

		fireEvent.click( screen.getByTestId( 'keep-first-token' ) );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
		expect( mockApiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				data: { post_id: 123, status: 'no_status', user_id: 6 },
			} ),
		);
	} );

	it( 'hands the responses after a change to the block', async () => {
		const onResponsesChange = jest.fn();
		const updated = responsesWith( [] );

		mockApiFetch
			.mockResolvedValueOnce( {
				success: true,
				data: responsesWith( [ ATTENDEE ] ),
			} )
			.mockResolvedValueOnce( { success: true, responses: updated } );

		render(
			<RsvpManager
				{ ...defaultProps }
				onResponsesChange={ onResponsesChange }
			/>,
		);

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' ),
		);

		fireEvent.click( screen.getByTestId( 'remove-token' ) );

		await waitFor( () =>
			expect( onResponsesChange ).toHaveBeenCalledWith( updated ),
		);
	} );

	it( 'reads and changes the occurrence the block shows', async () => {
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [ ATTENDEE ] ),
		} );

		render(
			<RsvpManager { ...defaultProps } recurrenceId="20990105T190000" />,
		);

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' ),
		);

		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: '/gatherpress/v1/event/rsvp-responses?post_id=123&recurrence_id=20990105T190000',
		} );

		fireEvent.click( screen.getByTestId( 'remove-token' ) );

		expect( mockApiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				data: {
					post_id: 123,
					status: 'no_status',
					user_id: 5,
					recurrence_id: '20990105T190000',
				},
			} ),
		);
	} );

	it( 'surfaces an error notice when the responses fetch rejects', async () => {
		mockApiFetch.mockRejectedValueOnce( new Error( 'network down' ) );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'network down',
				{ type: 'snackbar' },
			),
		);
	} );

	it( 'falls back to a default message when the responses rejection has no message', async () => {
		mockApiFetch.mockRejectedValueOnce( {} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Could not load RSVP responses. Please try again.',
				{ type: 'snackbar' },
			),
		);
	} );

	it( 'surfaces an error notice when updating an RSVP rejects', async () => {
		// First call resolves the responses; the /rsvp update rejects.
		mockApiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( 'rsvp-responses' ) ) {
				return Promise.resolve( {
					success: true,
					data: responsesWith( [] ),
				} );
			}
			return Promise.reject( new Error( 'save failed' ) );
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-field' ) ).toBeInTheDocument(),
		);

		fireEvent.click( screen.getByTestId( 'add-token' ) );

		await waitFor( () =>
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith( 'save failed', {
				type: 'snackbar',
			} ),
		);
	} );

	it( 'falls back to a default message when the update rejection has no message', async () => {
		mockApiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( 'rsvp-responses' ) ) {
				return Promise.resolve( {
					success: true,
					data: responsesWith( [] ),
				} );
			}
			return Promise.reject( {} );
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-field' ) ).toBeInTheDocument(),
		);

		fireEvent.click( screen.getByTestId( 'add-token' ) );

		await waitFor( () =>
			expect( mockCreateErrorNotice ).toHaveBeenCalledWith(
				'Could not update the RSVP. Please try again.',
				{ type: 'snackbar' },
			),
		);
	} );

	it( 'does not wipe the attendee list when the update response has no responses key', async () => {
		mockApiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( 'rsvp-responses' ) ) {
				return Promise.resolve( {
					success: true,
					data: responsesWith( [ ATTENDEE ] ),
				} );
			}
			// Error-shaped response: success false, no `responses` key.
			return Promise.resolve( { success: false, message: 'nope' } );
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' ),
		);

		// Trigger a removal, which posts to /rsvp and gets the error shape back.
		fireEvent.click( screen.getByTestId( 'remove-token' ) );

		// The manager must stay rendered with its attendee, not collapse to null.
		await waitFor( () =>
			expect( screen.getByTestId( 'token-field' ) ).toBeInTheDocument(),
		);
		expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' );
		expect( mockCreateErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'updates the attendee list when the update response carries responses', async () => {
		mockApiFetch.mockImplementation( ( { path } ) => {
			if ( path.includes( 'rsvp-responses' ) ) {
				return Promise.resolve( {
					success: true,
					data: responsesWith( [] ),
				} );
			}
			return Promise.resolve( { responses: responsesWith( [ ATTENDEE ] ) } );
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '0' ),
		);

		fireEvent.click( screen.getByTestId( 'add-token' ) );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' ),
		);
		expect( mockCreateErrorNotice ).not.toHaveBeenCalled();
	} );

	it( 'offers users to add when the user can add members', async () => {
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'suggestion-count' ) ).toHaveTextContent(
				'1',
			),
		);

		expect(
			screen.queryByText( /Only someone who can edit all events/ ),
		).not.toBeInTheDocument();
	} );

	it( 'offers no users while the user list is still loading', async () => {
		mockUserList = undefined;
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () => expect( mockApiFetch ).toHaveBeenCalled() );

		expect( screen.getByTestId( 'suggestion-count' ) ).toHaveTextContent(
			'0',
		);
		expect( screen.queryByTestId( 'token-help' ) ).not.toBeInTheDocument();
	} );

	it( 'does not add a member for a user who cannot add members', async () => {
		mockCanAddMembers = undefined;
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'suggestion-count' ) ).toHaveTextContent(
				'0',
			),
		);

		fireEvent.click( screen.getByTestId( 'add-token' ) );

		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByTestId( 'token-help' ) ).toHaveTextContent(
			/Only someone who can edit all events/,
		);
	} );

	it( 'still removes a member for a user who cannot add members', async () => {
		mockCanAddMembers = false;
		mockUserList = undefined;
		mockApiFetch.mockResolvedValue( {
			success: true,
			data: responsesWith( [ ATTENDEE ] ),
		} );

		render( <RsvpManager { ...defaultProps } /> );

		await waitFor( () =>
			expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent( '1' ),
		);

		fireEvent.click( screen.getByTestId( 'remove-token' ) );

		expect( mockApiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				data: { post_id: 123, status: 'no_status', user_id: 5 },
			} ),
		);
	} );

	describe( 'for someone who moderates RSVPs', () => {
		beforeEach( async () => {
			mockCanModerateRsvps = true;
			mockApiFetch.mockResolvedValue( {
				success: true,
				data: responsesWith( [ ATTENDEE ] ),
			} );

			render( <RsvpManager { ...defaultProps } /> );

			await waitFor( () =>
				expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent(
					'1',
				),
			);

			fireEvent.click( screen.getByTestId( 'remove-token' ) );
		} );

		it( 'asks before removing a member', () => {
			expect(
				screen.getByRole( 'dialog', { name: 'Remove Alice?' } ),
			).toBeInTheDocument();
			expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'removes without blocking', () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Remove' } ) );

			expect( mockApiFetch ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					data: { post_id: 123, status: 'no_status', user_id: 5 },
				} ),
			);
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		} );

		it( 'removes and blocks', () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Remove and block' } ),
			);

			expect( mockApiFetch ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					data: {
						post_id: 123,
						status: 'no_status',
						user_id: 5,
						block: true,
					},
				} ),
			);
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		} );

		it.each( [ 'Cancel', 'close' ] )(
			'keeps the member with %s',
			( name ) => {
				fireEvent.click( screen.getByRole( 'button', { name } ) );

				expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
				expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
				expect( screen.getByTestId( 'token-count' ) ).toHaveTextContent(
					'1',
				);
			},
		);
	} );
} );
