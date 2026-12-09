/**
 * WordPress dependencies
 */
import { __, _x, sprintf } from '@wordpress/i18n';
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
import { select, useSelect, useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';
import { getFromConfig } from '../../helpers/editor-settings';

/**
 * A modal component for notifying event members via email.
 *
 * This component provides a modal for event organizers to send email notifications
 * to specific groups of event members, such as attendees, waiting list members, or those
 * who have not indicated attendance.
 *
 * @since 0.27.0
 *
 * @return {JSX.Element} The JSX element for the Event Communication Modal.
 */
const EventCommunicationModal = () => {
	const { isOpen, isSaving } = useSelect( ( wpSelect ) => ( {
		isOpen: wpSelect( 'gatherpress/email-modal' ).isModalOpen(),
		isSaving: wpSelect( 'gatherpress/email-modal' ).isSaving(),
	} ), [] );
	const { closeModal } = useDispatch( 'gatherpress/email-modal' );
	const canEmailAllUsers = getFromConfig( 'canEmailAllUsers' );

	// A repeating event's dates with RSVPs, read as the modal opens. Each has its own, so an email to them is about one date.
	const [ dates, setDates ] = useState( [] );
	const [ datesFailed, setDatesFailed ] = useState( false );
	const [ datesLoading, setDatesLoading ] = useState( false );
	const [ datesRequest, setDatesRequest ] = useState( 0 );
	const [ error, setError ] = useState( '' );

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
	const sendMessage = () => {
		if (
			// eslint-disable-next-line no-alert -- Confirmation required before sending mass emails.
			window.confirm( __( 'Confirm you are ready to send?', 'gatherpress' ) )
		) {
			apiFetch( {
				path: EVENT_REST_API + '/email',
				method: 'POST',
				data: {
					post_id: select( 'core/editor' ).getCurrentPostId(),
					subject,
					message,
					// Only RSVPs are a date's, so All Members alone is sent without one.
					recurrence_id: ( toRsvps && recurrenceId ) || undefined,
					send: {
						all: isAllChecked,
						attending: isAttendingChecked,
						waiting_list: isWaitingListChecked,
						not_attending: isNotAttendingChecked,
					},
				},
			} ).then( ( res ) => {
				if ( ! res?.success ) {
					setError( __( 'The email couldn\'t be sent. Try again.', 'gatherpress' ) );

					return;
				}

				setError( '' );
				closeModal();
				setSubject( '' );
				setMessage( '' );
				setAllChecked( false );
				setAttendingChecked( false );
				setWaitingListChecked( false );
				setNotAttendingChecked( false );
				setRecurrenceId( '' );
			} ).catch( ( failure ) => {
				setError(
					failure?.message ||
						__( 'The email couldn\'t be sent. Try again.', 'gatherpress' ),
				);
			} );
		}
	};

	const toRsvps =
		isAttendingChecked || isWaitingListChecked || isNotAttendingChecked;
	// Without the dates, a repeating event's RSVPs can't be sent to.
	const needsDate =
		toRsvps &&
		( datesLoading || datesFailed || ( 0 < dates.length && ! recurrenceId ) );

	useEffect( () => {
		setButtonDisabled( ( ! isAllChecked && ! toRsvps ) || needsDate );
	}, [ isAllChecked, toRsvps, needsDate ] );

	let sendHint = __( 'Choose at least one group of recipients.', 'gatherpress' );

	if ( needsDate && datesLoading ) {
		sendHint = __( 'Loading the event\'s dates…', 'gatherpress' );
	} else if ( needsDate ) {
		sendHint = datesFailed
			? __( 'Load the event\'s dates to send to these recipients.', 'gatherpress' )
			: __( 'Choose a date for these recipients.', 'gatherpress' );
	}

	useEffect( () => {
		// Focus the first field, Subject, when the modal opens.
		if ( isOpen && subjectRef.current ) {
			subjectRef.current.focus();
		}
	}, [ isOpen ] );

	useEffect( () => {
		if ( ! isOpen ) {
			return;
		}

		// A response to an earlier opening, or an earlier try, is ignored.
		let current = true;

		setError( '' );
		setDatesFailed( false );
		setDatesLoading( true );
		apiFetch( {
			path: `${ EVENT_REST_API }/email-dates?post_id=${ select( 'core/editor' ).getCurrentPostId() }`,
		} )
			.then( ( options ) => {
				if ( ! current ) {
					return;
				}

				const list = Array.isArray( options ) ? options : [];

				setDatesLoading( false );
				setDates( list );
				// A date chosen before that the event no longer offers isn't sent.
				setRecurrenceId( ( chosen ) =>
					list.some( ( option ) => option.value === chosen ) ? chosen : '',
				);
			} )
			.catch( () => {
				if ( ! current ) {
					return;
				}

				// No date is sent that the modal doesn't show.
				setDatesLoading( false );
				setDates( [] );
				setRecurrenceId( '' );
				setDatesFailed( true );
			} );

		return () => {
			current = false;
		};
	}, [ isOpen, datesRequest ] );

	return (
		<>
			{ isOpen && (
				<Modal
					title={ __( 'Send event update via email', 'gatherpress' ) }
					onRequestClose={ closeModal }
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
						label={ __( 'Optional message', 'gatherpress' ) }
						value={ message }
						onChange={ ( value ) => setMessage( value ) }
					/>
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					{ datesFailed && (
						<Notice
							status="error"
							isDismissible={ false }
							actions={ [
								{
									label: __( 'Try again', 'gatherpress' ),
									onClick: () => setDatesRequest( ( request ) => request + 1 ),
								},
							] }
						>
							{ __( 'The event\'s dates couldn\'t be loaded.', 'gatherpress' ) }
						</Notice>
					) }
					{ 0 < dates.length && (
						<SelectControl
							__next40pxDefaultSize
							label={ __( 'Date', 'gatherpress' ) }
							help={ __(
								'Each date has its own RSVPs. Attending, Waiting List and Not Attending are the RSVPs to this date.',
								'gatherpress',
							) }
							value={ recurrenceId }
							options={ [
								{ label: __( 'Choose a date', 'gatherpress' ), value: '' },
								...dates,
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
							{ canEmailAllUsers
								? __(
									'Select the recipients for your message by checking the relevant boxes. "All Members" includes site users only. RSVP status options include both site users and non-user RSVPs.',
									'gatherpress',
								)
								: __(
									'Select the recipients for your message by checking the relevant boxes. RSVP status options include both site users and non-user RSVPs.',
									'gatherpress',
								) }
						</p>
						<Flex gap="8">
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
						</Flex>
					</fieldset>
					<br />
					{ /* Stays in the tab order while it cannot be used, and
					says why, instead of a silent native disabled state. */ }
					<Button
						variant="primary"
						onClick={ sendMessage }
						disabled={ buttonDisabled || isSaving }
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
