/**
 * WordPress dependencies
 */
import { useState, useEffect } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';
import {
	Button,
	Flex,
	FormTokenField,
	Modal,
	SelectControl,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useSelect, useDispatch } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';
import { getRsvpResponsesPath } from '../../helpers/event';
import { getFromConfig } from '../../helpers/editor-settings';

/**
 * Component for displaying and managing RSVP responses.
 *
 * This component renders a user interface for managing RSVP responses to an event.
 * It includes options for attending, being on the waiting list, or not attending,
 * and updates the status based on user interactions. The component also listens for
 * changes in RSVP status and updates the state accordingly.
 *
 * @param {Object}      root0                   The destructured props object.
 * @param {string}      root0.defaultStatus     The current default status for the RSVP response.
 * @param {Function}    root0.setDefaultStatus  The function to update the defaultStatus state.
 * @param {string|null} root0.recurrenceId      The occurrence the block shows, or null for the event's usual one.
 * @param {Function}    root0.onResponsesChange Receives the responses after a change, so the block's preview shows it.
 * @since 0.28.0
 * @since 0.37.4 Asks someone who moderates RSVPs whether a removed member may RSVP again, and hands
 *               each change to the block.
 * @since TBD    Manages the RSVPs of the occurrence the block shows.
 *
 * @return {JSX.Element} The rendered RSVP response component.
 */
const RsvpManager = ( {
	defaultStatus,
	setDefaultStatus,
	recurrenceId = null,
	onResponsesChange = () => {},
} ) => {
	const postId = useSelect(
		( wpSelect ) => wpSelect( 'core/editor' ).getCurrentPostId(),
		[],
	);
	const [ rsvpResponse, setRsvpResponse ] = useState( null );
	// The member waiting for the choice between removing and blocking.
	const [ pendingRemoval, setPendingRemoval ] = useState( null );
	const { createErrorNotice } = useDispatch( 'core/notices' );

	/**
	 * Fetches user records from the core store via getEntityRecords.
	 * Returns userList containing the list of user records.
	 */
	const { userList } = useSelect( ( wpSelect ) => {
		const { getEntityRecords } = wpSelect( coreStore );

		const users = getEntityRecords( 'root', 'user', {
			per_page: -1,
		} );

		return {
			userList: users,
		};
	}, [] );

	useEffect( () => {
		if ( postId ) {
			apiFetch( {
				path: getRsvpResponsesPath( postId, recurrenceId ),
			} )
				.then( ( res ) => {
					if ( res?.success && res?.data ) {
						setRsvpResponse( res.data );
					}
				} )
				.catch( ( error ) => {
					// Leave any existing responses on screen and surface the
					// failure rather than silently rendering nothing.
					createErrorNotice?.(
						error?.message ||
							__(
								'Could not load RSVP responses. Please try again.',
								'gatherpress',
							),
						{ type: 'snackbar' },
					);
				} );
		}
	}, [ postId, recurrenceId, createErrorNotice ] );

	if ( ! rsvpResponse ) {
		return null;
	}

	const attendees = rsvpResponse[ defaultStatus ].records;

	// Adding a member takes the same right as emailing all users.
	const canAddMembers = Boolean( getFromConfig( 'canEmailAllUsers' ) );
	// Only someone who moderates RSVPs can keep a removed member from RSVPing again.
	const canBlock = Boolean( getFromConfig( 'canModerateRsvps' ) );
	const addMembersNote = __(
		'You can remove members. Only someone who can edit all events can add them.',
		'gatherpress',
	);

	/**
	 * Reduces the userList to an object mapping usernames to user objects.
	 * This provides convenient lookup from username to full user data.
	 */
	const userSuggestions =
		( canAddMembers ? userList : [] )?.reduce(
			( accumulator, user ) => ( {
				...accumulator,
				[ user.username ]: user,
			} ),
			{},
		) ?? {};

	/**
	 * Updates the RSVP status for a user attending the given event.
	 *
	 * @param {number}  userId - The ID of the user to update.
	 * @param {string}  status - The RSVP status to set, or 'no_status' to remove.
	 * @param {boolean} block  - Whether a removal keeps the member from RSVPing again.
	 */
	const updateRsvpStatus = ( userId, status, block = false ) => {
		apiFetch( {
			path: EVENT_REST_API + '/rsvp',
			method: 'POST',
			data: {
				post_id: postId,
				status,
				user_id: userId,
				...( recurrenceId && { recurrence_id: recurrenceId } ),
				...( block && { block: true } ),
			},
		} )
			.then( ( res ) => {
				// Only replace the list when the response actually carries
				// one. An error-shaped response has no `responses` key, and
				// blindly assigning it would wipe the displayed attendees.
				if ( res?.responses ) {
					setRsvpResponse( res.responses );
					onResponsesChange( res.responses );
				}
			} )
			.catch( ( error ) => {
				createErrorNotice?.(
					error?.message ||
						__(
							'Could not update the RSVP. Please try again.',
							'gatherpress',
						),
					{ type: 'snackbar' },
				);
			} );
	};

	/**
	 * Removes the member waiting for the choice, and closes the modal.
	 *
	 * @param {boolean} block - Whether the member is kept from RSVPing again.
	 */
	const removePending = ( block ) => {
		updateRsvpStatus( pendingRemoval.userId, 'no_status', block );
		setPendingRemoval( null );
	};

	/**
	 * Updates the attendee list for the RSVP based on the provided tokens.
	 * If new tokens are added, new attendees will be added.
	 * If existing tokens are removed, the associated attendees will be removed.
	 *
	 * @param {Object[]} tokens - Array of token objects representing attendees
	 */
	const changeRsvp = async ( tokens ) => {
		// Adding some new attendees.
		if ( tokens.length > attendees.length ) {
			tokens.forEach( ( token ) => {
				if ( ! userSuggestions[ token ] ) {
					return;
				}

				// We have a new user to add to the attendees list.
				updateRsvpStatus( userSuggestions[ token ].id, defaultStatus );
			} );
		} else {
			// Removing attendees.
			attendees.forEach( ( attendee ) => {
				if (
					false === tokens.some( ( item ) => item.id === attendee.userId )
				) {
					if ( canBlock ) {
						setPendingRemoval( attendee );
					} else {
						updateRsvpStatus( attendee.userId, 'no_status' );
					}
				}
			} );
		}
	};

	return (
		<>
			<SelectControl
				__next40pxDefaultSize
				label={ __( 'RSVP Status', 'gatherpress' ) }
				value={ defaultStatus }
				options={ [
					{
						label: _x(
							'Attending',
							'RSVP status option in dropdown',
							'gatherpress',
						),
						value: 'attending',
					},
					{
						label: _x(
							'Waiting List',
							'RSVP status option in dropdown',
							'gatherpress',
						),
						value: 'waiting_list',
					},
					{
						label: _x(
							'Not Attending',
							'RSVP status option in dropdown',
							'gatherpress',
						),
						value: 'not_attending',
					},
				] }
				onChange={ ( status ) => setDefaultStatus( status ) }
			/>
			<FormTokenField
				__next40pxDefaultSize
				key="query-controls-topics-select"
				label={ __( 'Members', 'gatherpress' ) }
				value={
					attendees?.map( ( item ) => ( {
						id: item.userId,
						value: item.name,
					} ) )
				}
				tokenizeOnSpace={ true }
				onChange={ changeRsvp }
				suggestions={ Object.keys( userSuggestions ) }
				maxSuggestions={ 20 }
				// In `help`, the input points to the note with `aria-describedby`,
				// so a screen reader announces it. WordPress 7.0 ignores `help`.
				help={ canAddMembers ? undefined : addMembersNote }
			/>
			{ pendingRemoval && (
				<Modal
					title={ sprintf(
						/* translators: %s: The member's name. */
						__( 'Remove %s?', 'gatherpress' ),
						pendingRemoval.name,
					) }
					onRequestClose={ () => setPendingRemoval( null ) }
					size="medium"
				>
					<p style={ { marginTop: 0 } }>
						{ __(
							'A removed member can RSVP again. A blocked member can’t, until you add them back here.',
							'gatherpress',
						) }
					</p>
					<Flex justify="flex-end" gap={ 3 }>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ () => setPendingRemoval( null ) }
						>
							{ __( 'Cancel', 'gatherpress' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () => removePending( false ) }
						>
							{ __( 'Remove', 'gatherpress' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isDestructive
							onClick={ () => removePending( true ) }
						>
							{ __( 'Remove and block', 'gatherpress' ) }
						</Button>
					</Flex>
				</Modal>
			) }
		</>
	);
};

export default RsvpManager;
