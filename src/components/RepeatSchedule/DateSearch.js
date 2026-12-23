/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	ComboboxControl,
	Notice,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { usePostTypeLabel } from '../../helpers/editor';
import { REPEAT_FIELD } from '../../helpers/repeat';

/**
 * A search of a saved repeating event's dates to come, to open one of them in the editor.
 *
 * Typing searches the dates on the server, so a long series doesn't load
 * every date. Without a search, the next dates are offered. The results
 * are read again after a save changes the schedule, and the old ones
 * cleared, so a date the save removed can't be picked.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The search, for a saved repeating event.
 */
const DateSearch = () => {
	const { postId, saved, status } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			postId: editor.getCurrentPostId(),
			saved: editor.getCurrentPostAttribute( REPEAT_FIELD ),
			status: editor.getCurrentPostAttribute( 'status' ),
		};
	}, [] );
	const singular = usePostTypeLabel( 'singular_name', null, __( 'Event', 'gatherpress' ) );
	const [ search, setSearch ] = useState( '' );
	const [ dates, setDates ] = useState( [] );
	const [ selected, setSelected ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const onSearch = useDebounce( setSearch, 300 );
	const isRepeating = Boolean( saved?.pattern ) && 'auto-draft' !== status;

	// A save that changes the schedule may drop the chosen date, and any listed one, even if they can't be read again.
	useEffect( () => {
		setSelected( null );
		setDates( [] );
	}, [ saved ] );

	useEffect( () => {
		if ( ! isRepeating ) {
			return undefined;
		}

		let isCurrent = true;

		setIsLoading( true );
		setFailed( false );

		apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/dates', { post_id: postId, search } ),
		} )
			.then( ( response ) => {
				if ( isCurrent ) {
					setDates( response.dates );
				}
			} )
			.catch( () => {
				if ( isCurrent ) {
					setFailed( true );
				}
			} )
			.finally( () => {
				if ( isCurrent ) {
					setIsLoading( false );
				}
			} );

		return () => {
			isCurrent = false;
		};
	}, [ isRepeating, postId, search, saved ] );

	if ( ! isRepeating ) {
		return null;
	}

	// The chosen date stays an option while a later search doesn't find it, so the field still shows it.
	const offered = selected && ! dates.some( ( date ) => date.recurrence_id === selected.recurrence_id )
		? [ selected, ...dates ]
		: dates;
	// A date with its own details says so, and whether they're published or still a draft.
	const suffixes = {
		publish: __( '(edited)', 'gatherpress' ),
		draft: __( '(draft)', 'gatherpress' ),
	};
	const options = offered.map( ( date ) => {
		const suffix = date.is_canceled ? __( '(canceled)', 'gatherpress' ) : suffixes[ date.override ];

		return {
			value: date.recurrence_id,
			label: suffix ? `${ date.date } ${ suffix }` : date.date,
		};
	} );

	return (
		<VStack spacing={ 2 } className="gatherpress-repeat-schedule-dates">
			<ComboboxControl
				__next40pxDefaultSize
				label={ __( 'Edit one date', 'gatherpress' ) }
				help={ sprintf(
					/* translators: %s: Singular post type label, e.g. "event". */
					__(
						'Give one date its own title, description, image, venue or RSVP settings, or cancel it. The other dates follow the %s.',
						'gatherpress',
					),
					singular.toLowerCase(),
				) }
				placeholder={ __( 'Search the dates to come', 'gatherpress' ) }
				options={ options }
				value={ selected?.recurrence_id ?? null }
				isLoading={ isLoading }
				onFilterValueChange={ onSearch }
				onChange={ ( value ) =>
					setSelected( offered.find( ( date ) => date.recurrence_id === value ) ?? null )
				}
			/>
			{ failed && (
				<Notice status="error" isDismissible={ false }>
					{ __( 'The dates could not be loaded.', 'gatherpress' ) }
				</Notice>
			) }
			<Button
				variant="secondary"
				href={ selected?.edit_link }
				disabled={ ! selected }
				accessibleWhenDisabled
			>
				{ __( 'Edit date', 'gatherpress' ) }
			</Button>
		</VStack>
	);
};

export default DateSearch;
