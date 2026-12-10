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
import DateList from '@src/components/RepeatSchedule/DateList';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
// A Proxy replaces only the hook, since the repeat helpers need the real store.
jest.mock( '@wordpress/data', () => {
	const mockActual = jest.requireActual( '@wordpress/data' );
	const mockUseSelect = jest.fn();

	return new Proxy( mockActual, {
		get: ( target, prop ) => ( 'useSelect' === prop ? mockUseSelect : target[ prop ] ),
	} );
} );
jest.mock( '@wordpress/components', () => ( {
	Button: ( { children, href, label, onClick } ) =>
		href ? (
			<a href={ href } aria-label={ label }>
				{ children }
			</a>
		) : (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
	Notice: ( { children } ) => <div role="note">{ children }</div>,
	Spinner: () => <span>Loading</span>,
	__experimentalHStack: ( { children } ) => <div>{ children }</div>,
	__experimentalText: ( { children } ) => <span>{ children }</span>,
	__experimentalVStack: ( { as: Tag = 'div', children } ) => <Tag>{ children }</Tag>,
} ) );

/**
 * A date as the route returns it.
 *
 * @since TBD
 *
 * @param {number}  day         The day in January 2099.
 * @param {boolean} hasOverride Whether the date has been edited.
 *
 * @return {Object} The date.
 */
const date = ( day, hasOverride = false ) => ( {
	recurrence_id: `209901${ String( day ).padStart( 2, '0' ) }T190000`,
	date: `January ${ day }, 2099 7:00 pm`,
	url: `https://example.org/event/huddle/209901${ day }/`,
	edit_link: `https://example.org/wp-admin/admin-post.php?date=${ day }`,
	has_override: hasOverride,
} );

/**
 * Have the editor hold a post.
 *
 * @since TBD
 *
 * @param {Object|null} saved  The saved repeat value.
 * @param {string}      status The post's status.
 *
 * @return {void}
 */
const editing = ( saved, status = 'publish' ) => {
	const select = () => ( {
		getCurrentPostId: () => 12,
		getCurrentPostAttribute: ( name ) => ( 'status' === name ? status : saved ),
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
const renderList = async () => {
	let result;

	await act( async () => {
		result = render( <DateList /> );
	} );

	return result;
};

describe( 'DateList', () => {
	const saved = { pattern: { frequency: 'weekly' } };

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'lists the dates to come, each with a link that edits it', async () => {
		editing( saved );
		apiFetch.mockResolvedValue( { dates: [ date( 5 ), date( 12, true ) ], more: false } );

		await renderList();

		expect( apiFetch ).toHaveBeenCalledWith( { path: '/gatherpress/v1/event/dates?post_id=12&page=1' } );
		expect( screen.getByRole( 'link', { name: 'Edit January 5, 2099 7:00 pm' } ) ).toHaveAttribute(
			'href',
			'https://example.org/wp-admin/admin-post.php?date=5',
		);
		expect( screen.getAllByRole( 'listitem' )[ 1 ] ).toHaveTextContent( '(edited)' );
		expect( screen.getAllByRole( 'listitem' )[ 0 ] ).not.toHaveTextContent( '(edited)' );
		expect( screen.queryByRole( 'button', { name: 'Show more dates' } ) ).not.toBeInTheDocument();
	} );

	it( 'reads the next page on request and adds it to the list', async () => {
		editing( saved );
		apiFetch
			.mockResolvedValueOnce( { dates: [ date( 5 ) ], more: true } )
			.mockResolvedValueOnce( { dates: [ date( 12 ) ], more: false } );

		await renderList();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'button', { name: 'Show more dates' } ) );
		} );

		expect( apiFetch ).toHaveBeenLastCalledWith( { path: '/gatherpress/v1/event/dates?post_id=12&page=2' } );
		expect( screen.getAllByRole( 'listitem' ) ).toHaveLength( 2 );
	} );

	it( 'says when there are no dates to come', async () => {
		editing( saved );
		apiFetch.mockResolvedValue( { dates: [], more: false } );

		await renderList();

		expect( screen.getByText( 'No dates to come.' ) ).toBeInTheDocument();
	} );

	it( 'says when the dates could not be loaded', async () => {
		editing( saved );
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await renderList();

		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'The dates could not be loaded.' );
		expect( screen.queryByText( 'No dates to come.' ) ).not.toBeInTheDocument();
	} );

	it( 'shows a spinner while the dates load', async () => {
		editing( saved );
		apiFetch.mockReturnValue( new Promise( () => {} ) );

		await renderList();

		expect( screen.getByText( 'Loading' ) ).toBeInTheDocument();
	} );

	it( 'ignores a read that finishes after the list has gone', async () => {
		let finish;
		let fail;

		editing( saved );
		apiFetch
			.mockReturnValueOnce( new Promise( ( resolve ) => ( finish = resolve ) ) )
			.mockReturnValueOnce( new Promise( ( resolve, reject ) => ( fail = reject ) ) );

		const { unmount } = await renderList();

		unmount();
		await act( async () => finish( { dates: [ date( 5 ) ], more: false } ) );

		const second = await renderList();

		second.unmount();
		await act( async () => fail( new Error( 'offline' ) ) );

		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'shows nothing for an event that does not repeat, or one not saved yet', async () => {
		editing( { pattern: null } );

		const { container } = await renderList();

		expect( container ).toBeEmptyDOMElement();

		editing( saved, 'auto-draft' );

		const draft = await renderList();

		expect( draft.container ).toBeEmptyDOMElement();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );
} );
