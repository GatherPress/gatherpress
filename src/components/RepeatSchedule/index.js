/**
 * WordPress dependencies
 */
import { __, _nx, _x, sprintf } from '@wordpress/i18n';
import {
	BaseControl,
	Button,
	Notice,
	RadioControl,
	SelectControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalInputControlSuffixWrapper as InputControlSuffixWrapper,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { useInstanceId } from '@wordpress/compose';
import { speak } from '@wordpress/a11y';

/**
 * External dependencies
 */
import moment from 'moment';

/**
 * Internal dependencies
 */
import {
	atVenue,
	defaultEndDate,
	defaultPattern,
	editablePattern,
	formatDate,
	datesChanged,
	hasStarted,
	intervalLabel,
	matchingChoice,
	maxInterval,
	monthlyChoices,
	monthlyLabel,
	repeatField,
	summarize,
	timeAndLength,
	toRequest,
	tomorrowIn,
	weekdayCodes,
	weekdayName,
} from '../../helpers/repeat';
import DateTimeField from '../DateTimeField';
import DateField from './DateField';
import EarlierSchedules from './EarlierSchedules';
import Length from './Length';
import Preview from './Preview';
import RuleVenue from './RuleVenue';

/**
 * A weekday's one- or two-letter abbreviation for a compact button.
 *
 * @since TBD
 *
 * @param {string} code A weekday code.
 *
 * @return {string} The abbreviation.
 */
const weekdayInitial = ( code ) => {
	const initials = {
		MO: _x( 'M', 'Monday initial', 'gatherpress' ),
		TU: _x( 'T', 'Tuesday initial', 'gatherpress' ),
		WE: _x( 'W', 'Wednesday initial', 'gatherpress' ),
		TH: _x( 'T', 'Thursday initial', 'gatherpress' ),
		FR: _x( 'F', 'Friday initial', 'gatherpress' ),
		SA: _x( 'S', 'Saturday initial', 'gatherpress' ),
		SU: _x( 'S', 'Sunday initial', 'gatherpress' ),
	};

	return initials[ code ];
};

/**
 * A weekday's initial, drawn as a button's icon so core sizes and centers it.
 *
 * Core clones an icon element with size props, which this ignores.
 *
 * @since TBD
 *
 * @param {Object} props      Component props.
 * @param {string} props.code A weekday code.
 *
 * @return {JSX.Element} The initial.
 */
const WeekdayInitial = ( { code } ) => <span aria-hidden="true">{ weekdayInitial( code ) }</span>;

/**
 * The unit an interval counts in, shown after its number.
 *
 * @since TBD
 *
 * @param {string} frequency The frequency.
 * @param {number} count     The interval.
 *
 * @return {string} Such as "weeks".
 */
const intervalSuffix = ( frequency, count ) => {
	switch ( frequency ) {
		case 'DAILY':
			return _nx( 'day', 'days', count, 'unit after an interval number', 'gatherpress' );
		case 'WEEKLY':
			return _nx( 'week', 'weeks', count, 'unit after an interval number', 'gatherpress' );
		case 'MONTHLY':
			return _nx( 'month', 'months', count, 'unit after an interval number', 'gatherpress' );
		default:
			return _nx( 'year', 'years', count, 'unit after an interval number', 'gatherpress' );
	}
};

/**
 * The value the preview asks about: the edited field, or the saved pattern a dates-only edit replans.
 *
 * @since TBD
 *
 * @param {Object}      state             The panel's state.
 * @param {boolean}     state.isEdited    Whether the field is edited.
 * @param {Object|null} state.edited      The edited field.
 * @param {boolean}     state.datesEdited Whether only the dates or the all-day flag are edited, on a series that
 *                                        follows them.
 * @param {Object}      state.followed    The saved pattern, as the field's value.
 * @param {boolean}     state.endTooEarly Whether the end comes before the first occurrence, which can't be saved.
 *
 * @return {Object|null} The value, or null for no preview.
 */
const previewValue = ( { isEdited, edited, datesEdited, followed, endTooEarly } ) => {
	if ( endTooEarly ) {
		return null;
	}

	if ( isEdited ) {
		return edited;
	}

	return datesEdited ? followed : null;
};

/**
 * RepeatSchedule component.
 *
 * The Repeat schedule panel's controls: how an event repeats, from its
 * date fields in Event settings, which give the first occurrence, its time,
 * length and timezone. The schedule saves with the post through the
 * `gatherpress_repeat` REST field, so the Save button, undo and the
 * unsaved-changes warning all cover it.
 *
 * Once a published event's first occurrence has passed, a change starts a new
 * schedule from a later date, tomorrow by default, with a time and length of its
 * own. The occurrences before it stay as they were, as the server guarantees. So
 * a series under way shows its current schedule to read, and the controls only
 * once the author chooses to change it. A schedule the editor can't show as one
 * pattern is left alone, with a note.
 *
 * @since TBD
 *
 * @return {JSX.Element} The repeat controls.
 */
const RepeatSchedule = () => {
	const { editPost, lockPostSaving, unlockPostSaving } = useDispatch( 'core/editor' );
	const weekdaysId = useInstanceId( RepeatSchedule, 'gatherpress-repeat-schedule-weekdays' );
	const endErrorId = useInstanceId( RepeatSchedule, 'gatherpress-repeat-schedule-end-error' );
	const fromHelpId = useInstanceId( RepeatSchedule, 'gatherpress-repeat-schedule-from-help' );
	const repeatsRef = useRef();
	const changeRef = useRef();
	const newScheduleRef = useRef();
	const wasChangingRef = useRef( null );
	const [ isOpen, setIsOpen ] = useState( false );
	const state = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const datetime = select( 'gatherpress/datetime' );

		return {
			saved: editor.getCurrentPostAttribute( repeatField() ),
			edited: editor.getEditedPostAttribute( repeatField() ),
			status: editor.getCurrentPostAttribute( 'status' ),
			savedJson: editor.getCurrentPostAttribute( 'meta' )?.gatherpress_datetime,
			editedJson: editor.getEditedPostAttribute( 'meta' )?.gatherpress_datetime,
			savedAllDay: Boolean( editor.getCurrentPostAttribute( 'meta' )?.gatherpress_is_all_day ),
			dateTimeStart: datetime.getDateTimeStart(),
			dateTimeEnd: datetime.getDateTimeEnd(),
			timezone: datetime.getTimezone(),
			isAllDay: Boolean( editor.getEditedPostAttribute( 'meta' )?.gatherpress_is_all_day ),
		};
	}, [] );
	const { saved, edited, status, savedJson, editedJson, savedAllDay, dateTimeStart, dateTimeEnd, timezone, isAllDay } = state;
	const started = hasStarted( status, savedJson );
	const isEdited = edited !== saved;
	// A save that moves an unstarted series' occurrences, or turns all day on or off, replans it from its saved
	// pattern, as the server does, so that's what the preview asks about. Kept as one object between renders.
	const followed = useMemo( () => ( { pattern: saved?.pattern } ), [ saved ] );
	const datesEdited = ! started && Boolean( saved?.pattern ) && ! saved?.ended &&
		( datesChanged( savedJson, editedJson ) || savedAllDay !== isAllDay );
	const tomorrow = tomorrowIn( timezone );
	// A change date left from before midnight moves to tomorrow.
	const editedFrom = isEdited && edited?.from;
	const from = editedFrom && editedFrom >= tomorrow ? editedFrom : tomorrow;
	const pattern = isEdited ? edited?.pattern ?? null : editablePattern( saved?.ended ? null : saved?.pattern );
	// A scheduled change canceled in this edit stays canceled through later edits.
	const canceled = isEdited && null === edited?.scheduled;
	// So do the choices for the RSVPs of removed occurrences.
	const rsvps = isEdited ? edited?.rsvps : null;
	// A change to a started series begins on its change date, so its end comes after that.
	const baseDate = started ? from : dateTimeStart;
	const firstDate = baseDate.slice( 0, 10 );
	// A started series whose current rule is all day while its first occurrence isn't, or the other way
	// round, would be saved with the first occurrence's flag, which the server refuses for that rule.
	const mixedAllDay = Boolean( started && saved?.pattern && Boolean( saved.pattern.is_all_day ) !== isAllDay );
	const readOnly = mixedAllDay || false === saved?.showable;
	// An end before the first occurrence would be refused, so it can't be saved while the controls show.
	const endTooEarly = ! readOnly && Boolean( pattern?.ends_on && pattern.ends_on < firstDate );
	// A started series shows its saved schedule to read, beside the change being made to it.
	const isStartedSeries = started && Boolean( saved?.pattern );
	// Whether it still has occurrences a change can stop, so even that has a date.
	const isRunning = isStartedSeries && ! saved.ended;
	// Canceling a scheduled change edits the field too, but leaves the current schedule as it is.
	const onlyCancels = canceled && from === tomorrow &&
		JSON.stringify( edited.pattern ) === JSON.stringify( editablePattern( saved?.pattern ) );
	// An unsaved change stays on show when the panel is closed and opened again, and so does an error to fix.
	const isChanging = isStartedSeries && ( isOpen || endTooEarly || ( isEdited && ! onlyCancels ) );
	// A choice doesn't change which occurrences the schedule has, so the preview isn't asked again for one.
	const asked = previewValue( { isEdited, edited, datesEdited, followed, endTooEarly } );
	const askedJson = JSON.stringify( asked ? { ...asked, rsvps: undefined } : null );
	const previewed = useMemo( () => JSON.parse( askedJson ), [ askedJson ] );
	const endError = started
		? sprintf(
			/* translators: %s: A date. */
			__( 'The end date is before the new schedule starts, %s. Choose a later end date.', 'gatherpress' ),
			formatDate( firstDate ),
		)
		: sprintf(
			/* translators: %s: A date. */
			__( 'The end date is before the first date, %s. Choose a later end date.', 'gatherpress' ),
			formatDate( firstDate ),
		);

	/**
	 * Save an edited pattern, with the change date for a started series.
	 *
	 * @since TBD
	 *
	 * @param {Object|null} next           The pattern, or null to stop repeating.
	 * @param {Object}      options        Options.
	 * @param {string}      options.from   The change date for a started series.
	 * @param {boolean}     options.cancel Whether to cancel a scheduled change.
	 *
	 * @return {void}
	 */
	const update = ( next, { from: nextFrom = from, cancel = canceled } = {} ) => {
		editPost( {
			[ repeatField() ]: toRequest( next, { from: started ? nextFrom : null, cancel, rsvps } ),
		} );
	};

	/**
	 * Save what happens to the RSVPs of removed occurrences with the change that removes them.
	 *
	 * @since TBD
	 *
	 * @param {Object} choices The choices, as the field's `rsvps`.
	 *
	 * @return {void}
	 */
	const choose = ( choices ) => {
		editPost( {
			[ repeatField() ]: toRequest( pattern, { from: started ? from : null, cancel: canceled, rsvps: choices } ),
		} );
	};

	useEffect( () => {
		if ( endTooEarly ) {
			lockPostSaving( 'gatherpress-repeat-end' );
			// The error appears beside a field the author may not be on, so it's announced.
			speak( endError, 'assertive' );
		} else {
			unlockPostSaving( 'gatherpress-repeat-end' );
		}
	}, [ endTooEarly, endError, lockPostSaving, unlockPostSaving ] );

	// Closing the panel lets the save through, and the server says what's wrong.
	useEffect( () => () => unlockPostSaving( 'gatherpress-repeat-end' ), [ unlockPostSaving ] );

	// A change date stored before midnight would be refused, so it moves to tomorrow.
	useEffect( () => {
		if ( started && editedFrom && editedFrom < tomorrow ) {
			editPost( {
				[ repeatField() ]: toRequest( edited.pattern, { from: tomorrow, cancel: canceled, rsvps } ),
			} );
		}
	}, [ started, editedFrom, tomorrow, edited, canceled, rsvps, editPost ] );

	// Saving, undoing or discarding the change leaves nothing to change, so the current schedule shows alone again.
	useEffect( () => ( isEdited ? () => setIsOpen( false ) : undefined ), [ isEdited ] );

	// The button and the controls replace each other, so focus goes to what took the place of what had it.
	useEffect( () => {
		const wasChanging = wasChangingRef.current;

		wasChangingRef.current = isChanging;

		if ( null === wasChanging || wasChanging === isChanging ) {
			return;
		}

		const target = isChanging ? newScheduleRef.current : changeRef.current;

		// Focus is on the body only when what had it is gone; someone who is elsewhere stays there.
		if ( target && target.ownerDocument.activeElement === target.ownerDocument.body ) {
			target.focus();
		}
	}, [ isChanging ] );

	// Only a started series has a past its changes keep.
	const earlierSchedules = isStartedSeries && <EarlierSchedules schedules={ saved.earlier } />;

	if ( mixedAllDay ) {
		return (
			<VStack spacing={ 4 }>
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This series\' current occurrences and its first one differ on all day, so its schedule can\'t be changed here.',
						'gatherpress',
					) }
				</Notice>
				{ earlierSchedules }
			</VStack>
		);
	}

	if ( false === saved?.showable ) {
		return (
			<VStack spacing={ 4 }>
				<Notice status="info" isDismissible={ false }>
					{ __(
						'This event has a schedule the editor can\'t show as one pattern, so it can\'t be changed here.',
						'gatherpress',
					) }
				</Notice>
				{ earlierSchedules }
			</VStack>
		);
	}

	/**
	 * Change some of the pattern's parts.
	 *
	 * @since TBD
	 *
	 * @param {Object} changes The parts to change.
	 *
	 * @return {void}
	 */
	const change = ( changes ) => update( { ...pattern, ...changes } );
	const choices = monthlyChoices( dateTimeStart );
	// Without a time or length of its own, a pattern has the event's, as the server gives it.
	const time = pattern?.times?.[ 0 ] ?? dateTimeStart.slice( 11, 16 );
	const length = pattern?.duration ?? moment.utc( dateTimeEnd ).diff( moment.utc( dateTimeStart ), 'minutes' );
	const selectedChoice = pattern ? matchingChoice( choices, pattern ) : null;
	// A started series' pattern can pick a day the change date doesn't offer; it stays a choice.
	const monthlyOptions = [
		...( null === selectedChoice ? [ { value: 'current', label: monthlyLabel( pattern ) } ] : [] ),
		...choices,
	].map( ( { value, label } ) => ( { value, label } ) );
	const showScheduled = saved?.scheduled && ! canceled;
	/* translators: 1: A date. 2: A repeating pattern, such as "Every week on Monday." */
	const datedSchedule = __( 'From %1$s: %2$s', 'gatherpress' );
	let summary = summarize( pattern );
	let newTime = '';

	if ( isRunning ) {
		// Until something changes, there's no new schedule to sum up, and the current one is above.
		summary = isEdited && ! onlyCancels ? sprintf( datedSchedule, formatDate( from ), summary ) : '';
		// Without its time, a change of only the time would read the same as the current schedule.
		newTime = summary && pattern && ! isAllDay ? timeAndLength( { times: [ time ], duration: length } ) : '';
	}

	// A stop has no time, only the date it applies from.
	const isDateOnly = isAllDay || ! pattern;
	// The same fields as the event's own date and time, in Event settings.
	const dateFields = (
		<>
			<VStack spacing={ 1 }>
				<DateTimeField
					id="gatherpress-repeat-schedule-start"
					label={ isDateOnly ? __( 'Date start', 'gatherpress' ) : __( 'Date & time start', 'gatherpress' ) }
					value={ `${ from } ${ time }:00` }
					timezone={ timezone }
					isDateOnly={ isDateOnly }
					isInvalidDate={ ( date ) => moment( date ).format( 'YYYY-MM-DD' ) < tomorrow }
					describedBy={ fromHelpId }
					onChange={ ( picked ) => {
						const date = picked.slice( 0, 10 );

						update(
							isDateOnly ? pattern : { ...pattern, times: [ picked.slice( 11, 16 ) ] },
							// The picker's typed fields take an earlier date too.
							{ from: date >= tomorrow ? date : tomorrow },
						);
					} }
				/>
				<Text id={ fromHelpId } variant="muted">
					{ __( 'Occurrences before this date stay as they were.', 'gatherpress' ) }
				</Text>
			</VStack>
			{ ! isDateOnly && (
				<Length
					start={ `${ from } ${ time }` }
					length={ length }
					timezone={ timezone }
					onChange={ ( duration ) => change( { duration } ) }
				/>
			) }
			{ pattern && (
				<RuleVenue
					venue={ pattern.venue ?? 0 }
					// Without one, the pattern is as the server gives it, so choosing the saved one back is no change.
					onChange={ ( venue ) => change( { venue: venue || undefined } ) }
				/>
			) }
		</>
	);

	let currentSummary = summarize( editablePattern( saved?.pattern ) );

	// The schedule before it can have no occurrences left while this one is still to start, so it says when it does.
	// A save that only changed its end starts its rule again, which isn't a schedule still to start.
	if ( isRunning && ! saved.continues && saved.pattern.starts_on >= tomorrow ) {
		currentSummary = sprintf( datedSchedule, formatDate( saved.pattern.starts_on ), currentSummary );
	}

	const scheduledChange = showScheduled && (
		<VStack spacing={ 1 }>
			<Text variant="muted">
				{ sprintf(
					datedSchedule,
					formatDate( saved.scheduled.starts_on ),
					summarize( editablePattern( saved.scheduled ) ),
				) }
				{ saved.scheduled.venue && (
					<span style={ { display: 'block' } }>{ atVenue( saved.scheduled ) }</span>
				) }
			</Text>
			<Button
				variant="link"
				isDestructive
				onClick={ () => {
					update( pattern ?? editablePattern( saved.pattern ), { cancel: true } );
					// This button goes with the change, so focus moves to a control that stays.
					( repeatsRef.current ?? changeRef.current )?.focus();
					speak( __( 'Scheduled change canceled. Save the event to apply it.', 'gatherpress' ) );
				} }
			>
				{ __( 'Cancel this scheduled change', 'gatherpress' ) }
			</Button>
		</VStack>
	);

	const controls = (
		<>
			<SelectControl
				ref={ repeatsRef }
				label={ __( 'Repeats', 'gatherpress' ) }
				value={ pattern?.frequency ?? '' }
				options={ [
					{ value: '', label: __( 'Does not repeat', 'gatherpress' ) },
					{ value: 'DAILY', label: __( 'Daily', 'gatherpress' ) },
					{ value: 'WEEKLY', label: __( 'Weekly', 'gatherpress' ) },
					{ value: 'MONTHLY', label: __( 'Monthly', 'gatherpress' ) },
					{ value: 'YEARLY', label: __( 'Yearly', 'gatherpress' ) },
				] }
				onChange={ ( frequency ) => {
					if ( ! frequency ) {
						update( null );
						return;
					}

					const current = isRunning ? editablePattern( saved.pattern ) : null;
					// A change keeps the time and length chosen for it, or the current ones after "Does not repeat".
					const kept = started ? pattern ?? current : null;

					update( {
						// Back to how the series repeats, or a new pattern on the event's own date's day.
						...( frequency === current?.frequency ? current : defaultPattern( frequency, dateTimeStart ) ),
						...( kept ? { times: kept.times, duration: kept.duration } : {} ),
						venue: ( pattern ?? kept )?.venue,
					} );
				} }
				__next40pxDefaultSize
			/>
			{ pattern && (
				<>
					<NumberControl
						label={ intervalLabel( pattern.frequency ) }
						min={ 1 }
						max={ maxInterval() }
						value={ pattern.interval }
						suffix={
							<InputControlSuffixWrapper>
								{ intervalSuffix( pattern.frequency, pattern.interval ) }
							</InputControlSuffixWrapper>
						}
						onChange={ ( value ) =>
							change( {
								interval: Math.min( maxInterval(), Math.max( 1, parseInt( value, 10 ) || 1 ) ),
							} )
						}
						__next40pxDefaultSize
					/>
					{ 'WEEKLY' === pattern.frequency && (
						// A named group, so assistive technology announces "Repeats on" and its help with the days.
						<fieldset
							aria-describedby={ `${ weekdaysId }__help` }
							style={ { border: 0, margin: 0, padding: 0 } }
						>
							<BaseControl.VisualLabel as="legend">
								{ __( 'Repeats on', 'gatherpress' ) }
							</BaseControl.VisualLabel>
							<HStack spacing={ 1 } justify="flex-start">
								{ weekdayCodes().map( ( code ) => {
									const isOn = pattern.weekdays.includes( code );

									return (
										<Button
											key={ code }
											size="compact"
											variant={ isOn ? 'primary' : 'secondary' }
											isPressed={ isOn }
											icon={ <WeekdayInitial code={ code } /> }
											label={ weekdayName( code ) }
											aria-describedby={
												isOn && 1 === pattern.weekdays.length
													? `${ weekdaysId }__help`
													: undefined
											}
											onClick={ () => {
												// The last day chosen stays chosen.
												if ( isOn && 1 === pattern.weekdays.length ) {
													speak( __( 'Choose at least one day.', 'gatherpress' ) );
													return;
												}

												change( {
													weekdays: weekdayCodes().filter( ( day ) =>
														day === code ? ! isOn : pattern.weekdays.includes( day ),
													),
												} );
											} }
										/>
									);
								} ) }
							</HStack>
							<Text
								id={ `${ weekdaysId }__help` }
								as="p"
								variant="muted"
								size={ 12 }
								lineHeight={ 1.5 }
								style={ { marginTop: '8px' } }
							>
								{ __( 'Choose at least one day.', 'gatherpress' ) }
							</Text>
						</fieldset>
					) }
					{ 'MONTHLY' === pattern.frequency && (
						<RadioControl
							label={ __( 'Repeats on', 'gatherpress' ) }
							selected={ selectedChoice ?? 'current' }
							options={ monthlyOptions }
							onChange={ ( value ) => {
								const choice = choices.find( ( option ) => option.value === value );

								if ( choice ) {
									change( choice.pattern );
								}
							} }
						/>
					) }
					<ToggleGroupControl
						label={ __( 'Ends', 'gatherpress' ) }
						help={ pattern.ends_on ? undefined : __( 'Keeps repeating. New occurrences are added as time goes on.', 'gatherpress' ) }
						value={ pattern.ends_on ? 'on' : 'never' }
						onChange={ ( value ) =>
							change( { ends_on: 'on' === value ? defaultEndDate( baseDate ) : null } )
						}
						isBlock
						__next40pxDefaultSize
					>
						<ToggleGroupControlOption value="never" label={ __( 'Never', 'gatherpress' ) } />
						<ToggleGroupControlOption value="on" label={ __( 'On a date', 'gatherpress' ) } />
					</ToggleGroupControl>
					{ pattern.ends_on && (
						<DateField
							label={ __( 'End date', 'gatherpress' ) }
							value={ pattern.ends_on }
							min={ firstDate }
							describedBy={ endTooEarly ? endErrorId : undefined }
							onChange={ ( value ) => change( { ends_on: value } ) }
						/>
					) }
					{ endTooEarly && (
						<Text id={ endErrorId } isDestructive>
							{ endError }
						</Text>
					) }
					{ started && ! isRunning && dateFields }
				</>
			) }
			<Text weight={ 500 } aria-live="polite">
				{ summary }
				{ newTime && <span style={ { display: 'block' } }>{ newTime }</span> }
			</Text>
		</>
	);

	return (
		<VStack spacing={ 4 }>
			{ isStartedSeries && (
				<VStack spacing={ 2 }>
					<BaseControl.VisualLabel>{ __( 'Current schedule', 'gatherpress' ) }</BaseControl.VisualLabel>
					<Text>
						{ saved.ended
							? sprintf(
								/* translators: %s: A date. */
								__( 'This series ended on %s.', 'gatherpress' ),
								formatDate( saved.pattern.ends_on ),
							)
							: currentSummary }
					</Text>
					{ isRunning && ! isAllDay && <Text>{ timeAndLength( saved.pattern ) }</Text> }
					{ isRunning && saved.pattern.venue && <Text>{ atVenue( saved.pattern ) }</Text> }
					{ scheduledChange }
				</VStack>
			) }
			{ earlierSchedules }
			{ isStartedSeries && ! isChanging && (
				<Button
					ref={ changeRef }
					variant="secondary"
					onClick={ () => setIsOpen( true ) }
					style={ { alignSelf: 'flex-start' } }
					__next40pxDefaultSize
				>
					{ __( 'Change the schedule', 'gatherpress' ) }
				</Button>
			) }
			{ isChanging && (
				// A named group, so assistive technology tells its controls from the current schedule.
				<fieldset
					ref={ newScheduleRef }
					tabIndex={ -1 }
					style={ {
						border: 0,
						borderTop: '1px solid #ddd',
						margin: 0,
						minWidth: 0,
						// Focused only by the button that opens it, and not a control itself.
						outline: 'none',
						padding: '16px 0 0',
					} }
				>
					<BaseControl.VisualLabel as="legend" style={ { float: 'left' } }>
						{ __( 'New schedule', 'gatherpress' ) }
					</BaseControl.VisualLabel>
					<VStack spacing={ 4 } style={ { clear: 'both' } }>
						{ isRunning && dateFields }
						{ controls }
						<Button
							variant="link"
							onClick={ () => {
								setIsOpen( false );
								// A scheduled change canceled apart from this stays canceled. Otherwise it's the
								// saved value, so the field has no edit left to save.
								editPost( {
									[ repeatField() ]: canceled
										? toRequest( editablePattern( saved.pattern ), { from: tomorrow, cancel: true } )
										: saved,
								} );
							} }
						>
							{ __( 'Keep the current schedule', 'gatherpress' ) }
						</Button>
					</VStack>
				</fieldset>
			) }
			{ ! isStartedSeries && controls }
			<Preview value={ previewed } choices={ rsvps } onChoose={ choose } />
			{ ! isStartedSeries && scheduledChange }
		</VStack>
	);
};

export default RepeatSchedule;
