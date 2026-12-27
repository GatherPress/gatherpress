/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Notice,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { EVENT_REST_API } from '../../helpers/namespace';
import RsvpChoices, { choiceFor, occurrenceWithRsvps } from './RsvpChoices';

/**
 * How long the preview waits after the last edit before it asks the server, in milliseconds.
 *
 * @since TBD
 *
 * @type {number}
 */
export const PREVIEW_DELAY = 400;

/**
 * How far the preview compared, when it couldn't compare every occurrence.
 *
 * @since TBD
 *
 * @param {string|null|undefined} through The last occurrence compared, or nothing when every occurrence was.
 *
 * @return {string} Such as "This preview covers occurrences through December 18, 2027.", or nothing.
 */
export const coverage = ( through ) =>
	through
		? sprintf(
			/* translators: %s: A date. */
			__( 'This preview covers occurrences through %s.', 'gatherpress' ),
			through,
		)
		: '';

/**
 * Whether saving a change would keep every occurrence the preview compared.
 *
 * @since TBD
 *
 * @param {string|null|undefined} through The last occurrence compared, or nothing when every occurrence was.
 *
 * @return {string} Such as "Saving this change keeps every upcoming occurrence.".
 */
const keepsEveryOccurrence = ( through ) =>
	through
		? sprintf(
			/* translators: %s: A date. */
			__( 'Saving this change keeps every occurrence through %s.', 'gatherpress' ),
			through,
		)
		: __( 'Saving this change keeps every upcoming occurrence.', 'gatherpress' );

/**
 * Whether anyone is emailed about a change, in words.
 *
 * @since TBD
 *
 * @param {Object}  changes          The preview's groups.
 * @param {boolean} changes.notifies Whether a save emails any attendee.
 *
 * @return {string} The sentence, or nothing when nobody is emailed.
 */
export const emailNote = ( { notifies } ) => notifies
	? __(
		'A few minutes after you save, people attending or on the waiting list get an email if their date is moved, removed or brought back.',
		'gatherpress',
	)
	: '';

/**
 * Why an occurrence is removed rather than moved, when the date it would move to has records of its own.
 *
 * @since TBD
 *
 * @param {Object}  changes         The preview's groups.
 * @param {boolean} changes.blocked Whether the change has such an occurrence.
 *
 * @return {string} The sentence, or nothing without one.
 */
export const blockedNote = ( { blocked } ) => blocked
	? __(
		'Some added dates were on the schedule before, and still have RSVPs, comments or edits of their own. The occurrences that would have moved to them are removed instead.',
		'gatherpress',
	)
	: '';

/**
 * What saving a change would do, for a screen reader to announce.
 *
 * @since TBD
 *
 * @param {Object}      changes         The preview's groups.
 * @param {Object}      changes.removed The removed occurrences, with their `total`.
 * @param {Object}      changes.moved   The moved occurrences, with their `total`.
 * @param {Object}      changes.added   The added occurrences, with their `total`.
 * @param {string|null} changes.through The last occurrence compared, or null when every occurrence was.
 *
 * @return {string} Such as "Saving this change removes 2 occurrences, moves 1 occurrence and adds 1 occurrence.".
 */
export const changeSummary = ( { removed, moved, added, through } ) => {
	const removes = removed?.total ?? 0;
	const moves = moved?.total ?? 0;
	const adds = added?.total ?? 0;

	if ( ! removes && ! moves && ! adds ) {
		return keepsEveryOccurrence( through );
	}

	const summary = sprintf(
		/* translators: 1: Removed occurrences, such as "2 occurrences". 2: Moved occurrences. 3: Added occurrences. */
		__( 'Saving this change removes %1$s, moves %2$s and adds %3$s.', 'gatherpress' ),
		/* translators: %d: A number of occurrences. */
		sprintf( _n( '%d occurrence', '%d occurrences', removes, 'gatherpress' ), removes ),
		/* translators: %d: A number of occurrences. */
		sprintf( _n( '%d occurrence', '%d occurrences', moves, 'gatherpress' ), moves ),
		/* translators: %d: A number of occurrences. */
		sprintf( _n( '%d occurrence', '%d occurrences', adds, 'gatherpress' ), adds ),
	);

	return through ? `${ summary } ${ coverage( through ) }` : summary;
};

/**
 * One kind of occurrence the change affects, as a heading and a list.
 *
 * @since TBD
 *
 * @param {Object}   props                  Component props.
 * @param {string}   props.title            The heading.
 * @param {Object}   props.group            The group, with its `total` and listed `occurrences`.
 * @param {Function} props.renderOccurrence Gives a listed occurrence's text.
 * @param {Function} props.isFlagged        Whether a listed occurrence is flagged, given the occurrence.
 *
 * @return {JSX.Element|null} The group, or nothing when it has no occurrences.
 */
const OccurrenceGroup = ( { title, group, renderOccurrence, isFlagged } ) => {
	if ( ! group?.total ) {
		return null;
	}

	const more = group.total - group.occurrences.length;

	return (
		<VStack spacing={ 1 }>
			<Text weight={ 500 }>{ title }</Text>
			<ul aria-label={ title }>
				{ group.occurrences.map( ( occurrence ) => (
					<li key={ occurrence.id ?? occurrence.from.id }>
						<Text isDestructive={ isFlagged( occurrence ) }>{ renderOccurrence( occurrence ) }</Text>
					</li>
				) ) }
			</ul>
			{ 0 < more && (
				<Text variant="muted">
					{ sprintf(
						/* translators: %d: How many more occurrences there are. */
						_n( 'And %d more occurrence.', 'And %d more occurrences.', more, 'gatherpress' ),
						more,
					) }
				</Text>
			) }
		</VStack>
	);
};

/**
 * The occurrences an unsaved schedule change would add, remove and move.
 *
 * Asks the server, which plans the change as a save does, so the list
 * matches what saving would do. A moved occurrence is one whose RSVPs follow it
 * to its new date. A removed occurrence's RSVPs stay with an occurrence the series no
 * longer has, unless the organizer chooses to move or cancel them, so a removed
 * occurrence with RSVPs is flagged.
 *
 * @since TBD
 *
 * @param {Object}      props          Component props.
 * @param {Object|null} props.value    The `gatherpress_repeat` value a save would send, without its RSVP choices,
 *                                     or null to show nothing.
 * @param {Object|null} props.choices  What happens to the RSVPs of removed occurrences, as the field's `rsvps`.
 * @param {Function}    props.onChoose Called with the changed choices.
 *
 * @return {JSX.Element|null} The preview, or nothing without a change to preview.
 */
const Preview = ( { value, choices, onChoose } ) => {
	const { postId, datetime, isAllDay } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const meta = editor.getEditedPostAttribute( 'meta' );

		return {
			postId: editor.getCurrentPostId(),
			datetime: meta?.gatherpress_datetime,
			isAllDay: Boolean( meta?.gatherpress_is_all_day ),
		};
	}, [] );
	const [ result, setResult ] = useState( null );
	// Whether the result shown is for an earlier edit, while the next one is on its way.
	const [ pending, setPending ] = useState( false );

	useEffect( () => {
		// The last result stays until the next one arrives, so the panel doesn't jump
		// and a warning that stays isn't announced again on every edit. It says it's out of date.
		if ( ! value ) {
			setResult( null );
			setPending( false );
			return;
		}

		setPending( true );

		// A response to an earlier edit is ignored.
		let current = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: `${ EVENT_REST_API }/repeat-preview`,
				method: 'POST',
				data: {
					post_id: postId,
					gatherpress_repeat: value,
					// The dates a save would send, so a changed first date counts too.
					meta: { gatherpress_datetime: datetime, gatherpress_is_all_day: isAllDay },
				},
			} )
				.then( ( changes ) => {
					if ( current ) {
						setResult( { changes } );
						setPending( false );
						speak(
							[ changeSummary( changes ), blockedNote( changes ), emailNote( changes ) ].filter( Boolean ).join( ' ' ),
						);
					}
				} )
				.catch( ( error ) => {
					if ( current ) {
						const message = error?.message ?? '';

						setResult( { error: message } );
						setPending( false );

						if ( message ) {
							speak( message );
						}
					}
				} );
		}, PREVIEW_DELAY );

		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ value, postId, datetime, isAllDay ] );

	if ( ! value ) {
		return null;
	}

	// The first answer has nothing before it to keep showing, so the panel says one is on its way.
	if ( ! result ) {
		return pending ? (
			<output>
				<Text variant="muted">{ __( 'Loading the preview.', 'gatherpress' ) }</Text>
			</output>
		) : null;
	}

	const updating = pending && (
		<Text variant="muted">
			{ __( 'Updating the preview. What follows is for the edit before.', 'gatherpress' ) }
		</Text>
	);

	if ( undefined !== result.error ) {
		// An error without a message shows nothing, so there is nothing for the note to say is out of date.
		return result.error || pending ? (
			<VStack spacing={ 3 } aria-busy={ pending }>
				{ result.error ? updating : <Text variant="muted">{ __( 'Updating the preview.', 'gatherpress' ) }</Text> }
				{ result.error && <Text variant="muted">{ result.error }</Text> }
			</VStack>
		) : null;
	}

	const { removed, moved, added, through } = result.changes;
	const movable = removed?.occurrences?.filter( ( { targets } ) => targets ) ?? [];
	// RSVPs that can't move, such as from people who aren't attending, stay whatever is chosen.
	const flagged = removed?.occurrences?.some(
		( { id, rsvps, targets, kept } ) =>
			rsvps && ( ! targets || kept || 'keep' === choiceFor( choices, id ) ),
	);
	const changed = removed?.total || moved?.total || added?.total;
	const note = emailNote( result.changes );
	const blocked = blockedNote( result.changes );

	return (
		<VStack spacing={ 3 } aria-busy={ pending }>
			{ updating }
			{ changed ? (
				<Text variant="muted">{ __( 'Saving this change will:', 'gatherpress' ) }</Text>
			) : (
				<Text variant="muted">{ keepsEveryOccurrence( through ) }</Text>
			) }
			{ changed && through ? <Text variant="muted">{ coverage( through ) }</Text> : null }
			{ flagged && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Some removed occurrences have RSVPs. They stay with occurrences the series no longer has.',
						'gatherpress',
					) }
				</Notice>
			) }
			{ blocked && <Text>{ blocked }</Text> }
			{ note && <Text>{ note }</Text> }
			<OccurrenceGroup
				title={ __( 'Remove these occurrences', 'gatherpress' ) }
				group={ removed }
				renderOccurrence={ occurrenceWithRsvps }
				isFlagged={ ( occurrence ) => Boolean( occurrence.rsvps ) }
			/>
			{ 0 < movable.length && (
				<RsvpChoices occurrences={ movable } choices={ choices } onChange={ onChoose } />
			) }
			<OccurrenceGroup
				title={ __( 'Move these occurrences, with their RSVPs', 'gatherpress' ) }
				group={ moved }
				renderOccurrence={ ( occurrence ) =>
					sprintf(
						/* translators: 1: The occurrence's date and its RSVPs. 2: The date it moves to. */
						__( '%1$s to %2$s', 'gatherpress' ),
						occurrenceWithRsvps( occurrence.from ),
						occurrence.to.label,
					)
				}
				isFlagged={ () => false }
			/>
			<OccurrenceGroup
				title={ __( 'Add these occurrences', 'gatherpress' ) }
				group={ added }
				renderOccurrence={ occurrenceWithRsvps }
				isFlagged={ () => false }
			/>
		</VStack>
	);
};

export default Preview;
