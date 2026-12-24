/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	BaseControl,
	Button,
	ComboboxControl,
	Notice,
	VisuallyHidden,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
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
 * The ID of the description, which the group is described by.
 *
 * @since TBD
 *
 * @type {string}
 */
const DESCRIPTION_ID = 'gatherpress-repeat-schedule-occurrences-description';

/**
 * Half the panel's width each, so the buttons line up with the search above them.
 *
 * @since TBD
 *
 * @type {Object}
 */
const BUTTON_STYLE = { flex: 1, justifyContent: 'center' };

/**
 * A search of a saved repeating event's occurrences to come, to edit or view one of them.
 *
 * Typing searches the occurrences on the server, so a long series doesn't load
 * every occurrence. Without a search, the next occurrences are offered. The results
 * are read again after a save changes the schedule, and the old ones
 * cleared, so an occurrence the save removed can't be picked.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The search, for a saved repeating event.
 */
const OccurrenceSearch = () => {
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
	const [ occurrences, setOccurrences ] = useState( [] );
	const [ selected, setSelected ] = useState( null );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const onSearch = useDebounce( setSearch, 300 );
	const isRepeating = Boolean( saved?.pattern ) && 'auto-draft' !== status;

	// A save that changes the schedule may drop the chosen occurrence, and any listed one, even if they can't be read
	// again.
	useEffect( () => {
		setSelected( null );
		setOccurrences( [] );
	}, [ saved ] );

	useEffect( () => {
		if ( ! isRepeating ) {
			return undefined;
		}

		let isCurrent = true;

		setIsLoading( true );
		setFailed( false );

		apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/occurrences', { post_id: postId, search } ),
		} )
			.then( ( response ) => {
				if ( isCurrent ) {
					setOccurrences( response.occurrences );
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

	// The chosen occurrence stays an option while a later search doesn't find it, so the field still shows it.
	const offered = selected && ! occurrences.some( ( occurrence ) => occurrence.recurrence_id === selected.recurrence_id )
		? [ selected, ...occurrences ]
		: occurrences;
	// An occurrence with its own status shows it. One with other details of its own says so, and whether they're
	// published or still a draft.
	const suffixes = {
		publish: __( '(edited)', 'gatherpress' ),
		draft: __( '(draft)', 'gatherpress' ),
	};
	const options = offered.map( ( occurrence ) => {
		const suffix = occurrence.status_label
			? `(${ occurrence.status_label })`
			: suffixes[ occurrence.override ];

		return {
			value: occurrence.recurrence_id,
			label: suffix ? `${ occurrence.date } ${ suffix }` : occurrence.date,
		};
	} );

	return (
		<VStack
			as="fieldset"
			spacing={ 4 }
			className="gatherpress-repeat-schedule-occurrences"
			aria-describedby={ DESCRIPTION_ID }
			style={ { border: 0, margin: 0, padding: 0 } }
		>
			<BaseControl.VisualLabel as="legend">
				{ __( 'Edit an occurrence', 'gatherpress' ) }
			</BaseControl.VisualLabel>
			<Text id={ DESCRIPTION_ID } as="p" variant="muted" size={ 12 } lineHeight={ 1.5 }>
				{ sprintf(
					/* translators: %s: Singular post type label, e.g. "event". */
					__(
						'Give one occurrence its own title, description, image, venue, status or RSVP settings. The other occurrences follow the %s.',
						'gatherpress',
					),
					singular.toLowerCase(),
				) }
			</Text>
			<VStack spacing={ 2 }>
				<ComboboxControl
					__next40pxDefaultSize
					label={ __( 'Search upcoming occurrences', 'gatherpress' ) }
					hideLabelFromVision
					placeholder={ __( 'Search upcoming occurrences', 'gatherpress' ) }
					options={ options }
					value={ selected?.recurrence_id ?? null }
					isLoading={ isLoading }
					onFilterValueChange={ onSearch }
					onChange={ ( value ) =>
						setSelected( offered.find( ( occurrence ) => occurrence.recurrence_id === value ) ?? null )
					}
				/>
				{ failed && (
					<Notice status="error" isDismissible={ false }>
						{ __( 'The occurrences could not be loaded.', 'gatherpress' ) }
					</Notice>
				) }
				<HStack spacing={ 2 }>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						style={ BUTTON_STYLE }
						href={ selected?.edit_link }
						disabled={ ! selected }
						accessibleWhenDisabled
					>
						{ __( 'Edit', 'gatherpress' ) }
					</Button>
					{ /* In a new tab, so unsaved changes to the event stay open. */ }
					<Button
						__next40pxDefaultSize
						variant="secondary"
						style={ BUTTON_STYLE }
						href={ selected?.url }
						target="_blank"
						disabled={ ! selected }
						accessibleWhenDisabled
					>
						{ __( 'View', 'gatherpress' ) }{ ' ' }
						<VisuallyHidden>{ __( '(opens in a new tab)', 'gatherpress' ) }</VisuallyHidden>
					</Button>
				</HStack>
			</VStack>
		</VStack>
	);
};

export default OccurrenceSearch;
