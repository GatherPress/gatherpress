/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, render } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { createReduxStore, createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import KeptTitle, { NOTICE_ID } from '@src/components/RepeatSchedule/KeptTitle';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

/**
 * A store that keeps notices as `core/notices` does, one for each id.
 *
 * @return {Object} The store.
 */
const noticesStore = () => {
	const create = ( status ) => ( content, options = {} ) => ( { type: 'CREATE', notice: { status, content, ...options } } );

	return createReduxStore( 'core/notices', {
		reducer: ( state = [], { type, notice, id = notice?.id } ) => {
			const others = 'CREATE' === type || 'REMOVE' === type
				? state.filter( ( other ) => ! id || id !== other.id )
				: state;

			return 'CREATE' === type ? [ ...others, notice ] : others;
		},
		actions: {
			createErrorNotice: create( 'error' ),
			createInfoNotice: create( 'info' ),
			createSuccessNotice: create( 'success' ),
			removeNotice: ( id ) => ( { type: 'REMOVE', id } ),
		},
		selectors: { getNotices: ( state ) => state },
	} );
};

const kept = ( title, until = '2027-01-05 10:00:00' ) => ( { title, until } );

describe( 'KeptTitle', () => {
	let registry;
	let view;
	let button;

	const show = ( post ) => {
		registry = createRegistry();
		registry.register( noticesStore() );
		registry.register(
			createReduxStore( 'core/editor', {
				reducer: ( state = post, action ) => ( 'SAVED' === action.type ? { ...state, ...action.post } : state ),
				actions: { saved: ( saved ) => ( { type: 'SAVED', post: saved } ) },
				selectors: {
					getCurrentPostAttribute: ( state, name ) => state[ name ],
					getCurrentPostId: ( state ) => state.id,
				},
			} ),
		);
		view = render(
			<RegistryProvider value={ registry }>
				<KeptTitle />
			</RegistryProvider>,
		);
	};

	const saved = ( post ) => act( async () => registry.dispatch( 'core/editor' ).saved( post ) );
	const notices = () => registry.select( 'core/notices' ).getNotices();
	const notice = () => notices().find( ( { id } ) => NOTICE_ID === id );
	const snackbars = () =>
		notices()
			.filter( ( { type } ) => 'snackbar' === type )
			.map( ( { status, content } ) => [ status, content ] );
	const renamePast = () => act( async () => {
		// Not awaited, since a test can leave the request unanswered.
		notice().actions[ 0 ].onClick( { currentTarget: button } );
	} );

	beforeEach( () => {
		apiFetch.mockReset();
		speak.mockReset();
		document.body.innerHTML = '<div tabindex="-1"><button>Rename them too</button></div>';
		button = document.querySelector( 'button' );
	} );

	afterEach( () => view.unmount() );

	it( 'says nothing until the event is renamed', async () => {
		show( { id: 7, title: 'Book Club', gatherpress_kept_title: kept( 'Reading Circle' ) } );
		await saved( { modified: 'now' } );

		expect( notices() ).toEqual( [] );
	} );

	it( 'says nothing when the event finishes loading, or another opens', async () => {
		show( { id: 7 } );
		await saved( { title: 'Book Club', gatherpress_kept_title: kept( 'Reading Circle' ) } );

		expect( notices() ).toEqual( [] );

		await saved( { id: 8, title: 'Quiz Night' } );

		expect( notices() ).toEqual( [] );
	} );

	it( 'says nothing after a rename that left no past occurrence with the old title', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: null } );

		expect( notices() ).toEqual( [] );
	} );

	it( 'says which title past occurrences keep, until the rename is taken back', async () => {
		show( { id: 7, title: 'Books &amp; Tea' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Books &amp; Tea' ) } );

		expect( notice() ).toMatchObject( {
			status: 'info',
			content: 'Past occurrences keep the title "Books & Tea".',
			actions: [ { label: 'Rename them too', disabled: false } ],
		} );

		await saved( { title: 'Books &amp; Tea', gatherpress_kept_title: null } );

		expect( notice() ).toBeUndefined();
	} );

	it( 'renames the past occurrences too', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery &amp; Crime', gatherpress_kept_title: kept( 'Book Club' ) } );

		let answer;

		apiFetch.mockReturnValue( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		button.focus();
		await renamePast();

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/gatherpress/v1/event/rename-past-occurrences',
			method: 'POST',
			data: { post_id: 7, title: 'Book Club', until: '2027-01-05 10:00:00' },
		} );
		expect( speak ).toHaveBeenCalledWith( 'Renaming…' );
		expect( notice().actions[ 0 ] ).toMatchObject( { label: 'Renaming…', disabled: true } );

		await act( async () => answer( { title: 'Mystery &amp; Crime' } ) );

		expect( notice() ).toBeUndefined();
		expect( snackbars() ).toEqual( [ [ 'success', 'Past occurrences renamed to "Mystery & Crime".' ] ] );
		expect( document.activeElement ).toBe( button.parentElement );
	} );

	it( 'keeps the notice of a rename saved while an earlier one is answered', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Book Club' ) } );

		let answer;

		apiFetch.mockReturnValue( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await renamePast();
		await saved( { title: 'Crime Club', gatherpress_kept_title: kept( 'Mystery Readers', '2027-01-12 10:00:00' ) } );
		await act( async () => answer( { title: 'Crime Club' } ) );

		expect( notice() ).toMatchObject( {
			content: 'Past occurrences keep the title "Mystery Readers".',
			actions: [ { label: 'Rename them too', disabled: false } ],
		} );
	} );

	it( 'takes the notice away when a save meanwhile asked about the same title again', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Book Club' ) } );

		let answer;

		apiFetch.mockReturnValue( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await renamePast();
		await saved( { title: 'Crime Club', gatherpress_kept_title: kept( 'Book Club' ) } );
		await act( async () => answer( { title: 'Crime Club' } ) );

		expect( notice() ).toBeUndefined();
		expect( snackbars() ).toEqual( [ [ 'success', 'Past occurrences renamed to "Crime Club".' ] ] );
	} );

	it( 'takes nothing away when the event was taken back meanwhile', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Book Club' ) } );

		let answer;

		apiFetch.mockReturnValue( new Promise( ( resolve ) => {
			answer = resolve;
		} ) );
		await renamePast();
		await saved( { title: 'Book Club', gatherpress_kept_title: null } );
		await act( async () => answer( { title: 'Book Club' } ) );

		expect( notice() ).toBeUndefined();
	} );

	it.each( [
		[ 'the reason', { message: 'No.' }, 'No.' ],
		[ 'that it failed', undefined, 'The past occurrences couldn\'t be renamed. Try again.' ],
	] )( 'says %s when it fails, and can try again', async ( label, error, message ) => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Book Club' ) } );
		apiFetch.mockRejectedValue( error );
		await renamePast();

		expect( snackbars() ).toEqual( [ [ 'error', message ] ] );
		expect( notice().actions[ 0 ] ).toMatchObject( { label: 'Rename them too', disabled: false } );
	} );

	it( 'takes its notice away with it, wherever the focus is', async () => {
		show( { id: 7, title: 'Book Club' } );
		await saved( { title: 'Mystery Readers', gatherpress_kept_title: kept( 'Book Club' ) } );
		document.body.innerHTML = '<button>Rename them too</button>';
		button = document.querySelector( 'button' );
		apiFetch.mockRejectedValue( undefined );
		await renamePast();
		button.focus();
		view.unmount();

		expect( notice() ).toBeUndefined();
		expect( document.activeElement ).toBe( button );
	} );
} );
