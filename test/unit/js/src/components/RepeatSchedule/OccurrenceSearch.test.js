/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import OccurrenceSearch from '@src/components/RepeatSchedule/OccurrenceSearch';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
// A Proxy replaces only the hook, since the repeat helpers need the real store.
jest.mock( '@wordpress/data', () => {
	const mockActual = jest.requireActual( '@wordpress/data' );
	const mockUseSelect = jest.fn();

	return new Proxy( mockActual, {
		get: ( target, prop ) => ( 'useSelect' === prop ? mockUseSelect : target[ prop ] ),
	} );
} );
// No delay, so a search is read as soon as it's typed.
jest.mock( '@wordpress/compose', () => ( { useDebounce: ( callback ) => callback } ) );
jest.mock( '@wordpress/components', () => ( {
	BaseControl: { VisualLabel: ( { as: Tag, children } ) => <Tag>{ children }</Tag> },
	Button: ( { children, href, target, disabled } ) =>
		disabled ? (
			<button type="button" disabled>
				{ children }
			</button>
		) : (
			<a href={ href } target={ target }>
				{ children }
			</a>
		),
	// Typing reports the search, and each option is a button that picks it.
	ComboboxControl: ( { label, options, value, isLoading, onFilterValueChange, onChange } ) => (
		<div role="group" aria-label={ label } data-value={ value ?? '' }>
			<input aria-label="Search" onChange={ ( event ) => onFilterValueChange( event.target.value ) } />
			{ isLoading && <span>Loading</span> }
			{ options.map( ( option ) => (
				<button key={ option.value } type="button" onClick={ () => onChange( option.value ) }>
					{ option.label }
				</button>
			) ) }
			<button type="button" onClick={ () => onChange( 'unknown' ) }>
				Pick nothing
			</button>
		</div>
	),
	Notice: ( { children } ) => <div role="note">{ children }</div>,
	VisuallyHidden: ( { children } ) => <span>{ children }</span>,
	__experimentalHStack: ( { children } ) => <div>{ children }</div>,
	__experimentalText: ( { as: Tag, id, children } ) => <Tag id={ id }>{ children }</Tag>,
	__experimentalVStack: ( { as: Tag = 'div', children, 'aria-describedby': describedBy } ) => (
		<Tag aria-describedby={ describedBy }>{ children }</Tag>
	),
} ) );

/**
 * An occurrence as the route returns it.
 *
 * @since TBD
 *
 * @param {number}      day      The day in January 2099.
 * @param {string|null} override The occurrence's override status: `publish`, `draft`, or null.
 *
 * @return {Object} The occurrence.
 */
const date = ( day, override = null ) => ( {
	recurrence_id: `209901${ String( day ).padStart( 2, '0' ) }T190000`,
	date: `January ${ day }, 2099 7:00 pm`,
	url: `https://example.org/event/huddle/209901${ String( day ).padStart( 2, '0' ) }/`,
	edit_link: `https://example.org/wp-admin/admin-post.php?date=${ day }`,
	override,
} );

/**
 * The singular name of each post type the editor can hold.
 *
 * @since TBD
 * @type {Object<string, string>}
 */
const SINGULAR_NAMES = { gatherpress_event: 'Event', gp_production: 'Production' };

/**
 * Have the editor hold a post.
 *
 * @since TBD
 *
 * @param {Object|null} [saved]  The saved repeat value, if the post has one.
 * @param {string}      status   The post's status.
 * @param {string}      postType The post's type.
 *
 * @return {void}
 */
const editing = ( saved, status = 'publish', postType = 'gatherpress_event' ) => {
	const select = () => ( {
		getCurrentPostId: () => 12,
		getCurrentPostType: () => postType,
		getCurrentPostAttribute: ( name ) => ( 'status' === name ? status : saved ),
		getPostType: ( type ) => ( { labels: { singular_name: SINGULAR_NAMES[ type ] } } ),
	} );

	useSelect.mockImplementation( ( callback ) => callback( select ) );
};

/**
 * Render and let the first read finish.
 *
 * @since TBD
 *
 * @return {Promise<Object>} The render result.
 */
const renderSearch = async () => {
	let result;

	await act( async () => {
		result = render( <OccurrenceSearch /> );
	} );

	return result;
};

describe( 'OccurrenceSearch', () => {
	const saved = { pattern: { frequency: 'weekly' } };

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'shows the status an occurrence sets for itself', async () => {
		editing( saved );
		apiFetch.mockResolvedValue( {
			occurrences: [
				{ ...date( 5, 'publish' ), status_label: 'Canceled' },
				{ ...date( 12, 'publish' ), status_label: 'Postponed' },
			],
		} );

		await renderSearch();

		expect( screen.getByRole( 'button', { name: 'January 5, 2099 7:00 pm (Canceled)' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'January 12, 2099 7:00 pm (Postponed)' } ) ).toBeInTheDocument();
	} );

	it( 'offers the next occurrences, marking the edited and draft ones, until one is picked', async () => {
		editing( saved );
		apiFetch.mockResolvedValue( { occurrences: [ date( 5 ), date( 12, 'publish' ), date( 19, 'draft' ) ] } );

		await renderSearch();

		expect( apiFetch ).toHaveBeenCalledWith( { path: '/gatherpress/v1/event/occurrences?post_id=12&search=' } );
		expect( screen.getByRole( 'button', { name: 'January 5, 2099 7:00 pm' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'January 12, 2099 7:00 pm (edited)' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'January 19, 2099 7:00 pm (draft)' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Edit' } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: 'View (opens in a new tab)' } ) ).toBeDisabled();
	} );

	it( 'says the other occurrences follow the event, by its own post type', async () => {
		apiFetch.mockResolvedValue( { occurrences: [ date( 5 ) ] } );
		editing( saved );

		const { unmount } = await renderSearch();

		expect( screen.getByRole( 'group', { name: 'Edit an occurrence' } ) ).toHaveAccessibleDescription(
			'Give one occurrence its own title, description, image, venue, status or RSVP settings. The other occurrences follow the event.',
		);

		unmount();
		editing( saved, 'publish', 'gp_production' );
		await renderSearch();

		expect( screen.getByRole( 'group', { name: 'Edit an occurrence' } ) ).toHaveAccessibleDescription(
			expect.stringContaining( 'The other occurrences follow the production.' ),
		);
	} );

	it( 'links to the picked occurrence\'s editor and page', async () => {
		editing( saved );
		apiFetch.mockResolvedValue( { occurrences: [ date( 5 ), date( 12 ) ] } );

		await renderSearch();
		fireEvent.click( screen.getByRole( 'button', { name: 'January 12, 2099 7:00 pm' } ) );

		expect( screen.getByRole( 'link', { name: 'Edit' } ) ).toHaveAttribute(
			'href',
			'https://example.org/wp-admin/admin-post.php?date=12',
		);

		const view = screen.getByRole( 'link', { name: 'View (opens in a new tab)' } );

		expect( view ).toHaveAttribute( 'href', 'https://example.org/event/huddle/20990112/' );
		expect( view ).toHaveAttribute( 'target', '_blank' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Pick nothing' } ) );

		expect( screen.getByRole( 'button', { name: 'Edit' } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: 'View (opens in a new tab)' } ) ).toBeDisabled();
	} );

	it( 'searches the occurrences on the server, keeping the picked occurrence as an option', async () => {
		editing( saved );
		apiFetch
			.mockResolvedValueOnce( { occurrences: [ date( 5 ), date( 12 ) ] } )
			.mockResolvedValueOnce( { occurrences: [ date( 26 ) ] } );

		await renderSearch();
		fireEvent.click( screen.getByRole( 'button', { name: 'January 5, 2099 7:00 pm' } ) );
		await act( async () => {
			fireEvent.change( screen.getByRole( 'textbox', { name: 'Search' } ), { target: { value: 'jan 26' } } );
		} );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/gatherpress/v1/event/occurrences?post_id=12&search=jan%2026',
		} );
		expect( screen.getByRole( 'button', { name: 'January 26, 2099 7:00 pm' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'January 5, 2099 7:00 pm' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'January 12, 2099 7:00 pm' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: 'Edit' } ) ).toHaveAttribute(
			'href',
			'https://example.org/wp-admin/admin-post.php?date=5',
		);
	} );

	it( 'says when the occurrences could not be loaded', async () => {
		editing( saved );
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await renderSearch();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The occurrences could not be loaded.' );
	} );

	it( 'shows that the occurrences are loading', async () => {
		editing( saved );
		apiFetch.mockReturnValue( new Promise( () => {} ) );

		await renderSearch();

		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();
	} );

	it( 'ignores a read that a later search has replaced', async () => {
		const reads = [];

		editing( saved );
		apiFetch
			.mockResolvedValueOnce( { occurrences: [ date( 5 ) ] } )
			.mockImplementation( () => new Promise( ( resolve, reject ) => reads.push( { resolve, reject } ) ) );

		await renderSearch();

		/**
		 * Type a search.
		 *
		 * @param {string} value The search.
		 *
		 * @return {Promise<void>} Once typed.
		 */
		const type = ( value ) =>
			act( async () => {
				fireEvent.change( screen.getByRole( 'textbox', { name: 'Search' } ), { target: { value } } );
			} );

		await type( 'jan 1' );
		await type( 'jan 2' );
		await act( async () => reads[ 0 ].resolve( { occurrences: [ date( 12 ) ] } ) );

		expect( screen.queryByRole( 'button', { name: 'January 12, 2099 7:00 pm' } ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();

		await act( async () => reads[ 1 ].resolve( { occurrences: [ date( 26 ) ] } ) );

		expect( screen.getByRole( 'button', { name: 'January 26, 2099 7:00 pm' } ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Loading' ) ).not.toBeInTheDocument();

		await type( 'jan 3' );
		await type( 'jan 19' );
		await act( async () => reads[ 2 ].reject( new Error( 'offline' ) ) );

		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();

		await act( async () => reads[ 3 ].resolve( { occurrences: [ date( 19 ) ] } ) );

		expect( screen.getByRole( 'button', { name: 'January 19, 2099 7:00 pm' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Loading' ) ).not.toBeInTheDocument();
	} );

	it( 'ignores a read that finishes after the search has gone', async () => {
		let finish;

		editing( saved );
		apiFetch.mockReturnValueOnce( new Promise( ( resolve ) => ( finish = resolve ) ) );

		const { unmount } = await renderSearch();

		unmount();
		await act( async () => finish( { occurrences: [ date( 5 ) ] } ) );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'drops the listed and picked occurrences when a save changes the schedule, even if they cannot be read again', async () => {
		editing( saved );
		apiFetch.mockResolvedValueOnce( { occurrences: [ date( 5 ), date( 12 ) ] } ).mockRejectedValueOnce( new Error( 'offline' ) );

		const { rerender } = await renderSearch();

		fireEvent.click( screen.getByRole( 'button', { name: 'January 12, 2099 7:00 pm' } ) );
		editing( { pattern: { frequency: 'monthly' } } );
		await act( async () => rerender( <OccurrenceSearch /> ) );

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The occurrences could not be loaded.' );
		expect( screen.queryByRole( 'button', { name: 'January 12, 2099 7:00 pm' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'January 5, 2099 7:00 pm' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Edit' } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: 'View (opens in a new tab)' } ) ).toBeDisabled();
	} );

	it.each( [ undefined, null ] )( 'shows nothing when the post has no repeat value (%s)', async ( value ) => {
		editing( value );

		const { container } = await renderSearch();

		expect( container ).toBeEmptyDOMElement();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'shows nothing for an event that does not repeat, or one not saved yet', async () => {
		editing( { pattern: null } );

		const { container } = await renderSearch();

		expect( container ).toBeEmptyDOMElement();

		editing( saved, 'auto-draft' );

		const draft = await renderSearch();

		expect( draft.container ).toBeEmptyDOMElement();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
