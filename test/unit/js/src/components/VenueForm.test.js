/**
 * External dependencies
 */
import { render, fireEvent, act } from '@testing-library/react';
import { describe, expect, test, jest, beforeEach } from '@jest/globals';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
	useDispatch: jest.fn( () => ( { editPost: jest.fn() } ) ),
} ) );

jest.mock( '@wordpress/components', () => ( {
	Spinner: () => <span>Spinner</span>,
	Button: ( { children, onClick, disabled, variant } ) => (
		<button
			className={ `is-${ variant }` }
			onClick={ onClick }
			disabled={ disabled }
		>
			{ children }
		</button>
	),
	TextControl: ( { label, value, onChange, help } ) => (
		<div>
			<label htmlFor="test-venue-title">{ label }</label>
			<input
				id="test-venue-title"
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
			{ help }
		</div>
	),
	__experimentalHStack: ( { children } ) => <div>{ children }</div>,
	useNavigator: jest.fn( () => ( { goTo: jest.fn() } ) ),
} ) );

jest.mock( '@wordpress/core-data', () => ( {
	store: 'core',
} ) );

/**
 * Internal dependencies
 */
jest.mock( '@src/helpers/editor', () => ( {
	usePostTypeLabel: jest.fn( () => 'Venue' ),
} ) );

jest.mock( '@src/helpers/venue', () => ( {
	getOnlineEventTermId: jest.fn( () => 99 ),
	getVenuePostType: jest.fn( () => 'gatherpress_venue' ),
	getVenueTaxonomy: jest.fn( () => '_gatherpress_venue' ),
	useVenueTaxonomyIds: jest.fn( () => [] ),
} ) );

jest.mock( '@src/helpers/event', () => ( {
	getEventPostType: jest.fn( () => 'gatherpress_event' ),
	isPostTypeSupporting: jest.fn( () => false ),
} ) );

jest.mock( '@src/helpers/geocoding', () => ( {
	geocodeAddress: jest.fn( () =>
		Promise.resolve( { latitude: '1', longitude: '2' } ),
	),
} ) );

jest.mock( '@src/components/AddressAutocompleteField', () => ( {
	__esModule: true,
	default: ( { value, onChange } ) => (
		<input aria-label="Address" value={ value } onChange={ ( event ) => onChange( event.target.value ) } />
	),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { useDispatch, useSelect } from '@wordpress/data';
import { useNavigator } from '@wordpress/components';
import CreateVenueForm from '@src/components/VenueForm';
import { getEventPostType, isPostTypeSupporting } from '@src/helpers/event';
import { getOnlineEventTermId, useVenueTaxonomyIds } from '@src/helpers/venue';

beforeEach( () => {
	jest.clearAllMocks();
	getEventPostType.mockReset().mockReturnValue( 'gatherpress_event' );
	isPostTypeSupporting.mockReset().mockReturnValue( false );
	useVenueTaxonomyIds.mockReset().mockReturnValue( [] );
	getOnlineEventTermId.mockReset().mockReturnValue( 99 );

	useSelect.mockImplementation( ( selector ) =>
		selector( ( store ) => {
			if ( 'core' === store ) {
				return {
					getPostType: jest.fn( () => ( { rest_base: 'venues' } ) ),
					getLastEntitySaveError: jest.fn( () => null ),
					isSavingEntityRecord: jest.fn( () => false ),
				};
			}
			if ( 'core/editor' === store ) {
				return { getCurrentPostType: jest.fn( () => 'gatherpress_event' ) };
			}
			return null;
		} ),
	);
} );

/**
 * Coverage for CreateVenueForm's duplicate-submission guard.
 */
test( 'Save button disables immediately and only creates one venue on repeated clicks', async () => {
	let resolveFetch;
	apiFetch.mockImplementation(
		() =>
			new Promise( ( resolve ) => {
				resolveFetch = resolve;
			} ),
	);

	const { container } = render(
		<CreateVenueForm search="My Venue" context={ {} } />,
	);

	const saveButton = container.querySelector( 'button.is-primary' );
	expect( saveButton ).not.toBeNull();
	expect( saveButton ).not.toBeDisabled();

	await act( async () => {
		fireEvent.click( saveButton );
		fireEvent.click( saveButton );
		fireEvent.click( saveButton );
	} );

	expect( saveButton ).toBeDisabled();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );

	await act( async () => {
		resolveFetch( { id: 1, slug: 'my-venue' } );
		await Promise.resolve();
	} );
} );

test( 'Save button re-enables after the create request settles', async () => {
	apiFetch.mockResolvedValue( { id: 1, slug: 'my-venue' } );

	const { container } = render(
		<CreateVenueForm search="My Venue" context={ {} } />,
	);

	const saveButton = container.querySelector( 'button.is-primary' );

	await act( async () => {
		fireEvent.click( saveButton );
	} );

	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( saveButton ).not.toBeDisabled();

	await act( async () => {
		fireEvent.click( saveButton );
	} );

	expect( apiFetch ).toHaveBeenCalledTimes( 2 );
} );

test( "From an occurrence's Venue settings, a new venue is assigned to the occurrence as a term", async () => {
	const editPost = jest.fn();

	useDispatch.mockReturnValue( { editPost } );
	// An occurrence's editor: its event's post type takes venues as terms.
	isPostTypeSupporting.mockImplementation(
		( support, postType ) => 'gatherpress-venue' === support && 'gatherpress_event' === postType,
	);
	apiFetch
		.mockResolvedValueOnce( { id: 9, slug: 'hall' } )
		.mockResolvedValueOnce( [ { id: 31 } ] );

	const { container } = render( <CreateVenueForm search="Hall" /> );

	await act( async () => {
		fireEvent.click( container.querySelector( 'button.is-primary' ) );
	} );

	expect( getEventPostType ).toHaveBeenCalled();
	expect( isPostTypeSupporting ).toHaveBeenCalledWith( 'gatherpress-venue', 'gatherpress_event' );
	expect( apiFetch ).toHaveBeenLastCalledWith( { path: '/wp/v2/_gatherpress_venue?slug=_hall' } );
	expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 31 ] } );
} );

test( "In a page's Query Loop, a new venue goes to the Venue block's attributes", async () => {
	const editPost = jest.fn();
	const setAttributes = jest.fn();

	useDispatch.mockReturnValue( { editPost } );
	getEventPostType.mockReturnValue( 'page' );
	isPostTypeSupporting.mockImplementation( ( support, postType ) => 'gatherpress_event' === postType );
	apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } );

	const { container } = render(
		<CreateVenueForm
			search="Hall"
			context={ { postType: 'gatherpress_event' } }
			attributes={ {} }
			setAttributes={ setAttributes }
		/>,
	);

	await act( async () => {
		fireEvent.click( container.querySelector( 'button.is-primary' ) );
	} );

	expect( setAttributes ).toHaveBeenCalledWith( { selectedPostId: 9, selectedPostType: 'gatherpress_venue' } );
	expect( editPost ).not.toHaveBeenCalled();
} );

test( "stays open with an error when a new venue for a block's attributes can't be created", async () => {
	const goTo = jest.fn();
	const setAttributes = jest.fn();

	useNavigator.mockReturnValue( { goTo } );
	apiFetch.mockRejectedValueOnce( new Error( 'Network down' ) );

	const { container } = render( <CreateVenueForm search="Hall" attributes={ {} } setAttributes={ setAttributes } /> );

	await act( async () => {
		fireEvent.click( container.querySelector( 'button.is-primary' ) );
	} );

	expect( container.querySelector( '.form-error' ) ).toHaveTextContent( 'Network down' );
	expect( goTo ).not.toHaveBeenCalled();
	expect( setAttributes ).not.toHaveBeenCalled();
} );

test( 'A venue needs a name of at least two characters', () => {
	const { container, getByLabelText } = render( <CreateVenueForm /> );
	const type = ( value ) => {
		fireEvent.change( getByLabelText( 'Venue name' ), { target: { value } } );

		return container.textContent;
	};

	expect( container.querySelector( 'button.is-primary' ) ).toBeDisabled();
	expect( type( 'H' ) ).toContain( 'Venue name must be at least 2 characters.' );
	expect( container.querySelector( 'button.is-primary' ) ).toBeDisabled();
	expect( type( ' ' ) ).toContain( 'Venue name is required.' );
	expect( type( 'Hall' ) ).not.toContain( 'Venue name ' );
	expect( container.querySelector( 'button.is-primary' ) ).not.toBeDisabled();
} );

test( 'Requests go to the default route before the venue post type loads', async () => {
	useSelect.mockImplementation( ( selector ) =>
		selector( () => ( {
			getPostType: () => undefined,
			getLastEntitySaveError: () => null,
			isSavingEntityRecord: () => false,
		} ) ),
	);
	apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } );

	const { container } = render( <CreateVenueForm search="Hall" /> );

	await act( async () => {
		fireEvent.click( container.querySelector( 'button.is-primary' ) );
	} );

	expect( apiFetch ).toHaveBeenCalledWith( expect.objectContaining( { path: '/wp/v2/gatherpress_venues' } ) );
} );

describe( "Assigning a new venue to an occurrence's event as a term", () => {
	let editPost;
	let goTo;

	beforeEach( () => {
		editPost = jest.fn();
		goTo = jest.fn();
		useDispatch.mockReturnValue( { editPost } );
		useNavigator.mockReturnValue( { goTo } );
		isPostTypeSupporting.mockImplementation(
			( support, postType ) => 'gatherpress-venue' === support && 'gatherpress_event' === postType,
		);
	} );

	/**
	 * Click Save and let the requests settle.
	 *
	 * @since TBD
	 *
	 * @param {HTMLElement} container The rendered form.
	 *
	 * @return {Promise<void>} Once saved.
	 */
	const save = async ( container ) => {
		await act( async () => {
			fireEvent.click( container.querySelector( 'button.is-primary' ) );
		} );
	};

	test( 'keeps the online-event term of an online occurrence', async () => {
		useVenueTaxonomyIds.mockReturnValue( [ 99 ] );
		apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } ).mockResolvedValueOnce( [ { id: 31 } ] );

		const { container } = render( <CreateVenueForm search="Hall" /> );

		await save( container );

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 31, 99 ] } );
		expect( goTo ).toHaveBeenCalledWith( '/', { isBack: true } );
	} );

	test.each( [
		[ 'finds no term', () => apiFetch.mockResolvedValueOnce( [] ) ],
		[ 'cannot read the term', () => apiFetch.mockRejectedValueOnce( new Error( 'Network down' ) ) ],
	] )( 'stays open with an error when it %s, and a retry reuses the new venue', async ( _, failLookup ) => {
		apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } );
		failLookup();

		const { container } = render( <CreateVenueForm search="Hall" /> );

		await save( container );

		expect( editPost ).not.toHaveBeenCalled();
		expect( goTo ).not.toHaveBeenCalled();
		expect( container.querySelector( '.form-error' ) ).toBeInTheDocument();

		apiFetch.mockResolvedValueOnce( [ { id: 31 } ] );
		await save( container );

		// Only the term lookup ran again: one venue was created in all.
		expect( apiFetch.mock.calls.filter( ( [ request ] ) => 'POST' === request.method ) ).toHaveLength( 1 );
		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 31 ] } );
		expect( goTo ).toHaveBeenCalledWith( '/', { isBack: true } );
		expect( container.querySelector( '.form-error' ) ).not.toBeInTheDocument();
	} );

	test.each( [
		[ 'name', 'Venue name', 'Big Hall' ],
		[ 'address', 'Address', '1 Main St' ],
	] )( 'creates a new venue on retry once the %s changes', async ( _, label, value ) => {
		apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } ).mockResolvedValueOnce( [] );

		const { container, getByLabelText } = render( <CreateVenueForm search="Hall" /> );

		await save( container );
		fireEvent.change( getByLabelText( label ), { target: { value } } );

		apiFetch.mockResolvedValueOnce( { id: 10, slug: 'big-hall' } ).mockResolvedValueOnce( [ { id: 32 } ] );
		await save( container );

		expect( apiFetch.mock.calls.filter( ( [ request ] ) => 'POST' === request.method ) ).toHaveLength( 2 );
		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 32 ] } );
	} );

	test( "doesn't keep a venue for a retry when the name changes while it's created", async () => {
		let created;

		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => ( created = resolve ) ) ).mockResolvedValueOnce( [] );

		const { container, getByLabelText } = render( <CreateVenueForm search="Hall" /> );

		fireEvent.click( container.querySelector( 'button.is-primary' ) );
		fireEvent.change( getByLabelText( 'Venue name' ), { target: { value: 'Big Hall' } } );
		await act( async () => created( { id: 9, slug: 'hall' } ) );

		apiFetch.mockResolvedValueOnce( { id: 10, slug: 'big-hall' } ).mockResolvedValueOnce( [ { id: 32 } ] );
		await save( container );

		expect( apiFetch.mock.calls.filter( ( [ request ] ) => 'POST' === request.method ) ).toHaveLength( 2 );
		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 32 ] } );
	} );

	test.each( [
		[ 'no online-event term is set up', () => getOnlineEventTermId.mockReturnValue( null ) ],
		[ "the post's venue terms aren't read yet", () => useVenueTaxonomyIds.mockReturnValue( undefined ) ],
	] )( 'assigns only the new venue when %s', async ( _, setUp ) => {
		useVenueTaxonomyIds.mockReturnValue( [ 99 ] );
		setUp();
		apiFetch.mockResolvedValueOnce( { id: 9, slug: 'hall' } ).mockResolvedValueOnce( [ { id: 31 } ] );

		const { container } = render( <CreateVenueForm search="Hall" /> );

		await save( container );

		expect( editPost ).toHaveBeenCalledWith( { _gatherpress_venue: [ 31 ] } );
	} );
} );
