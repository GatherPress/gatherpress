/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { ComboboxControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

/**
 * The occurrence a repeating event's row shows, which opens into a search of all its occurrences.
 *
 * It reads as text until it's used: a button that swaps to the search field,
 * and back once an occurrence is picked, Escape is pressed or focus leaves. Typing searches the occurrences on the
 * server, past and to come, so a long series doesn't load every occurrence. Opening the field offers the occurrences
 * around the one shown. Picking one shows it in the row, and the field goes back to the earlier occurrence if that
 * fails.
 *
 * @since TBD
 *
 * @param {Object}      props         Component props.
 * @param {number}      props.postId  The event's post ID.
 * @param {string}      props.title   The event's title.
 * @param {Object}      props.initial The occurrence the row was rendered for, as `{ value, label }`.
 * @param {Object|null} props.restore An occurrence to show instead, picked before the row was rendered again.
 * @param {Function}    props.onShow  Shows an occurrence in the row. Takes the occurrence, and returns a promise.
 *
 * @return {JSX.Element} The field.
 */
export default function RowOccurrence( { postId, title, initial, restore = null, onShow } ) {
	const [ selected, setSelected ] = useState( initial );
	const [ occurrences, setOccurrences ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ isEditing, setIsEditing ] = useState( false );
	const wrapper = useRef( null );
	// Whether focus goes back to the button, as it does unless it left for something else.
	const returnFocus = useRef( false );
	// The occurrence the row shows, to go back to, and the latest search and pick, so an earlier answer is ignored.
	const shown = useRef( initial );
	const latestSearch = useRef( 0 );
	const latestPick = useRef( 0 );

	// Kept between renders, since a new callback would cancel the search being typed.
	const find = useCallback( ( search ) => {
		const request = ++latestSearch.current;

		setIsLoading( true );

		apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/row-occurrences', {
				post_id: postId,
				recurrence_id: shown.current.value,
				search,
			} ),
		} )
			.then( ( response ) => {
				if ( request === latestSearch.current ) {
					setOccurrences( response.occurrences );
					setError( '' );
				}
			} )
			.catch( () => {
				if ( request === latestSearch.current ) {
					setError( __( 'The occurrences could not be loaded.', 'gatherpress' ) );
				}
			} )
			.finally( () => {
				if ( request === latestSearch.current ) {
					setIsLoading( false );
				}
			} );
	}, [ postId ] );

	const findSoon = useDebounce( find, 300 );

	const onSearch = ( search ) => {
		if ( search ) {
			findSoon( search );
		} else {
			// The field was opened or cleared, so there is no typing to wait for.
			findSoon.cancel();
			find( '' );
		}
	};

	const close = ( focusButton ) => {
		findSoon.cancel();
		returnFocus.current = focusButton;
		setIsEditing( false );
	};

	const pick = ( occurrence ) => {
		const request = ++latestPick.current;

		setSelected( occurrence );
		setError( '' );

		onShow( occurrence, () => request === latestPick.current )
			.then( () => {
				if ( request === latestPick.current ) {
					shown.current = occurrence;
				}
			} )
			.catch( () => {
				if ( request === latestPick.current ) {
					setSelected( shown.current );
					setError( __( 'The occurrence could not be shown.', 'gatherpress' ) );
				}
			} );
	};

	// Focus the field as it opens, which also reads its occurrences, and the button as it closes.
	useEffect( () => {
		if ( isEditing ) {
			wrapper.current.querySelector( 'input' ).focus();
		} else if ( returnFocus.current ) {
			returnFocus.current = false;
			wrapper.current.querySelector( 'button' ).focus();
		}
	}, [ isEditing ] );

	useEffect( () => {
		if ( restore ) {
			pick( restore );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- Once, as the row is rendered again.
	}, [] );

	// The chosen occurrence stays an option while a search doesn't find it, so the field still shows it. It is the same
	// object either way, which is how the list keeps it highlighted as the occurrences around it load.
	const options = occurrences.some( ( occurrence ) => occurrence.value === selected.value )
		? occurrences.map( ( occurrence ) => ( occurrence.value === selected.value ? selected : occurrence ) )
		: [ selected, ...occurrences ];

	return (
		<div ref={ wrapper }>
			{ isEditing ? (
				// The field inside is what's interactive. This only hears its keys and focus on their way up.
				// eslint-disable-next-line jsx-a11y/no-static-element-interactions
				<div
					className="gatherpress-row-occurrence__field"
					onKeyDown={ ( event ) => {
						if ( 'Escape' === event.key ) {
							close( true );
						}
					} }
					onBlur={ ( event ) => {
						if ( ! event.currentTarget.contains( event.relatedTarget ) ) {
							close( false );
						}
					} }
				>
					<ComboboxControl
						__next40pxDefaultSize
						label={ sprintf(
							/* translators: %s: Event title. */
							__( 'Occurrence shown for %s', 'gatherpress' ),
							title,
						) }
						hideLabelFromVision
						allowReset={ false }
						options={ options }
						value={ selected.value }
						isLoading={ isLoading }
						onFilterValueChange={ onSearch }
						onChange={ ( value ) => {
							const occurrence = options.find( ( option ) => option.value === value );

							close( true );

							if ( occurrence && value !== selected.value ) {
								pick( occurrence );
							}
						} }
					/>
				</div>
			) : (
				<button
					type="button"
					className="button-link gatherpress-row-occurrence__button"
					onClick={ () => setIsEditing( true ) }
				>
					{ `${ selected.label } ` }
					<span className="screen-reader-text">
						{ sprintf(
							/* translators: %s: Event title. Read after the occurrence shown. */
							__( '(change the occurrence shown for %s)', 'gatherpress' ),
							title,
						) }
					</span>
				</button>
			) }
			{ error && (
				<p className="gatherpress-row-occurrence__error" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}
