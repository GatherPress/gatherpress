/**
 * External dependencies
 */
import { describe, expect, it, jest, beforeEach, afterEach } from '@jest/globals';
import { act, renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useAddressAutocomplete } from '@src/components/AddressAutocompleteField/use-address-autocomplete';
import { fetchAddressSuggestions } from '@src/helpers/geocoding';

jest.mock( '@src/helpers/geocoding', () => ( {
	fetchAddressSuggestions: jest.fn(),
	getAddressSearchMinQueryLength: () => 3,
	primeGeocodeCache: jest.fn(),
} ) );

/**
 * The real `useDebounce` is used here (the field tests replace it), so these
 * tests can type while a search is still waiting for its debounce delay.
 */
describe( 'useAddressAutocomplete', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.clearAllMocks();
		fetchAddressSuggestions.mockResolvedValue( [
			{ label: 'First St', latitude: '1', longitude: '2' },
		] );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	/**
	 * Lets the debounce delay pass and the mocked request resolve.
	 *
	 * @param {number} ms Time to advance, in milliseconds.
	 */
	const settle = async ( ms ) => {
		await act( async () => {
			jest.advanceTimersByTime( ms );
			await Promise.resolve();
		} );
	};

	const keyEvent = ( key ) => ( {
		key,
		shiftKey: false,
		preventDefault: jest.fn(),
		stopPropagation: jest.fn(),
	} );

	it.each( [ 'Enter', 'Escape' ] )(
		'%s cancels a search that is still waiting, so the list stays closed',
		async ( key ) => {
			const { result } = renderHook( () =>
				useAddressAutocomplete( { onChange: jest.fn() } ),
			);

			act( () => result.current.handleChange( 'First' ) );
			await settle( 400 );

			expect( result.current.suggestions ).toHaveLength( 1 );
			expect( fetchAddressSuggestions ).toHaveBeenCalledTimes( 1 );

			// Type more, then close the list before the new search runs.
			act( () => result.current.handleChange( 'First S' ) );
			act( () => result.current.handleKeyDown( keyEvent( key ) ) );

			expect( result.current.suggestions ).toHaveLength( 0 );

			await settle( 1000 );

			expect( fetchAddressSuggestions ).toHaveBeenCalledTimes( 1 );
			expect( result.current.suggestions ).toHaveLength( 0 );
		},
	);

	it( 'moves through the suggestions with the arrow keys, and around at both ends', async () => {
		fetchAddressSuggestions.mockResolvedValue( [ { label: 'First St' }, { label: 'Second St' } ] );

		const { result } = renderHook( () => useAddressAutocomplete( { onChange: jest.fn() } ) );
		const press = ( key ) => {
			act( () => result.current.handleKeyDown( keyEvent( key ) ) );

			return result.current.activeIndex;
		};

		act( () => result.current.handleChange( 'First' ) );
		await settle( 400 );

		expect( [ 'ArrowDown', 'ArrowDown', 'ArrowDown', 'ArrowUp' ].map( press ) ).toEqual( [ 0, 1, 0, 1 ] );
	} );

	it( 'leaves Escape to the rest of the page when no list is open', () => {
		const { result } = renderHook( () => useAddressAutocomplete( { onChange: jest.fn() } ) );
		const event = keyEvent( 'Escape' );

		act( () => result.current.handleKeyDown( event ) );

		expect( event.preventDefault ).not.toHaveBeenCalled();
	} );

	it( 'keeps the newest suggestions when an older search answers last', async () => {
		const answers = [];

		fetchAddressSuggestions.mockImplementation( () => new Promise( ( resolve ) => answers.push( resolve ) ) );

		const { result } = renderHook( () => useAddressAutocomplete( { onChange: jest.fn() } ) );

		act( () => result.current.handleChange( 'First' ) );
		await settle( 400 );
		act( () => result.current.handleChange( 'Second' ) );
		await settle( 400 );

		await act( async () => answers[ 1 ]( [ { label: 'Second St' } ] ) );
		await act( async () => answers[ 0 ]( [ { label: 'First St' } ] ) );

		expect( result.current.suggestions ).toEqual( [ { label: 'Second St' } ] );
	} );

	it.each( [
		[ 'says so when a search fails', 'Error', expect.stringContaining( 'temporarily unavailable' ) ],
		[ 'shows no error for a search that was canceled', 'AbortError', '' ],
	] )( '%s', async ( reason, name, message ) => {
		fetchAddressSuggestions.mockRejectedValue( Object.assign( new Error( 'No.' ), { name } ) );

		const { result } = renderHook( () => useAddressAutocomplete( { onChange: jest.fn() } ) );

		act( () => result.current.handleChange( 'First' ) );
		await settle( 400 );

		expect( result.current.suggestionError ).toEqual( message );
	} );

	it( 'stops a search that is still running when the field goes away', async () => {
		fetchAddressSuggestions.mockReturnValue( new Promise( () => {} ) );

		const { result, unmount } = renderHook( () => useAddressAutocomplete( { onChange: jest.fn() } ) );

		act( () => result.current.handleChange( 'First' ) );
		await settle( 400 );

		const [ , { signal } ] = fetchAddressSuggestions.mock.calls[ 0 ];

		expect( signal.aborted ).toBe( false );
		unmount();
		expect( signal.aborted ).toBe( true );
	} );
} );
