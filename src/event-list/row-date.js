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
 * The date a repeating event's row shows, which opens into a search of all its dates.
 *
 * It reads as text until it's used: a button that swaps to the search field,
 * and back once a date is picked, Escape is pressed or focus leaves. Typing searches the dates on the server, past and to come, so a long series
 * doesn't load every date. Opening the field offers the dates around the one
 * shown. Picking one shows it in the row, and the field goes back to the
 * earlier date if that fails.
 *
 * @since TBD
 *
 * @param {Object}      props         Component props.
 * @param {number}      props.postId  The event's post ID.
 * @param {string}      props.title   The event's title.
 * @param {Object}      props.initial The date the row was rendered for, as `{ value, label }`.
 * @param {Object|null} props.restore A date to show instead, picked before the row was rendered again.
 * @param {Function}    props.onShow  Shows a date in the row. Takes the date, and returns a promise.
 *
 * @return {JSX.Element} The field.
 */
export default function RowDate( { postId, title, initial, restore = null, onShow } ) {
	const [ selected, setSelected ] = useState( initial );
	const [ dates, setDates ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ isEditing, setIsEditing ] = useState( false );
	const wrapper = useRef( null );
	// Whether focus goes back to the button, as it does unless it left for something else.
	const returnFocus = useRef( false );
	// The date the row shows, to go back to, and the latest search and pick, so an earlier answer is ignored.
	const shown = useRef( initial );
	const latestSearch = useRef( 0 );
	const latestPick = useRef( 0 );

	// Kept between renders, since a new callback would cancel the search being typed.
	const find = useCallback( ( search ) => {
		const request = ++latestSearch.current;

		setIsLoading( true );

		apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/row-dates', {
				post_id: postId,
				recurrence_id: shown.current.value,
				search,
			} ),
		} )
			.then( ( response ) => {
				if ( request === latestSearch.current ) {
					setDates( response.dates );
					setError( '' );
				}
			} )
			.catch( () => {
				if ( request === latestSearch.current ) {
					setError( __( 'The dates could not be loaded.', 'gatherpress' ) );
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

	const pick = ( date ) => {
		const request = ++latestPick.current;

		setSelected( date );
		setError( '' );

		onShow( date, () => request === latestPick.current )
			.then( () => {
				if ( request === latestPick.current ) {
					shown.current = date;
				}
			} )
			.catch( () => {
				if ( request === latestPick.current ) {
					setSelected( shown.current );
					setError( __( 'The date could not be shown.', 'gatherpress' ) );
				}
			} );
	};

	// Focus the field as it opens, which also reads its dates, and the button as it closes.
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

	// The chosen date stays an option while a search doesn't find it, so the field still shows it. It is the same
	// object either way, which is how the list keeps it highlighted as the dates around it load.
	const options = dates.some( ( date ) => date.value === selected.value )
		? dates.map( ( date ) => ( date.value === selected.value ? selected : date ) )
		: [ selected, ...dates ];

	return (
		<div ref={ wrapper }>
			{ isEditing ? (
				// The field inside is what's interactive. This only hears its keys and focus on their way up.
				// eslint-disable-next-line jsx-a11y/no-static-element-interactions
				<div
					className="gatherpress-row-date__field"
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
							__( 'Date shown for %s', 'gatherpress' ),
							title,
						) }
						hideLabelFromVision
						allowReset={ false }
						options={ options }
						value={ selected.value }
						isLoading={ isLoading }
						onFilterValueChange={ onSearch }
						onChange={ ( value ) => {
							const date = options.find( ( option ) => option.value === value );

							close( true );

							if ( date && value !== selected.value ) {
								pick( date );
							}
						} }
					/>
				</div>
			) : (
				<button
					type="button"
					className="button-link gatherpress-row-date__button"
					onClick={ () => setIsEditing( true ) }
				>
					{ `${ selected.label } ` }
					<span className="screen-reader-text">
						{ sprintf(
							/* translators: %s: Event title. Read after the date shown. */
							__( '(change the date shown for %s)', 'gatherpress' ),
							title,
						) }
					</span>
				</button>
			) }
			{ error && (
				<p className="gatherpress-row-date__error" role="alert">
					{ error }
				</p>
			) }
		</div>
	);
}
