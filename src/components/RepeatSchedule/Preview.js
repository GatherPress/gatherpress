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

/**
 * How long the preview waits after the last edit before it asks the server, in milliseconds.
 *
 * @since TBD
 *
 * @type {number}
 */
export const PREVIEW_DELAY = 400;

/**
 * A date's label, with how many RSVPs it has when it has any.
 *
 * @since TBD
 *
 * @param {Object} date       A date from the preview.
 * @param {string} date.label The date, as people read it.
 * @param {number} date.rsvps How many RSVPs it has.
 *
 * @return {string} Such as "December 18, 2026 7:00 pm (3 RSVPs)".
 */
export const dateWithRsvps = ( { label, rsvps } ) =>
	rsvps
		? sprintf(
			/* translators: 1: A date. 2: How many RSVPs it has, such as "3 RSVPs". */
			__( '%1$s (%2$s)', 'gatherpress' ),
			label,
			sprintf(
				/* translators: %d: A number of RSVPs. */
				_n( '%d RSVP', '%d RSVPs', rsvps, 'gatherpress' ),
				rsvps,
			),
		)
		: label;

/**
 * How far the preview compared, when it couldn't compare every date.
 *
 * @since TBD
 *
 * @param {string|null|undefined} through The last date compared, or nothing when every date was.
 *
 * @return {string} Such as "This preview covers dates through December 18, 2031.", or nothing.
 */
export const coverage = ( through ) =>
	through
		? sprintf(
			/* translators: %s: A date. */
			__( 'This preview covers dates through %s.', 'gatherpress' ),
			through,
		)
		: '';

/**
 * Whether saving a change would keep every date the preview compared.
 *
 * @since TBD
 *
 * @param {string|null|undefined} through The last date compared, or nothing when every date was.
 *
 * @return {string} Such as "Saving this change keeps every upcoming date.".
 */
const keepsEveryDate = ( through ) =>
	through
		? sprintf(
			/* translators: %s: A date. */
			__( 'Saving this change keeps every date through %s.', 'gatherpress' ),
			through,
		)
		: __( 'Saving this change keeps every upcoming date.', 'gatherpress' );

/**
 * What saving a change would do, for a screen reader to announce.
 *
 * @since TBD
 *
 * @param {Object}      changes         The preview's groups.
 * @param {Object}      changes.removed The removed dates, with their `total`.
 * @param {Object}      changes.moved   The moved dates, with their `total`.
 * @param {Object}      changes.added   The added dates, with their `total`.
 * @param {string|null} changes.through The last date compared, or null when every date was.
 *
 * @return {string} Such as "Saving this change removes 2 dates, moves 1 date and adds 1 date.".
 */
export const changeSummary = ( { removed, moved, added, through } ) => {
	const removes = removed?.total ?? 0;
	const moves = moved?.total ?? 0;
	const adds = added?.total ?? 0;

	if ( ! removes && ! moves && ! adds ) {
		return keepsEveryDate( through );
	}

	const summary = sprintf(
		/* translators: 1: Removed dates, such as "2 dates". 2: Moved dates. 3: Added dates. */
		__( 'Saving this change removes %1$s, moves %2$s and adds %3$s.', 'gatherpress' ),
		/* translators: %d: A number of dates. */
		sprintf( _n( '%d date', '%d dates', removes, 'gatherpress' ), removes ),
		/* translators: %d: A number of dates. */
		sprintf( _n( '%d date', '%d dates', moves, 'gatherpress' ), moves ),
		/* translators: %d: A number of dates. */
		sprintf( _n( '%d date', '%d dates', adds, 'gatherpress' ), adds ),
	);

	return through ? `${ summary } ${ coverage( through ) }` : summary;
};

/**
 * One kind of date the change affects, as a heading and a list.
 *
 * @since TBD
 *
 * @param {Object}   props            Component props.
 * @param {string}   props.title      The heading.
 * @param {Object}   props.group      The group, with its `total` and listed `dates`.
 * @param {Function} props.renderDate Gives a listed date's text.
 * @param {Function} props.isFlagged  Whether a listed date is flagged, given the date.
 *
 * @return {JSX.Element|null} The group, or nothing when it has no dates.
 */
const DateGroup = ( { title, group, renderDate, isFlagged } ) => {
	if ( ! group?.total ) {
		return null;
	}

	const more = group.total - group.dates.length;

	return (
		<VStack spacing={ 1 }>
			<Text weight={ 500 }>{ title }</Text>
			<ul aria-label={ title }>
				{ group.dates.map( ( date ) => (
					<li key={ date.id ?? date.from.id }>
						<Text isDestructive={ isFlagged( date ) }>{ renderDate( date ) }</Text>
					</li>
				) ) }
			</ul>
			{ 0 < more && (
				<Text variant="muted">
					{ sprintf(
						/* translators: %d: How many more dates there are. */
						_n( 'And %d more date.', 'And %d more dates.', more, 'gatherpress' ),
						more,
					) }
				</Text>
			) }
		</VStack>
	);
};

/**
 * The dates an unsaved schedule change would add, remove and move.
 *
 * Asks the server, which plans the change as a save does, so the list
 * matches what saving would do. A moved date is one whose RSVPs follow it
 * to its new date. A removed date's RSVPs stay with a date the series no
 * longer has, so a removed date with RSVPs is flagged.
 *
 * @since TBD
 *
 * @param {Object}      props       Component props.
 * @param {Object|null} props.value The `gatherpress_repeat` value a save would send, or null to show nothing.
 *
 * @return {JSX.Element|null} The preview, or nothing without a change to preview.
 */
const Preview = ( { value } ) => {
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
						speak( changeSummary( changes ) );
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
	const flagged = removed?.dates?.some( ( date ) => date.rsvps );
	const changed = removed?.total || moved?.total || added?.total;

	return (
		<VStack spacing={ 3 } aria-busy={ pending }>
			{ updating }
			{ changed ? (
				<Text variant="muted">{ __( 'Saving this change will:', 'gatherpress' ) }</Text>
			) : (
				<Text variant="muted">{ keepsEveryDate( through ) }</Text>
			) }
			{ changed && through ? <Text variant="muted">{ coverage( through ) }</Text> : null }
			{ flagged && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Some removed dates have RSVPs. They stay with dates the series no longer has.',
						'gatherpress',
					) }
				</Notice>
			) }
			<DateGroup
				title={ __( 'Remove these dates', 'gatherpress' ) }
				group={ removed }
				renderDate={ dateWithRsvps }
				isFlagged={ ( date ) => Boolean( date.rsvps ) }
			/>
			<DateGroup
				title={ __( 'Move these dates, with their RSVPs', 'gatherpress' ) }
				group={ moved }
				renderDate={ ( date ) =>
					sprintf(
						/* translators: 1: A date and its RSVPs. 2: The date it moves to. */
						__( '%1$s to %2$s', 'gatherpress' ),
						dateWithRsvps( date.from ),
						date.to.label,
					)
				}
				isFlagged={ () => false }
			/>
			<DateGroup
				title={ __( 'Add these dates', 'gatherpress' ) }
				group={ added }
				renderDate={ ( date ) => date.label }
				isFlagged={ () => false }
			/>
		</VStack>
	);
};

export default Preview;
