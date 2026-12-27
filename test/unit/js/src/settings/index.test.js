/**
 * External dependencies
 */
import { afterAll, beforeAll, describe, expect, it, jest } from '@jest/globals';
import { act, fireEvent, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { dateTimePreview } from '@src/helpers/datetime';
import { initNetworkAllowlist } from '@src/helpers/network-allowlist';
import { initFormatFields } from '@src/helpers/settings-format-field';
import { initShowIfDependencies } from '@src/helpers/settings-show-if';
import { initSettingsTools } from '@src/helpers/settings-tools';

jest.mock( '@src/components/Autocomplete', () => ( { attrs } ) => <p>Pick a { attrs.fieldOptions.type }</p> );
jest.mock( '@src/helpers/datetime', () => ( { dateTimePreview: jest.fn() } ) );
jest.mock( '@src/helpers/network-allowlist', () => ( { initNetworkAllowlist: jest.fn() } ) );
jest.mock( '@src/helpers/settings-format-field', () => ( { initFormatFields: jest.fn() } ) );
jest.mock( '@src/helpers/settings-show-if', () => ( { initShowIfDependencies: jest.fn() } ) );
jest.mock( '@src/helpers/settings-tools', () => ( { initSettingsTools: jest.fn() } ) );

describe( 'The settings page', () => {
	beforeAll( async () => {
		const mount = ( name, attrs ) => {
			const element = document.createElement( 'div' );

			element.dataset.gatherpress_component_name = name;
			element.dataset.gatherpress_component_attrs = JSON.stringify( attrs );
			document.body.append( element );
		};

		document.body.innerHTML = '<input name="events_slug" value="event" />';
		mount( 'autocomplete', { fieldOptions: { type: 'page' } } );
		mount( 'autocomplete', { fieldOptions: { type: 'user' } } );
		mount( 'urlrewrite-preview', {
			name: 'events_slug',
			value: 'event',
			suffix: 'sample-event',
			homeUrl: 'https://example.test',
		} );
		await act( async () => require( '@src/settings' ) );
	} );

	afterAll( () => {
		document.body.innerHTML = '';
	} );

	it( 'fills in every field that picks a page or people', () => {
		expect( screen.getByText( 'Pick a page' ) ).toBeTruthy();
		expect( screen.getByText( 'Pick a user' ) ).toBeTruthy();
	} );

	it( 'previews an address as its slug is typed', () => {
		const preview = document.querySelector( '[data-gatherpress_component_name="urlrewrite-preview"]' );

		expect( preview.textContent ).toBe( 'https://example.test/event/sample-event' );

		for ( const value of [ 'meet', 'meetup' ] ) {
			fireEvent.input( screen.getByRole( 'textbox' ), { target: { value } } );
			expect( preview.textContent ).toBe( `https://example.test/${ value }/sample-event` );
		}
	} );

	it( 'starts its other fields and tools', () => {
		for ( const start of [
			dateTimePreview,
			initShowIfDependencies,
			initFormatFields,
			initSettingsTools,
			initNetworkAllowlist,
		] ) {
			expect( start ).toHaveBeenCalledTimes( 1 );
		}
	} );
} );
