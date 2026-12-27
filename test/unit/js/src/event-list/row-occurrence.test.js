/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import RowOccurrence from '@src/event-list/row-occurrence';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const FIRST = { value: '20990105T190000', label: 'January 5, 2099 7:00 pm to 8:00 pm' };
const SECOND = { value: '20990112T190000', label: 'January 12, 2099 7:00 pm to 8:00 pm' };
const THIRD = { value: '20990119T190000', label: 'January 19, 2099 7:00 pm to 8:00 pm' };

/**
 * A promise settled from outside.
 *
 * @since TBD
 *
 * @return {Object} The promise, with its `resolve` and `reject`.
 */
const deferred = () => {
	const result = {};

	result.promise = new Promise( ( resolve, reject ) => {
		Object.assign( result, { resolve, reject } );
	} );

	return result;
};

const field = () => screen.getByRole( 'combobox', { name: 'Occurrence shown for Huddle' } );
const button = ( date ) => screen.getByRole( 'button', {
	name: `${ date.label } (change the occurrence shown for Huddle)`,
} );
const options = () => screen.queryAllByRole( 'option' ).map( ( option ) => option.textContent );
const open = async () => act( async () => {
	fireEvent.click( screen.getByRole( 'button' ) );
} );
const type = async ( value ) => act( async () => {
	fireEvent.change( field(), { target: { value } } );
} );
const choose = async ( date ) => act( async () => {
	fireEvent.click( screen.getByRole( 'option', { name: date.label } ) );
} );
const mount = async ( props ) => act( async () => {
	render( <RowOccurrence postId={ 11 } title="Huddle" initial={ FIRST } onShow={ jest.fn() } { ...props } /> );
} );

describe( 'RowOccurrence', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		apiFetch.mockReset();
		apiFetch.mockResolvedValue( { occurrences: [ FIRST, SECOND, THIRD ] } );
		window.HTMLElement.prototype.scrollIntoView = jest.fn();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'shows the row\'s occurrence as a button, and reads the occurrences only once opened', async () => {
		await mount();

		expect( button( FIRST ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'combobox' ) ).not.toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();

		await open();

		expect( field() ).toHaveFocus();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toContain( 'post_id=11&recurrence_id=20990105T190000&search=' );
		expect( options() ).toEqual( [ FIRST.label, SECOND.label, THIRD.label ] );
	} );

	it( 'keeps the shown occurrence highlighted as the occurrences around it load', async () => {
		await mount( { initial: SECOND } );
		await open();

		expect( screen.getByRole( 'option', { selected: true } ) ).toHaveTextContent( SECOND.label );
	} );

	it( 'searches once typing stops, even when an earlier answer arrives meanwhile', async () => {
		const opened = deferred();

		apiFetch.mockReturnValueOnce( opened.promise );
		await mount();
		await open();
		await type( 'January 1' );
		await act( async () => opened.resolve( { occurrences: [ FIRST ] } ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );

		await act( async () => jest.advanceTimersByTime( 300 ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].path ).toContain( 'search=January%201' );
	} );

	it( 'ignores the answer to an earlier search', async () => {
		const early = deferred();

		apiFetch.mockReturnValueOnce( early.promise );
		await mount();
		await open();
		await type( 'January' );
		await act( async () => jest.advanceTimersByTime( 300 ) );
		await act( async () => early.resolve( { occurrences: [] } ) );
		expect( options() ).toHaveLength( 3 );
	} );

	it( 'ignores an earlier search that fails', async () => {
		const early = deferred();

		apiFetch.mockReturnValueOnce( early.promise );
		await mount();
		await open();
		await type( 'January' );
		await act( async () => jest.advanceTimersByTime( 300 ) );
		await act( async () => early.reject( new Error() ) );
		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
	} );

	it( 'says when the occurrences could not be loaded', async () => {
		apiFetch.mockRejectedValueOnce( new Error() );
		await mount();
		await open();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'The occurrences could not be loaded.' );
	} );

	it( 'shows the occurrence picked, and searches around it next', async () => {
		const onShow = jest.fn().mockResolvedValue();

		await mount( { onShow } );
		await open();
		await choose( THIRD );

		expect( onShow ).toHaveBeenCalledWith( THIRD, expect.any( Function ) );
		expect( button( THIRD ) ).toHaveFocus();

		await open();
		expect( apiFetch.mock.calls.at( -1 )[ 0 ].path ).toContain( 'recurrence_id=20990119T190000' );
	} );

	it( 'does nothing when the occurrence shown is picked again', async () => {
		const onShow = jest.fn();

		await mount( { onShow } );
		await open();
		await choose( FIRST );
		expect( onShow ).not.toHaveBeenCalled();
		expect( button( FIRST ) ).toHaveFocus();
	} );

	it( 'goes back to a button on Escape, and drops the search being typed', async () => {
		await mount();
		await open();
		await type( 'January 1' );
		await act( async () => {
			fireEvent.keyDown( field(), { key: 'ArrowDown', code: 'ArrowDown' } );
		} );
		expect( field() ).toBeInTheDocument();

		await act( async () => {
			fireEvent.keyDown( field(), { key: 'Escape', code: 'Escape' } );
		} );
		expect( button( FIRST ) ).toHaveFocus();

		await act( async () => jest.advanceTimersByTime( 300 ) );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'goes back to a button when focus leaves it, without taking focus back', async () => {
		await mount();
		await open();

		// Pressing the list's scrollbar focuses the field's own container.
		await act( async () => {
			fireEvent.blur( field(), { relatedTarget: field().closest( '[tabindex="-1"]' ) } );
		} );
		expect( field() ).toBeInTheDocument();

		await act( async () => field().blur() );
		expect( button( FIRST ) ).not.toHaveFocus();
	} );

	it( 'goes back to the occurrence the row shows when another can\'t be shown', async () => {
		await mount( { onShow: jest.fn().mockRejectedValue( new Error() ) } );
		await open();
		await choose( SECOND );

		expect( button( FIRST ) ).toBeInTheDocument();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'The occurrence could not be shown.' );
	} );

	it.each( [ 'resolve', 'reject' ] )( 'follows the last occurrence picked when an earlier one %ss late', async ( settle ) => {
		const slow = deferred();
		const onShow = jest.fn().mockReturnValueOnce( slow.promise ).mockResolvedValue();

		await mount( { onShow } );
		await open();
		await choose( SECOND );
		await open();
		await choose( THIRD );

		expect( onShow.mock.calls[ 0 ][ 1 ]() ).toBe( false );
		expect( onShow.mock.calls[ 1 ][ 1 ]() ).toBe( true );

		await act( async () => slow[ settle ]() );
		expect( button( THIRD ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
	} );

	it( 'shows an occurrence picked before the row was rendered again', async () => {
		const onShow = jest.fn().mockResolvedValue();

		await mount( { restore: SECOND, onShow } );
		expect( onShow ).toHaveBeenCalledWith( SECOND, expect.any( Function ) );
		expect( button( SECOND ) ).toBeInTheDocument();
	} );
} );
