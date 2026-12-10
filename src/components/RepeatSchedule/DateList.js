/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Notice,
	Spinner,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalText as Text,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { REPEAT_FIELD } from '../../helpers/repeat';

/**
 * The dates to come of a saved repeating event, each with a link that edits just that date.
 *
 * Read from the server, so it lists the saved schedule's dates. It reads
 * them again after each save that changes the schedule.
 *
 * @since TBD
 *
 * @return {JSX.Element|null} The list, for a saved repeating event.
 */
const DateList = () => {
	const { postId, saved, status } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );

		return {
			postId: editor.getCurrentPostId(),
			saved: editor.getCurrentPostAttribute( REPEAT_FIELD ),
			status: editor.getCurrentPostAttribute( 'status' ),
		};
	}, [] );
	const [ dates, setDates ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ more, setMore ] = useState( false );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const isRepeating = Boolean( saved?.pattern ) && 'auto-draft' !== status;

	// A save that changes the schedule starts the list again from its first page.
	useEffect( () => {
		setDates( [] );
		setPage( 1 );
	}, [ saved ] );

	useEffect( () => {
		if ( ! isRepeating ) {
			return undefined;
		}

		let isCurrent = true;

		setIsLoading( true );
		setFailed( false );

		apiFetch( {
			path: addQueryArgs( '/gatherpress/v1/event/dates', { post_id: postId, page } ),
		} )
			.then( ( response ) => {
				if ( isCurrent ) {
					setDates( ( shown ) => ( 1 === page ? response.dates : [ ...shown, ...response.dates ] ) );
					setMore( response.more );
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
	}, [ isRepeating, postId, page, saved ] );

	if ( ! isRepeating ) {
		return null;
	}

	return (
		<VStack spacing={ 2 } className="gatherpress-repeat-schedule-dates">
			<Text weight={ 500 }>{ __( 'Dates', 'gatherpress' ) }</Text>
			<Text variant="muted">
				{ __(
					'Edit one date to give it its own title, description or image. The other dates keep the event\'s.',
					'gatherpress',
				) }
			</Text>
			{ failed && (
				<Notice status="error" isDismissible={ false }>
					{ __( 'The dates could not be loaded.', 'gatherpress' ) }
				</Notice>
			) }
			{ ! isLoading && ! failed && 0 === dates.length && (
				<Text variant="muted">{ __( 'No dates to come.', 'gatherpress' ) }</Text>
			) }
			{ 0 < dates.length && (
				<VStack as="ul" spacing={ 1 } className="gatherpress-repeat-schedule-dates__list">
					{ dates.map( ( date ) => (
						<li key={ date.recurrence_id }>
							<HStack justify="space-between" alignment="center">
								<span>
									{ date.date }
									{ date.has_override && (
										<Text variant="muted">
											{ ' ' }
											{ __( '(edited)', 'gatherpress' ) }
										</Text>
									) }
								</span>
								<Button
									variant="link"
									href={ date.edit_link }
									label={ sprintf(
										/* translators: %s: A date. */
										__( 'Edit %s', 'gatherpress' ),
										date.date,
									) }
									showTooltip={ false }
								>
									{ __( 'Edit', 'gatherpress' ) }
								</Button>
							</HStack>
						</li>
					) ) }
				</VStack>
			) }
			{ isLoading && <Spinner /> }
			{ more && ! isLoading && (
				<Button variant="secondary" onClick={ () => setPage( page + 1 ) }>
					{ __( 'Show more dates', 'gatherpress' ) }
				</Button>
			) }
		</VStack>
	);
};

export default DateList;
