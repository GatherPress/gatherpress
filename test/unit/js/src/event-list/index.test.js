/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import domReady from '@wordpress/dom-ready';

/**
 * Internal dependencies
 */
import { replaceCells } from '@src/event-list';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/dom-ready', () => jest.fn() );

const mockFields = [];

// Each field's props, in the order they were rendered.
jest.mock( '@src/event-list/row-occurrence', () => ( props ) => {
	mockFields.push( props );

	return <span>{ props.initial.label }</span>;
} );

// The entry point's callback, run once per test on that test's list.
const start = domReady.mock.calls[ 0 ][ 0 ];
const FIRST = { value: '20990105T190000', label: 'January 5' };
const SECOND = { value: '20990112T190000', label: 'January 12' };

let nextId = 100;
let postId;

/**
 * An event's row, as the list table renders it.
 *
 * @since TBD
 *
 * @param {string} title The title shown.
 * @param {string} rsvps The RSVPs shown.
 * @param {Object} date  The occurrence shown.
 *
 * @return {string} The row.
 */
const row = ( title, rsvps, date = FIRST ) => `<tr id="post-${ postId }">
	<th class="check-column"><input type="checkbox"></th>
	<td class="title column-title column-primary">${ title }</td>
	<td class="datetime column-datetime"><div class="gatherpress-row-occurrence" data-post-id="${ postId }"
		data-recurrence-id="${ date.value }" data-title="Huddle">${ date.label }</div></td>
	<td class="rsvps column-rsvps">${ rsvps }</td>
	<td class="extra column-extra">extra</td>
</tr>`;
const cell = ( name ) => document.querySelector( `#post-${ postId } .column-${ name }` );
const current = () => true;

describe( 'the event list', () => {
	beforeEach( async () => {
		postId = nextId++;
		mockFields.length = 0;
		apiFetch.mockReset();
		document.body.innerHTML = `<table><tbody id="the-list">${ row( 'Huddle', '1' ) }</tbody></table>`;
		await act( async () => start() );
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	it( 'does nothing on a screen without a list', () => {
		document.body.innerHTML = '';
		expect( start ).not.toThrow();
	} );

	it( 'turns each repeating event\'s occurrence into a field', () => {
		expect( mockFields ).toHaveLength( 1 );
		expect( mockFields[ 0 ] ).toMatchObject( { postId, title: 'Huddle', initial: FIRST, restore: null } );
	} );

	it( 'replaces the row\'s cells, but not its checkbox or its occurrence', async () => {
		const checkbox = document.querySelector( 'input' );
		const date = cell( 'datetime' );

		checkbox.checked = true;
		apiFetch.mockResolvedValue( { row: row( 'Picnic', '3', SECOND ) } );

		const shown = mockFields[ 0 ].onShow( SECOND, current );

		expect( document.getElementById( `post-${ postId }` ) ).toHaveAttribute( 'aria-busy', 'true' );
		await act( async () => shown );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			`/gatherpress/v1/event/row?post_id=${ postId }&recurrence_id=20990112T190000`,
		);
		expect( cell( 'title' ) ).toHaveTextContent( 'Picnic' );
		expect( cell( 'rsvps' ) ).toHaveTextContent( '3' );
		expect( cell( 'datetime' ) ).toBe( date );
		expect( document.querySelector( 'input' ) ).toBe( checkbox );
		expect( document.getElementById( `post-${ postId }` ) ).not.toHaveAttribute( 'aria-busy' );
	} );

	it( 'leaves the row alone for an occurrence no longer the one picked', async () => {
		apiFetch.mockResolvedValue( { row: row( 'Picnic', '3' ) } );
		await act( async () => mockFields[ 0 ].onShow( SECOND, () => false ) );

		expect( cell( 'title' ) ).toHaveTextContent( 'Huddle' );
		expect( document.getElementById( `post-${ postId }` ) ).toHaveAttribute( 'aria-busy', 'true' );
	} );

	it( 'passes on a failure, with the row no longer busy', async () => {
		apiFetch.mockRejectedValue( new Error( 'No' ) );
		await expect( mockFields[ 0 ].onShow( SECOND, current ) ).rejects.toThrow( 'No' );
		expect( document.getElementById( `post-${ postId }` ) ).not.toHaveAttribute( 'aria-busy' );
	} );

	it( 'copes with a row removed meanwhile', async () => {
		apiFetch.mockResolvedValue( { row: row( 'Picnic', '3' ) } );
		document.getElementById( `post-${ postId }` ).remove();
		await expect( mockFields[ 0 ].onShow( SECOND, current ) ).resolves.toBeUndefined();
	} );

	it( 'keeps the occurrence picked when Quick Edit replaces the row', async () => {
		apiFetch.mockResolvedValue( { row: row( 'Picnic', '3', SECOND ) } );
		await act( async () => mockFields[ 0 ].onShow( SECOND, current ) );
		await act( async () => {
			document.getElementById( 'the-list' ).innerHTML = row( 'Huddle', '1' );
		} );
		expect( mockFields.at( -1 ) ).toMatchObject( { initial: FIRST, restore: SECOND } );

		// Rendered for the occurrence already picked, there is nothing to restore.
		await act( async () => {
			document.getElementById( 'the-list' ).innerHTML = row( 'Picnic', '3', SECOND );
		} );
		expect( mockFields.at( -1 ) ).toMatchObject( { initial: SECOND, restore: null } );
	} );

	it( 'keeps a column hidden in Screen Options hidden, and one the new row lacks', () => {
		const list = document.getElementById( `post-${ postId }` );

		cell( 'rsvps' ).classList.add( 'hidden' );
		replaceCells( list, '<tr><td class="column-rsvps">3</td></tr>' );
		expect( cell( 'rsvps' ) ).toHaveClass( 'hidden' );
		expect( cell( 'rsvps' ) ).toHaveTextContent( '3' );
		expect( cell( 'extra' ) ).toHaveTextContent( 'extra' );

		replaceCells( list, '' );
		expect( cell( 'rsvps' ) ).toHaveTextContent( '3' );
	} );
} );
