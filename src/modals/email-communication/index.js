/**
 * WordPress dependencies
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import domReady from '@wordpress/dom-ready';
import { createRoot, useState, useEffect, useRef } from '@wordpress/element';
import {
	BaseControl,
	Button,
	CheckboxControl,
	Flex,
	FlexItem,
	Modal,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select, useSelect, useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';
import { getFromConfig } from '../../helpers/editor-settings';
import { CHANGE_NOTICE_ID } from '../../helpers/event-change';

/**
 * A modal component for notifying event members via email.
 *
 * This component provides a modal for event organizers to send email notifications
 * to specific groups of event members, such as attendees, waiting list members, or those
 * who have not indicated attendance.
 *
 * Opened for a change the last save detected, it fills in the message and
 * sends it to attending and waiting list, of every occurrence of a repeating event,
 * with not attending as an option for a date change. A change to one
 * occurrence goes to its own RSVPs. The server checks that
 * the change exists and picks the recipients, so no occurrence is chosen.
 *
 * @since 0.27.0
 * @since TBD Opens for a change the last save detected.
 *
 * @return {JSX.Element} The JSX element for the Event Communication Modal.
 */
const EventCommunicationModal = () => {
	const { isOpen, isSaving, change } = useSelect(
		( wpSelect ) => ( {
			isOpen: wpSelect( 'gatherpress/email-modal' ).isModalOpen(),
			isSaving: wpSelect( 'gatherpress/email-modal' ).isSaving(),
			change: wpSelect( 'gatherpress/email-modal' ).getChange(),
		} ),
		[],
	);
	const { closeModal } = useDispatch( 'gatherpress/email-modal' );
	const canEmailAllUsers = getFromConfig( 'canEmailAllUsers' );

	// A repeating event's occurrences with RSVPs, read as the modal opens. Each has its own, so an email to them is
	// about one occurrence.
	const [ occurrences, setOccurrences ] = useState( [] );
	const [ occurrencesFailed, setOccurrencesFailed ] = useState( false );
	const [ occurrencesLoading, setOccurrencesLoading ] = useState( false );
	const [ occurrencesRequest, setOccurrencesRequest ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	// While a send is in flight, so a second click can't queue the message twice.
	const [ isSending, setSending ] = useState( false );

	// Shown as a placeholder only. Leaving the field empty lets the server
	// compose the default subject once per recipient, inside that recipient's
	// locale, which a pre-filled value would override with the sender's.
	const postTitle = useSelect(
		( wpSelect ) =>
			wpSelect( 'core/editor' ).getEditedPostAttribute( 'title' ) || '',
		[],
	);
	const defaultSubject = sprintf(
		// translators: %s: event title.
		_x( '📅 %s', 'Email notification subject with event title', 'gatherpress' ),
		postTitle,
	);
	const [ isAllChecked, setAllChecked ] = useState( false );
	const [ isAttendingChecked, setAttendingChecked ] = useState( false );
	const [ isWaitingListChecked, setWaitingListChecked ] = useState( false );
	const [ isNotAttendingChecked, setNotAttendingChecked ] = useState( false );
	const [ recurrenceId, setRecurrenceId ] = useState( '' );
	const [ buttonDisabled, setButtonDisabled ] = useState( false );
	const [ subject, setSubject ] = useState( '' );
	const [ message, setMessage ] = useState( '' );
	const subjectRef = useRef( null );
	const resetFields = () => {
		setError( '' );
		setSubject( '' );
		setMessage( '' );
		setAllChecked( false );
		setAttendingChecked( false );
		setWaitingListChecked( false );
		setNotAttendingChecked( false );
		setRecurrenceId( '' );
	};
	const close = () => {
		// A message about a change is filled in for that change, so it must
		// not stay in the fields for the next, ordinary message.
		if ( change ) {
			resetFields();
		}

		closeModal();
	};
	const sendMessage = () => {
		if (
			// eslint-disable-next-line no-alert -- Confirmation required before sending mass emails.
			window.confirm( __( 'Confirm you are ready to send?', 'gatherpress' ) )
		) {
			setSending( true );
			apiFetch( {
				path: EVENT_REST_API + '/email',
				method: 'POST',
				data: {
					// A change to one occurrence is sent for its event.
					post_id: change?.post_id ?? select( 'core/editor' ).getCurrentPostId(),
					subject,
					message,
					// Only RSVPs are an occurrence's, so All Members alone is sent without one, and so is a change to
					// the whole event.
					recurrence_id: ( change ? change.recurrence_id : toRsvps && recurrenceId ) || undefined,
					// For a change, the server picks attending and waiting list itself; only not attending is a choice.
					send: {
						all: ! change && isAllChecked,
						attending: !! change || isAttendingChecked,
						waiting_list: !! change || isWaitingListChecked,
						not_attending: isNotAttendingChecked,
					},
					// The token says which change the message was written about, so a newer one isn't used up unsent.
					...( change ? { change: true, change_token: change.token } : {} ),
				},
			} ).then( ( res ) => {
				if ( ! res?.success ) {
					setError( __( 'The email couldn\'t be sent. Try again.', 'gatherpress' ) );

					return;
				}

				if ( change ) {
					dispatch( 'core/notices' ).removeNotice( CHANGE_NOTICE_ID );
				}

				closeModal();
				resetFields();
			} ).catch( ( failure ) => {
				setError(
					failure?.message ||
						__( 'The email couldn\'t be sent. Try again.', 'gatherpress' ),
				);
			} ).finally( () => {
				setSending( false );
			} );
		}
	};

	const toRsvps =
		isAttendingChecked || isWaitingListChecked || isNotAttendingChecked;
	// Without the occurrences, a repeating event's RSVPs can't be sent to. A change goes to every occurrence's.
	const needsOccurrence =
		! change &&
		toRsvps &&
		( occurrencesLoading || occurrencesFailed || ( 0 < occurrences.length && ! recurrenceId ) );

	useEffect( () => {
		setButtonDisabled(
			! change && ( ( ! isAllChecked && ! toRsvps ) || needsOccurrence ),
		);
	}, [ change, isAllChecked, toRsvps, needsOccurrence ] );

	let recipientsDescription = canEmailAllUsers
		? __(
			'Select the recipients for your message by checking the relevant boxes. "All Members" includes site users only. RSVP status options include both site users and non-user RSVPs.',
			'gatherpress',
		)
		: __(
			'Select the recipients for your message by checking the relevant boxes. RSVP status options include both site users and non-user RSVPs.',
			'gatherpress',
		);

	// For a change, the server picks the recipients; say who they are.
	if ( change ) {
		recipientsDescription = sprintf(
			/* translators: %d: Number of people attending or on the waiting list. */
			_n(
				'This message goes to %d person who is attending or on the waiting list, even if they turned off event updates.',
				'This message goes to %d people who are attending or on the waiting list, even if they turned off event updates.',
				change.attendees,
				'gatherpress',
			),
			change.attendees,
		);
	}

	useEffect( () => {
		// Fill in the message about the change each time the modal opens for one.
		if ( isOpen && change ) {
			setSubject( change.subject );
			setMessage( change.message );
			setNotAttendingChecked( false );
			setError( '' );
		}
	}, [ isOpen, change ] );

	let sendHint = __( 'Choose at least one group of recipients.', 'gatherpress' );

	if ( needsOccurrence && occurrencesLoading ) {
		sendHint = __( 'Loading the occurrences…', 'gatherpress' );
	} else if ( needsOccurrence ) {
		sendHint = occurrencesFailed
			? __( 'Load the occurrences to send to these recipients.', 'gatherpress' )
			: __( 'Choose an occurrence for these recipients.', 'gatherpress' );
	}

	useEffect( () => {
		// Focus the first field, Subject, when the modal opens.
		if ( isOpen && subjectRef.current ) {
			subjectRef.current.focus();
		}
	}, [ isOpen ] );

	useEffect( () => {
		// A change goes to every occurrence, so it needs no list of them.
		if ( ! isOpen || change ) {
			return;
		}

		// A response to an earlier opening, or an earlier try, is ignored.
		let current = true;

		setError( '' );
		setOccurrencesFailed( false );
		setOccurrencesLoading( true );
		apiFetch( {
			path: `${ EVENT_REST_API }/email-occurrences?post_id=${ select( 'core/editor' ).getCurrentPostId() }`,
		} )
			.then( ( options ) => {
				if ( ! current ) {
					return;
				}

				const list = Array.isArray( options ) ? options : [];

				setOccurrencesLoading( false );
				setOccurrences( list );
				// An occurrence chosen before that the event no longer offers isn't sent.
				setRecurrenceId( ( chosen ) =>
					list.some( ( option ) => option.value === chosen ) ? chosen : '',
				);
			} )
			.catch( () => {
				if ( ! current ) {
					return;
				}

				// No occurrence is sent that the modal doesn't show.
				setOccurrencesLoading( false );
				setOccurrences( [] );
				setRecurrenceId( '' );
				setOccurrencesFailed( true );
			} );

		return () => {
			current = false;
		};
	}, [ isOpen, change, occurrencesRequest ] );

	return (
		<>
			{ isOpen && (
				<Modal
					title={ __( 'Send event update via email', 'gatherpress' ) }
					onRequestClose={ close }
					shouldCloseOnClickOutside={ false }
					style={ { maxWidth: '550px' } }
				>
					<TextControl
						__next40pxDefaultSize
						label={ __( 'Subject', 'gatherpress' ) }
						value={ subject }
						placeholder={ defaultSubject }
						onChange={ ( value ) => setSubject( value ) }
						style={ { marginBottom: '1rem' } }
						ref={ subjectRef }
					/>
					<TextareaControl
						label={
							change
								? __( 'Message', 'gatherpress' )
								: __( 'Optional message', 'gatherpress' )
						}
						value={ message }
						onChange={ ( value ) => setMessage( value ) }
					/>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ ! change && occurrencesFailed && (
						<Notice
							status="error"
							isDismissible={ false }
							actions={ [
								{
									label: __( 'Try again', 'gatherpress' ),
									onClick: () => setOccurrencesRequest( ( request ) => request + 1 ),
								},
							] }
						>
							{ __( 'The occurrences couldn\'t be loaded.', 'gatherpress' ) }
						</Notice>
					) }
					{ ! change && 0 < occurrences.length && (
						<SelectControl
							__next40pxDefaultSize
							label={ __( 'Occurrence', 'gatherpress' ) }
							help={ __(
								'Each occurrence has its own RSVPs. Attending, Waiting List and Not Attending are the RSVPs to this occurrence.',
								'gatherpress',
							) }
							value={ recurrenceId }
							options={ [
								{ label: __( 'Choose an occurrence', 'gatherpress' ), value: '' },
								...occurrences,
							] }
							onChange={ setRecurrenceId }
						/>
					) }
					{ /* A named group, so assistive technology announces
					"Recipients" and the help text with the checkboxes. */ }
					<fieldset
						aria-describedby="gatherpress-email-recipients-description"
						style={ { border: 0, margin: '1rem 0 0', padding: 0 } }
					>
						<BaseControl.VisualLabel as="legend">
							{ __( 'Recipients', 'gatherpress' ) }
						</BaseControl.VisualLabel>
						<p
							id="gatherpress-email-recipients-description"
							className="description"
						>
							{ recipientsDescription }
						</p>
						{ change?.offer_not_attending && (
							<CheckboxControl
								label={ __(
									'Also tell people who are not attending, if they get event updates',
									'gatherpress',
								) }
								checked={ isNotAttendingChecked }
								onChange={ setNotAttendingChecked }
							/>
						) }
						{ ! change && <Flex gap="8">
							{ canEmailAllUsers && (
								<FlexItem>
									<CheckboxControl
										label={ _x(
											'All Members',
											'Email recipient group option',
											'gatherpress',
										) }
										checked={ isAllChecked }
										onChange={ setAllChecked }
									/>
								</FlexItem>
							) }
							<FlexItem>
								<CheckboxControl
									label={ _x(
										'Attending',
										'Email recipient group option',
										'gatherpress',
									) }
									checked={ isAttendingChecked }
									onChange={ setAttendingChecked }
								/>
							</FlexItem>
							<FlexItem>
								<CheckboxControl
									label={ _x(
										'Waiting List',
										'Email recipient group option',
										'gatherpress',
									) }
									checked={ isWaitingListChecked }
									onChange={ setWaitingListChecked }
								/>
							</FlexItem>
							<FlexItem>
								<CheckboxControl
									label={ _x(
										'Not Attending',
										'Email recipient group option',
										'gatherpress',
									) }
									checked={ isNotAttendingChecked }
									onChange={ setNotAttendingChecked }
								/>
							</FlexItem>
						</Flex> }
					</fieldset>
					<br />
					{ /* Stays in the tab order while it cannot be used, and
					says why, instead of a silent native disabled state. */ }
					<Button
						variant="primary"
						onClick={ sendMessage }
						disabled={ buttonDisabled || isSaving || isSending }
						accessibleWhenDisabled
						aria-describedby={
							buttonDisabled
								? 'gatherpress-email-send-hint'
								: undefined
						}
					>
						{ _x(
							'Send Email',
							'Email submission button text',
							'gatherpress',
						) }
					</Button>
					{ buttonDisabled && (
						<p id="gatherpress-email-send-hint" className="description">
							{ sendHint }
						</p>
					) }
				</Modal>
			) }
		</>
	);
};

domReady( () => {
	const modalWrapper = document.getElementById(
		'gatherpress-event-communication-modal',
	);
	if ( modalWrapper ) {
		createRoot( modalWrapper ).render( <EventCommunicationModal /> );
	}
} );
