/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Spinner,
	Button,
	TextControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalHStack as HStack,
	useNavigator,
} from '@wordpress/components';
import { useRef, useState } from '@wordpress/element';
import { useSelect, useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { store as coreDataStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { usePostTypeLabel } from '../helpers/editor';
import { getOnlineEventTermId, getVenuePostType, getVenueTaxonomy, useVenueTaxonomyIds } from '../helpers/venue';
import { getEventPostType, isPostTypeSupporting } from '../helpers/event';
import { geocodeAddress } from '../helpers/geocoding';
import AddressAutocompleteField from './AddressAutocompleteField';

/**
 * Venue form component for creating or editing a venue.
 *
 * Renders a form with fields for venue name and address,
 * along with save and cancel buttons.
 *
 * @since 0.34.0
 *
 * @param {Object}   props                     Component props.
 * @param {string}   props.newTitleLabel       The label for the venue title.
 * @param {string}   props.title               The venue title.
 * @param {Function} props.onChangeTitle       Callback when title changes.
 * @param {string}   props.titleError          Error message for title validation.
 * @param {string}   props.address             The venue address.
 * @param {Function} props.onChangeAddress     Callback when address changes.
 * @param {boolean}  props.hasEdits            Whether the form has been edited.
 * @param {boolean}  props.hasValidationErrors Whether there are validation errors.
 * @param {Object}   props.lastError           The last error from saving.
 * @param {boolean}  props.isSaving            Whether the form is currently saving.
 * @param {Function} props.onCancel            Callback when cancel is clicked.
 * @param {Function} props.onSave              Callback when save is clicked.
 *
 * @return {JSX.Element} The venue form component.
 */
function VenueForm( {
	newTitleLabel,
	title,
	onChangeTitle,
	titleError,
	address,
	onChangeAddress,
	hasEdits,
	hasValidationErrors,
	lastError,
	isSaving,
	onCancel,
	onSave,
} ) {
	return (
		<>
			<div className="gatherpress-new-venue-form">
				<TextControl
					__next40pxDefaultSize
					label={ newTitleLabel }
					value={ title }
					onChange={ onChangeTitle }
					help={ titleError }
					className={ titleError ? 'has-error' : '' }
				/>
				<AddressAutocompleteField
					variant="settings"
					value={ address }
					onChange={ onChangeAddress }
					help={ __(
						'Address will be automatically geocoded for map display.',
						'gatherpress',
					) }
				/>
			</div>
			{ lastError ? (
				<div className="form-error">Error: { lastError.message }</div>
			) : (
				false
			) }
			<HStack justify="flex-start" style={ { marginTop: '1rem' } }>
				<Button
					onClick={ onSave }
					variant="primary"
					disabled={ ! hasEdits || hasValidationErrors || isSaving }
				>
					{ isSaving ? (
						<>
							<Spinner />
							{ __( 'Saving', 'gatherpress' ) }
						</>
					) : (
						__( 'Save', 'gatherpress' )
					) }
				</Button>
				<Button
					onClick={ onCancel }
					variant="tertiary"
					disabled={ isSaving }
				>
					{ __( 'Back', 'gatherpress' ) }
				</Button>
			</HStack>
		</>
	);
}

/**
 * Create venue form component with state management.
 *
 * Handles the complete workflow of creating a new venue post,
 * including geocoding the address and updating event relationships.
 *
 * @since 0.34.0
 *
 * @param {Object} props        Component props.
 * @param {string} props.search Initial search text to populate the title.
 *
 * @return {JSX.Element} The create venue form component.
 */
function CreateVenueForm( { search, ...props } ) {
	const [ title, setTitle ] = useState( search );
	const [ address, setAddress ] = useState( '' );
	const [ titleError, setTitleError ] = useState( '' );

	// Use context post type if provided, otherwise fall back to the editor's event post type.
	// This is necessary because CreateVenueForm can be rendered from slotfill.js without any props.
	// In one occurrence's editor, that's its repeating event's post type.
	const currentPostType = useSelect(
		( select ) =>
			props?.context?.postType ||
			getEventPostType( select ),
		[ props?.context?.postType ],
	);
	const venuePostType = getVenuePostType( currentPostType );
	const venueTaxonomy = getVenueTaxonomy( venuePostType );

	// Read the singular label so the input-label reflects what the post type
	// is actually called — a custom venue post type with
	// `singular_name => 'Location'` shows "Location name" without any
	// extra wiring (#1612).
	const singularLabel = usePostTypeLabel(
		'singular_name',
		venuePostType,
		__( 'Venue', 'gatherpress' ),
	);
	const newTitleLabel = sprintf(
		/* translators: %s: Singular post type label, e.g. "Venue". */
		__( '%s name', 'gatherpress' ),
		singularLabel,
	);

	const { lastError, isSaving: isSavingEntityRecord } = useSelect(
		( select ) => ( {
			lastError: select( coreDataStore ).getLastEntitySaveError(
				'postType',
				venuePostType,
			),
			isSaving: select( coreDataStore ).isSavingEntityRecord(
				'postType',
				venuePostType,
			),
		} ),
		[ venuePostType ],
	);

	// The venue post is created via a raw apiFetch() call rather than
	// saveEntityRecord(), so isSavingEntityRecord never reflects the
	// in-flight request. Track it locally so the Save button disables
	// and repeated clicks can't create duplicate venues. A ref is used
	// alongside the state because React batches state updates: clicks
	// fired synchronously (e.g. a rapid double-click) all run before a
	// re-render lands, so a state-only guard would still let every one
	// of them start the save flow.
	const [ isCreating, setIsCreating ] = useState( false );
	const isSavingRef = useRef( false );
	const isSaving = isSavingEntityRecord || isCreating;

	/**
	 * Validates the venue title.
	 *
	 * @param {string} value - The title value to validate.
	 *
	 * @return {string} Error message if validation fails, empty string if valid.
	 */
	const validateTitle = ( value ) => {
		if ( ! value || '' === value.trim() ) {
			return sprintf(
				/* translators: %s: Singular post type label, e.g. "Venue". */
				__( '%s name is required.', 'gatherpress' ),
				singularLabel,
			);
		}
		if ( 2 > value.trim().length ) {
			return sprintf(
				/* translators: %s: Singular post type label, e.g. "Venue". */
				__( '%s name must be at least 2 characters.', 'gatherpress' ),
				singularLabel,
			);
		}
		return '';
	};

	/**
	 * Handles title change with validation.
	 *
	 * @param {string} value - The new title value.
	 */
	const handleTitleChange = ( value ) => {
		setTitle( value );
		forgetCreatedVenue();
		const error = validateTitle( value );
		setTitleError( error );
	};

	const venueRestBase = useSelect(
		( select ) => {
			const venuePostTypeObj = select( 'core' ).getPostType( venuePostType );
			return venuePostTypeObj?.rest_base || venuePostType + 's';
		},
		[ venuePostType ],
	);

	const { editPost } = useDispatch( 'core/editor' );
	const updateVenueTaxonomyIds = ( newIds ) =>
		editPost( { [ venueTaxonomy ]: newIds } );

	// The post's venue terms, so a new venue keeps its online-event term.
	const venueTaxonomyIds = useVenueTaxonomyIds( venueTaxonomy, null );
	const onlineEventTermId = getOnlineEventTermId( venuePostType );

	// Why the last save failed, and the venue it created before failing, so a retry doesn't create another.
	const [ saveError, setSaveError ] = useState( null );
	const createdSlugRef = useRef( null );
	// Counts edits of the name and address, so a venue made from older ones isn't kept for a retry.
	const inputsRef = useRef( 0 );

	/**
	 * Forgets the venue a failed save created, since a changed venue is a new one.
	 *
	 * @since TBD
	 */
	const forgetCreatedVenue = () => {
		inputsRef.current += 1;
		createdSlugRef.current = null;
	};

	const { goTo } = useNavigator();

	/**
	 * Navigates back to the main venue selection screen.
	 */
	const navigateBack = () => {
		goTo( '/', { isBack: true } );
	};

	/**
	 * Updates the venue block attributes with the newly created venue post ID.
	 *
	 * @param {number} postId     The ID of the newly created venue post.
	 * @param {Object} blockProps Block props containing setAttributes function.
	 */
	const updateVenueDetailsBlockAttributes = ( postId, blockProps = null ) => {
		if ( 'undefined' !== typeof blockProps.setAttributes ) {
			const newAttributes = {
				...blockProps.attributes,
				selectedPostId: postId,
				selectedPostType: venuePostType,
			};
			blockProps.setAttributes( newAttributes );
		}
	};

	/**
	 * Creates a new venue post with the provided details.
	 *
	 * Uses the new individual meta fields architecture.
	 * Phone and website can be added later when editing the full venue post.
	 * Structured-address fields (city, state, postcode, etc.) are populated
	 * server-side by an async cron handler that fires when `gatherpress_address`
	 * changes — they don't need to be sent in this initial POST.
	 *
	 * @param {string} newTitle   - The title of the new venue.
	 * @param {string} newAddress - The address of the new venue.
	 * @param {string} latitude   - Latitude coordinate (from geocoding).
	 * @param {string} longitude  - Longitude coordinate (from geocoding).
	 *
	 * @return {Promise<Object>} A promise that resolves to the newly created venue post.
	 */
	const createNewVenuePost = async (
		newTitle,
		newAddress,
		latitude = '',
		longitude = '',
	) => {
		return apiFetch( {
			path: `/wp/v2/${ venueRestBase }`,
			method: 'POST',
			data: {
				title,
				status: 'publish', // 'draft' is the default
				meta: {
					gatherpress_address: newAddress,
					gatherpress_latitude: latitude,
					gatherpress_longitude: longitude,
				},
			},
		} );
	};

	/**
	 * Fetches the term based on the slug of the newly created venue post and updates the currently edited event with
	 * the venue taxonomy term.
	 *
	 * @param {string}   newPostSlug              The slug of the newly created venue post.
	 * @param {Function} wpUpdateVenueTaxonomyIds Callback to update the venue taxonomy of the currently edited event
	 *                                            with the given terms.
	 */
	const fetchTermAndUpdateEvent = async (
		newPostSlug,
		wpUpdateVenueTaxonomyIds,
	) => {
		const terms = await apiFetch( {
			path: `/wp/v2/${ venueTaxonomy }?slug=${ newPostSlug }`,
		} );

		if ( ! terms?.length ) {
			throw new Error(
				sprintf(
					/* translators: %s: Singular post type label, e.g. "Venue". */
					__( 'The new %s could not be assigned. Try again.', 'gatherpress' ),
					singularLabel,
				),
			);
		}

		const isOnline =
			!! onlineEventTermId &&
			( venueTaxonomyIds ?? [] ).some( ( id ) => String( id ) === String( onlineEventTermId ) );

		// Update the currently edited event with the venue taxonomy term, keeping it online if it is.
		wpUpdateVenueTaxonomyIds(
			isOnline ? [ terms[ 0 ].id, Number( onlineEventTermId ) ] : [ terms[ 0 ].id ],
		);
	};

	/**
	 * A functional component for the block editor that handles the complete process of
	 * creating a new venue post and updating the event post with the venue term.
	 */
	const updateVenueTermOnEventPost = async () => {
		const inputs = inputsRef.current;
		let slug = createdSlugRef.current;

		if ( ! slug ) {
			// Geocode the address to get lat/long coordinates.
			const { latitude, longitude } = await geocodeAddress( address );

			const newPost = await createNewVenuePost(
				title,
				address,
				latitude,
				longitude,
			);
			slug = '_' + newPost.slug;

			// Kept for a retry only while the name and address are still the ones it was made from.
			if ( inputs === inputsRef.current ) {
				createdSlugRef.current = slug;
			}
		}

		await fetchTermAndUpdateEvent( slug, updateVenueTaxonomyIds );
		createdSlugRef.current = null;
	};

	/**
	 * Updates the venue post on block attributes when saving from non-event context.
	 */
	const updateVenuePostOnBlockAttributes = async () => {
		try {
			// Geocode the address to get lat/long coordinates.
			const { latitude, longitude } = await geocodeAddress( address );

			const newPost = await createNewVenuePost(
				title,
				address,
				latitude,
				longitude,
			);
			updateVenueDetailsBlockAttributes( newPost.id, props );
		} catch ( error ) {
			// eslint-disable-next-line no-console
			console.error(
				'Error in the updateVenuePostOnBlockAttributes process:',
				error,
			);
		}
	};

	/**
	 * Function to handle the save action for the venue form.
	 * This function is called when the save button is clicked.
	 */
	const saveBogus = async () => {
		if ( isSavingRef.current ) {
			return;
		}
		isSavingRef.current = true;
		setIsCreating( true );
		setSaveError( null );
		try {
			// The post being edited, or in one occurrence's editor its event, takes the venue as a term.
			if ( isPostTypeSupporting( 'gatherpress-venue', getEventPostType() ) ) {
				// This should only run for the VenueTermsCombobox.
				await updateVenueTermOnEventPost();
			} else {
				// This should only run for the VenuePostsCombobox.
				await updateVenuePostOnBlockAttributes();
			}
			// In both cases, go home.
			navigateBack();
		} catch ( error ) {
			// Stay on the form, showing why.
			setSaveError( error );
		} finally {
			isSavingRef.current = false;
			setIsCreating( false );
		}
	};

	const hasValidationErrors = !! titleError;

	return (
		<VenueForm
			newTitleLabel={ newTitleLabel }
			title={ title ?? '' }
			onChangeTitle={ handleTitleChange }
			titleError={ titleError }
			address={ address ?? '' }
			onChangeAddress={ ( value ) => {
				setAddress( value );
				forgetCreatedVenue();
			} }
			hasEdits={ !! title }
			hasValidationErrors={ hasValidationErrors }
			onSave={ saveBogus }
			lastError={ saveError ?? lastError }
			onCancel={ navigateBack }
			isSaving={ isSaving }
		/>
	);
}

export default CreateVenueForm;
