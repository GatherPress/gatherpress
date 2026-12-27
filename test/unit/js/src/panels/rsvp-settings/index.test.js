/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * WordPress dependencies
 */
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import '@src/panels/rsvp-settings';
import { getFromSettings } from '@src/helpers/editor-settings';
import { setEditor } from '../../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@wordpress/components', () => ( {
	__experimentalVStack: ( { children } ) => <div>{ children }</div>,
} ) );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { title, children } ) => (
		<section aria-label={ title }>{ children }</section>
	),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	...jest.requireActual( '@src/helpers/editor-settings' ),
	getFromSettings: jest.fn(),
} ) );
jest.mock( '@src/panels/rsvp-settings/slot', () => ( {
	RsvpPluginDocumentSettings: { Slot: () => null },
} ) );
jest.mock( '@src/panels/rsvp-settings/anonymous-rsvp', () => () => null );
jest.mock( '@src/panels/rsvp-settings/enable-open-rsvp', () => () => <div data-testid="open-rsvp" /> );
jest.mock( '@src/panels/rsvp-settings/enable-rsvp', () => () => <div data-testid="enable-rsvp" /> );
jest.mock( '@src/panels/rsvp-settings/guest-limit', () => () => null );
jest.mock( '@src/panels/rsvp-settings/capacity', () => () => <div data-testid="capacity" /> );

/**
 * The panel, as registered.
 *
 * @since TBD
 * @type {Function}
 */
const RsvpSettings = registerPlugin.mock.calls.find( ( [ name ] ) => 'gatherpress-rsvp-settings' === name )[ 1 ].render;

describe( 'RsvpSettings', () => {
	beforeEach( () => {
		setEditor();
		getFromSettings.mockReturnValue( undefined );
	} );

	it( "shows in an occurrence's editor, for its event", () => {
		render( <RsvpSettings /> );

		expect( screen.getByRole( 'region', { name: 'RSVP settings' } ) ).toBeInTheDocument();
		expect( screen.getByTestId( 'capacity' ) ).toBeInTheDocument();
	} );

	it( "shows nothing in an occurrence's editor until its event loads", () => {
		setEditor( { series: null } );
		const { container } = render( <RsvpSettings /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows once the post types load', () => {
		setEditor( { loaded: false } );
		const { container, rerender } = render( <RsvpSettings /> );

		expect( container ).toBeEmptyDOMElement();

		setEditor();
		rerender( <RsvpSettings /> );

		expect( screen.getByTestId( 'capacity' ) ).toBeInTheDocument();
	} );

	it( 'shows nothing outside an event', () => {
		setEditor( { postType: 'page', series: null } );
		const { container } = render( <RsvpSettings /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows nothing when RSVPs are off for the site', () => {
		getFromSettings.mockImplementation( ( key ) => ( 'rsvpMode' === key ? 'disabled' : undefined ) );
		const { container } = render( <RsvpSettings /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it.each( [
		[ 'on for all', 'enabled', false ],
		[ 'per event, on to start', 'per_event_enabled', true ],
		[ 'per event, off to start', 'per_event_disabled', true ],
	] )( 'has a switch for RSVPs only when the site leaves it to each event: %s', ( _, mode, isShown ) => {
		getFromSettings.mockImplementation( ( key ) => ( 'rsvpMode' === key ? mode : undefined ) );
		render( <RsvpSettings /> );

		expect( !! screen.queryByTestId( 'enable-rsvp' ) ).toBe( isShown );
	} );

	it.each( [ true, false ] )( 'offers Open RSVP only when the site allows it: %s', ( isAllowed ) => {
		getFromSettings.mockImplementation( ( key ) => ( 'enableOpenRsvp' === key ? isAllowed : undefined ) );
		render( <RsvpSettings /> );

		expect( !! screen.queryByTestId( 'open-rsvp' ) ).toBe( isAllowed );
	} );
} );
