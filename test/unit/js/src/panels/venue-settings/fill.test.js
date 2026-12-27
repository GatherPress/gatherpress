/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import VenuePluginFill from '@src/panels/venue-settings/fill';
import { setEditor } from '../../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/components', () => ( {
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
} ) );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { title, children } ) => (
		<section aria-label={ title }>{ children }</section>
	),
} ) );
jest.mock( '@src/panels/venue-settings/slot', () => ( {
	VenuePluginDocumentSettings: { Slot: () => <div data-testid="venue-slot" /> },
} ) );
jest.mock( '@src/panels/venue-settings/online-event', () => () => <div data-testid="online-event" /> );

describe( 'VenuePluginFill', () => {
	beforeEach( () => {
		setEditor();
	} );

	it( "shows the venue and online link in an occurrence's editor", () => {
		render( <VenuePluginFill /> );

		expect( screen.getByRole( 'region', { name: 'Venue settings' } ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'venue-slot' ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'online-event' ) ).toBeInTheDocument();
	} );

	it( "shows nothing in an occurrence's editor until its event loads", () => {
		setEditor( { series: null } );
		const { container } = render( <VenuePluginFill /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows the panel once the post types load', () => {
		setEditor( { loaded: false } );
		const { container, rerender } = render( <VenuePluginFill /> );

		expect( container ).toBeEmptyDOMElement();

		setEditor();
		rerender( <VenuePluginFill /> );

		expect( screen.getByTestId( 'venue-slot' ) ).toBeInTheDocument();
	} );

	it( 'shows nothing outside an event', () => {
		setEditor( { postType: 'page', series: null } );
		const { container } = render( <VenuePluginFill /> );

		expect( container ).toBeEmptyDOMElement();
	} );
} );
