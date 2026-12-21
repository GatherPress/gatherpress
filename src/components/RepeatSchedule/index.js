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
	TextControl,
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
import { useEffect, useMemo, useRef } from '@wordpress/element';
import { useInstanceId } from '@wordpress/compose';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import {
	REPEAT_FIELD,
	WEEKDAYS,
	defaultEndDate,
	defaultPattern,
	editablePattern,
	formatDate,
	datesChanged,
	hasStarted,
	intervalLabel,
	matchingChoice,
	monthlyChoices,
	monthlyLabel,
	laterTimes,
	laterTimesAreValid,
	nextTime,
	summarize,
	toRequest,
	tomorrowIn,
	weekdayName,
} from '../../helpers/repeat';
import DateField from './DateField';
import Preview from './Preview';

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
 * @param {boolean}     state.datesEdited Whether only the dates or the all-day flag are edited, on a series that follows them.
 * @param {Object}      state.followed    The saved pattern, as the field's value.
 * @param {boolean}     state.endTooEarly Whether the end comes before the first date, which can't be saved.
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
 * The times of day after the first, each with a Remove button, and a button to add one.
 *
 * Every date of the schedule gets each time, with the same length.
 *
 * @since TBD
 *
 * @param {Object}   props          Component props.
 * @param {string}   props.first    The first time, as `HH:mm`.
 * @param {string[]} props.later    The later times.
 * @param {string}   props.error    The message when the later times can't be saved, or empty.
 * @param {Function} props.onChange Called with the new later times.
 *
 * @return {JSX.Element} The controls.
 */
const LaterTimes = ( { first, later, error, onChange } ) => {
	const id = useInstanceId( LaterTimes, 'gatherpress-repeat-schedule-times' );
	const added = nextTime( [ first, ...later ] );
	const fields = useRef( [] );
	const addButton = useRef();
	// Where focus goes once the list has changed: a row's index, or -1 for Add a time.
	const focusTo = useRef( null );

	// Adding or removing a row would leave focus on the button or on the page, so it moves to a field.
	useEffect( () => {
		if ( null === focusTo.current ) {
			return;
		}

		const target = 0 > focusTo.current ? addButton.current : fields.current[ focusTo.current ];

		focusTo.current = null;
		target?.focus();
	}, [ later.length ] );

	/**
	 * Whether a later time can't be saved: empty, not after the first, or a repeat.
	 *
	 * @param {string} time  The time.
	 * @param {number} index Its place in the later times.
	 *
	 * @return {boolean} Whether it's invalid.
	 */
	const isInvalid = ( time, index ) => ! time || time <= first || later.indexOf( time ) !== index;

	return (
		<fieldset aria-describedby={ `${ id }__help` } style={ { border: 0, margin: 0, padding: 0 } }>
			<BaseControl.VisualLabel as="legend">{ __( 'Other times of day', 'gatherpress' ) }</BaseControl.VisualLabel>
			<VStack spacing={ 2 }>
				{ later.map( ( time, index ) => (
					<HStack key={ index } spacing={ 2 } alignment="bottom">
						<TextControl
							type="time"
							label={ sprintf(
								/* translators: %d: The time's place in the day's list, from 2. */
								__( 'Time %d', 'gatherpress' ),
								index + 2,
							) }
							ref={ ( element ) => {
								fields.current[ index ] = element;
							} }
							value={ time }
							aria-invalid={ Boolean( error ) && isInvalid( time, index ) }
							aria-describedby={ error ? `${ id }__error` : undefined }
							onChange={ ( value ) => onChange( later.map( ( old, at ) => ( at === index ? value : old ) ) ) }
							// Spoken on leaving the field, not while a time is half typed.
							onBlur={ () => error && isInvalid( time, index ) && speak( error ) }
							__next40pxDefaultSize
						/>
						<Button
							variant="secondary"
							isDestructive
							__next40pxDefaultSize
							label={ sprintf(
								/* translators: %d: The time's place in the day's list, from 2. */
								__( 'Remove time %d', 'gatherpress' ),
								index + 2,
							) }
							onClick={ () => {
								// The row before, or the one that moves up, or Add a time when none are left.
								focusTo.current = 1 === later.length ? -1 : Math.max( 0, index - 1 );
								onChange( later.filter( ( _, at ) => at !== index ) );
								speak( __( 'Time removed. Save the event to apply it.', 'gatherpress' ) );
							} }
						>
							{ __( 'Remove', 'gatherpress' ) }
						</Button>
					</HStack>
				) ) }
				<Button
					variant="secondary"
					__next40pxDefaultSize
					disabled={ null === added }
					accessibleWhenDisabled
					ref={ addButton }
					onClick={ () => {
						// The new field's label and value tell the author what was added.
						focusTo.current = later.length;
						onChange( [ ...later, added ] );
					} }
					style={ { alignSelf: 'flex-start' } }
				>
					{ __( 'Add a time', 'gatherpress' ) }
				</Button>
				<Text id={ `${ id }__help` } variant="muted">
					{ __( 'Each date gets every time, with the same length.', 'gatherpress' ) }
				</Text>
				{ error && (
					<Text id={ `${ id }__error` } isDestructive>
						{ error }
					</Text>
				) }
			</VStack>
		</fieldset>
	);
};

/**
 * RepeatSchedule component.
 *
 * The Repeat schedule panel's controls: how an event repeats, from its
 * date fields in Event settings, which give the first date, its time,
 * length and timezone. The schedule saves with the post through the
 * `gatherpress_repeat` REST field, so the Save button, undo and the
 * unsaved-changes warning all cover it.
 *
 * Once a published event's first date has passed, a change applies from a
 * later date, tomorrow by default, and can set a new time and length. The
 * dates before it stay as they were, as the server guarantees. A schedule
 * the editor can't show as one pattern is left alone, with a note.
 *
 * @since TBD
 *
 * @return {JSX.Element} The repeat controls.
 */
const RepeatSchedule = () => {
	const { editPost, lockPostSaving, unlockPostSaving } = useDispatch( 'core/editor' );
	const weekdaysId = useInstanceId( RepeatSchedule, 'gatherpress-repeat-schedule-weekdays' );
	const endErrorId = useInstanceId( RepeatSchedule, 'gatherpress-repeat-schedule-end-error' );
	const repeatsRef = useRef();
	const state = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const datetime = select( 'gatherpress/datetime' );

		return {
			saved: editor.getCurrentPostAttribute( REPEAT_FIELD ),
			edited: editor.getEditedPostAttribute( REPEAT_FIELD ),
			status: editor.getCurrentPostAttribute( 'status' ),
			savedJson: editor.getCurrentPostAttribute( 'meta' )?.gatherpress_datetime,
			editedJson: editor.getEditedPostAttribute( 'meta' )?.gatherpress_datetime,
			savedAllDay: Boolean( editor.getCurrentPostAttribute( 'meta' )?.gatherpress_is_all_day ),
			dateTimeStart: datetime.getDateTimeStart(),
			timezone: datetime.getTimezone(),
			isAllDay: Boolean( editor.getEditedPostAttribute( 'meta' )?.gatherpress_is_all_day ),
		};
	}, [] );
	const { saved, edited, status, savedJson, editedJson, savedAllDay, dateTimeStart, timezone, isAllDay } = state;
	const started = hasStarted( status, savedJson );
	const isEdited = edited !== saved;
	// A save that moves an unstarted series' dates, or turns all day on or off, replans it from its saved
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
	// A change to a started series begins on its change date, so its end comes after that.
	const baseDate = started ? from : dateTimeStart;
	const firstDate = baseDate.slice( 0, 10 );
	// A started series whose current rule is all day while its first date isn't, or the other way
	// round, would be saved with the first date's flag, which the server refuses for that rule.
	const mixedAllDay = Boolean( started && saved?.pattern && Boolean( saved.pattern.is_all_day ) !== isAllDay );
	const readOnly = mixedAllDay || false === saved?.showable;
	// An end before the first date would be refused, so it can't be saved while the controls show.
	const endTooEarly = ! readOnly && Boolean( pattern?.ends_on && pattern.ends_on < firstDate );
	// The first time is the event's start, or for a started series the time the change sets.
	const firstTime = started ? pattern?.times?.[ 0 ] ?? '' : ( dateTimeStart ?? '' ).slice( 11, 16 );
	const otherTimes = laterTimes( pattern );
	const timesValid = ! pattern || isAllDay || laterTimesAreValid( firstTime, otherTimes );
	const timesError = __( 'Each time must be later than the first time and different from the others.', 'gatherpress' );
	const endError = started
		? sprintf(
			/* translators: %s: A date. */
			__( 'The end date is before the date changes apply from, %s. Choose a later end date.', 'gatherpress' ),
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
			[ REPEAT_FIELD ]: toRequest( next, { from: started ? nextFrom : null, cancel } ),
		} );
	};

	useEffect( () => {
		if ( ! readOnly && ! timesValid ) {
			// Spoken by the field when the author leaves it, so typing isn't interrupted.
			lockPostSaving( 'gatherpress-repeat-times' );
		} else {
			unlockPostSaving( 'gatherpress-repeat-times' );
		}
	}, [ readOnly, timesValid, lockPostSaving, unlockPostSaving ] );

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
	useEffect(
		() => () => {
			unlockPostSaving( 'gatherpress-repeat-end' );
			unlockPostSaving( 'gatherpress-repeat-times' );
		},
		[ unlockPostSaving ],
	);

	// A change date stored before midnight would be refused, so it moves to tomorrow.
	useEffect( () => {
		if ( started && editedFrom && editedFrom < tomorrow ) {
			editPost( {
				[ REPEAT_FIELD ]: toRequest( edited.pattern, { from: tomorrow, cancel: canceled } ),
			} );
		}
	}, [ started, editedFrom, tomorrow, edited, canceled, editPost ] );

	if ( mixedAllDay ) {
		return (
			<Notice status="info" isDismissible={ false }>
				{ __(
					'This series\' current dates and its first date differ on all day, so its schedule can\'t be changed here.',
					'gatherpress',
				) }
			</Notice>
		);
	}

	if ( false === saved?.showable ) {
		return (
			<Notice status="info" isDismissible={ false }>
				{ __(
					'This event has a schedule the editor can\'t show as one pattern, so it can\'t be changed here.',
					'gatherpress',
				) }
			</Notice>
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
	const selectedChoice = pattern ? matchingChoice( choices, pattern ) : null;
	// A started series' pattern can pick a day the change date doesn't offer; it stays a choice.
	const monthlyOptions = [
		...( null === selectedChoice ? [ { value: 'current', label: monthlyLabel( pattern ) } ] : [] ),
		...choices,
	].map( ( { value, label } ) => ( { value, label } ) );
	const showScheduled = saved?.scheduled && ! ( isEdited && null === edited?.scheduled );

	return (
		<VStack spacing={ 4 }>
			{ started && (
				<Text variant="muted">
					{ __(
						'Changes apply from a later date, and earlier dates stay as they were.',
						'gatherpress',
					) }
				</Text>
			) }
			{ saved?.ended && ! isEdited && (
				<Text variant="muted">
					{ sprintf(
						/* translators: %s: A date. */
						__( 'This series ended on %s.', 'gatherpress' ),
						formatDate( saved.pattern.ends_on ),
					) }
				</Text>
			) }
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
				onChange={ ( frequency ) =>
					// The event's own date gives a new pattern's day, even on a started series, which keeps
					// the time and length chosen for the change. A draft keeps its other times of day.
					update(
						frequency
							? {
								...defaultPattern( frequency, dateTimeStart ),
								...( ! started && 1 < ( pattern?.times?.length ?? 0 ) ? { times: pattern.times } : {} ),
								...( started && pattern ? { times: pattern.times, duration: pattern.duration } : {} ),
							}
							: null,
					)
				}
				__next40pxDefaultSize
			/>
			{ pattern && (
				<>
					<NumberControl
						label={ intervalLabel( pattern.frequency ) }
						min={ 1 }
						max={ 1000 }
						value={ pattern.interval }
						suffix={
							<InputControlSuffixWrapper>
								{ intervalSuffix( pattern.frequency, pattern.interval ) }
							</InputControlSuffixWrapper>
						}
						onChange={ ( value ) =>
							change( {
								interval: Math.min( 1000, Math.max( 1, parseInt( value, 10 ) || 1 ) ),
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
								{ WEEKDAYS.map( ( code ) => {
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
													weekdays: WEEKDAYS.filter( ( day ) =>
														day === code ? ! isOn : pattern.weekdays.includes( day ),
													),
												} );
											} }
										/>
									);
								} ) }
							</HStack>
							<Text id={ `${ weekdaysId }__help` } variant="muted">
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
					{ started && (
						<>
							<DateField
								label={ __( 'Changes apply from', 'gatherpress' ) }
								value={ from }
								min={ tomorrow }
								onChange={ ( value ) =>
									update( pattern, { from: value >= tomorrow ? value : tomorrow } )
								}
							/>
							{ ! isAllDay && (
								<HStack spacing={ 2 } alignment="top">
									<TextControl
										type="time"
										label={ __( 'Time from then on', 'gatherpress' ) }
										value={ pattern.times?.[ 0 ] ?? '' }
										onChange={ ( value ) => change( value ? { times: [ value, ...otherTimes ] } : {} ) }
										__next40pxDefaultSize
									/>
									<NumberControl
										label={ __( 'Length in minutes', 'gatherpress' ) }
										min={ 0 }
										max={ 527040 }
										value={ pattern.duration ?? '' }
										onChange={ ( value ) =>
											change( {
												duration: Math.min( 527040, Math.max( 0, parseInt( value, 10 ) || 0 ) ),
											} )
										}
										__next40pxDefaultSize
									/>
								</HStack>
							) }
						</>
					) }
					{ ! isAllDay && firstTime && (
						<LaterTimes
							first={ firstTime }
							later={ otherTimes }
							error={ timesValid ? '' : timesError }
							onChange={ ( later ) => change( { times: [ firstTime, ...later ] } ) }
						/>
					) }
				</>
			) }
			<Text weight={ 500 } aria-live="polite">
				{ summarize( pattern ) }
			</Text>
			<Preview value={ previewValue( { isEdited, edited, datesEdited, followed, endTooEarly } ) } />
			{ showScheduled && (
				<VStack spacing={ 1 }>
					<Text variant="muted">
						{ sprintf(
							/* translators: 1: A date. 2: A repeating pattern, such as "Every week on Monday." */
							__( 'From %1$s: %2$s', 'gatherpress' ),
							formatDate( saved.scheduled.starts_on ),
							summarize( editablePattern( saved.scheduled ) ),
						) }
					</Text>
					<Button
						variant="link"
						isDestructive
						onClick={ () => {
							update( pattern ?? editablePattern( saved.pattern ), { cancel: true } );
							// This button goes with the change, so focus moves to a control that stays.
							repeatsRef.current?.focus();
							speak( __( 'Scheduled change canceled. Save the event to apply it.', 'gatherpress' ) );
						} }
					>
						{ __( 'Cancel this scheduled change', 'gatherpress' ) }
					</Button>
				</VStack>
			) }
		</VStack>
	);
};

export default RepeatSchedule;
