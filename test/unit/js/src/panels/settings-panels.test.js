/**
 * External dependencies
 */
import { afterEach, beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { SlotFillProvider } from '@wordpress/components';
import { addFilter, removeFilter } from '@wordpress/hooks';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import { EventPluginDocumentSettings } from '@src/panels/event-settings/slot';
import { RsvpPluginDocumentSettings } from '@src/panels/rsvp-settings/slot';
import { VenuePluginDocumentSettings } from '@src/panels/venue-settings/slot';
import AnonymousRsvpPanel from '@src/panels/rsvp-settings/anonymous-rsvp';
import CapacityPanel from '@src/panels/rsvp-settings/capacity';
import EnableOpenRsvpPanel from '@src/panels/rsvp-settings/enable-open-rsvp';
import EnableRsvpPanel from '@src/panels/rsvp-settings/enable-rsvp';
import GuestLimitPanel from '@src/panels/rsvp-settings/guest-limit';
import OnlineEventPanel from '@src/panels/venue-settings/online-event';
import VenueInformationPanel from '@src/panels/venue-settings/venue-information';

/**
 * The post type being edited, its editor, and what runs once the page has loaded.
 *
 * @since TBD
 * @type {Object}
 */
const mockState = { ready: [] };
const mockTogglePanel = jest.fn();

jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ) );
jest.mock( '@wordpress/dom-ready', () => ( callback ) => mockState.ready.push( callback ) );
jest.mock( '@wordpress/data', () => {
	const editor = () =>
		mockState.hasEditor
			? {
				getCurrentPostType: () => mockState.postType,
				isEditorPanelOpened: () => mockState.isOpen,
				toggleEditorPanelOpened: mockTogglePanel,
			}
			: null;

	return { dispatch: editor, select: editor, useSelect: ( callback ) => callback( editor ) };
} );
jest.mock( '@wordpress/editor', () => ( {
	PluginDocumentSettingPanel: ( { title, children } ) => <section aria-label={ title }>{ children }</section>,
} ) );
jest.mock( '@wordpress/components', () => {
	const { createContext, useContext, useEffect, useState } = jest.requireActual( 'react' );
	const Fills = createContext();

	return {
		__experimentalVStack: ( { children } ) => children,
		PanelRow: ( { className, children } ) => <div className={ className }>{ children }</div>,
		SlotFillProvider: ( { children } ) => {
			const [ fills, setFills ] = useState( {} );

			return <Fills.Provider value={ { fills, setFills } }>{ children }</Fills.Provider>;
		},
		createSlotFill: ( name ) => ( {
			Slot: () => useContext( Fills )?.fills[ name ] ?? null,
			Fill: ( { children } ) => {
				const { setFills } = useContext( Fills );

				useEffect( () => setFills( { [ name ]: children } ), [] ); // eslint-disable-line react-hooks/exhaustive-deps

				return null;
			},
		} ),
	};
} );
jest.mock( '@src/helpers/event', () => ( { isEventPostType: () => 'production' === mockState.postType } ) );
jest.mock( '@src/helpers/venue', () => ( { isVenuePostType: () => 'stage' === mockState.postType } ) );
jest.mock( '@src/helpers/editor', () => ( {
	usePostTypeLabel: ( label, postType, fallback ) =>
		( { production: 'Production', stage: 'Stage' } )[ postType ] ?? fallback,
} ) );
jest.mock( '@src/panels/event-settings/datetime-range', () => () => 'Date and time' );
jest.mock( '@src/panels/event-settings/notify-members', () => () => 'Notify members' );
jest.mock( '@src/panels/venue-settings/fill', () => () => 'Venue of an event' );
jest.mock( '@src/components/VenueInformation', () => () => 'Venue information' );
jest.mock( '@src/components/OnlineEvent', () => () => 'Online event' );
jest.mock( '@src/components/AnonymousRsvp', () => () => 'Anonymous RSVP' );
jest.mock( '@src/components/Capacity', () => () => 'Capacity' );
jest.mock( '@src/components/EnableOpenRsvp', () => () => 'Open RSVP' );
jest.mock( '@src/components/EnableRsvp', () => () => 'RSVP' );
jest.mock( '@src/components/GuestLimit', () => () => 'Guest limit' );

require( '@src/panels/event-settings' );
require( '@src/panels/venue-settings' );

const plugins = Object.fromEntries( registerPlugin.mock.calls.map( ( [ name, { render: Panel } ] ) => [ name, Panel ] ) );
const EventSettings = plugins[ 'gatherpress-event-settings' ];
const VenueSettings = plugins[ 'gatherpress-venue-settings' ];

beforeEach( () => {
	Object.assign( mockState, { postType: 'production', hasEditor: true, isOpen: false } );
	mockTogglePanel.mockClear();
} );

describe( 'The Event settings panel', () => {
	afterEach( () => removeFilter( 'gatherpress.eventSettingsPanelTitle', 'test/title' ) );

	it( "is named after the event's post type, with its settings and those plugins add", () => {
		render(
			<SlotFillProvider>
				<EventSettings />
				<EventPluginDocumentSettings className="mine">From a plugin</EventPluginDocumentSettings>
			</SlotFillProvider>,
		);

		const panel = screen.getByRole( 'region', { name: 'Production settings' } );

		expect( panel.textContent ).toContain( 'Date and time' );
		expect( panel.textContent ).toContain( 'Notify members' );
		expect( panel.querySelector( '.mine' ).textContent ).toBe( 'From a plugin' );
	} );

	it( 'takes another title from a plugin', () => {
		addFilter( 'gatherpress.eventSettingsPanelTitle', 'test/title', ( title, postType ) => `${ title } (${ postType })` );
		render( <EventSettings /> );

		expect( screen.getByRole( 'region', { name: 'Production settings (production)' } ) ).toBeTruthy();
	} );

	it( 'shows only while editing an event', () => {
		mockState.postType = 'page';
		expect( render( <EventSettings /> ).container.innerHTML ).toBe( '' );

		mockState.hasEditor = false;
		expect( render( <EventSettings /> ).container.innerHTML ).toBe( '' );
	} );

	it( 'opens when the editor starts, unless it is open or there is no editor', () => {
		const start = () => mockState.ready.forEach( ( callback ) => callback() );

		start();
		expect( mockTogglePanel ).toHaveBeenCalledWith( 'gatherpress-event-settings/gatherpress-event-settings' );

		mockTogglePanel.mockClear();
		mockState.isOpen = true;
		start();
		mockState.hasEditor = false;
		start();
		expect( mockTogglePanel ).not.toHaveBeenCalled();
	} );
} );

describe( 'The Venue settings panel', () => {
	it( "is named after the venue's post type, with its settings and those plugins add", () => {
		mockState.postType = 'stage';
		render(
			<SlotFillProvider>
				<VenueSettings />
				<VenuePluginDocumentSettings>From a plugin</VenuePluginDocumentSettings>
			</SlotFillProvider>,
		);

		const panel = screen.getByRole( 'region', { name: 'Stage settings' } );

		expect( panel.textContent ).toContain( 'Venue information' );
		expect( panel.textContent ).toContain( 'From a plugin' );
	} );

	it( 'shows only while editing a venue', () => {
		expect( render( <VenueSettings /> ).container.innerHTML ).toBe( '' );

		mockState.hasEditor = false;
		expect( render( <VenueSettings /> ).container.innerHTML ).toBe( '' );
	} );

	it( "adds an event's venue to the event's editor", () => {
		expect( plugins[ 'gatherpress-venue-settings-at-events' ]() ).toBe( 'Venue of an event' );
	} );
} );

describe( 'The parts of the settings panels', () => {
	it.each( [
		[ 'Anonymous RSVP', AnonymousRsvpPanel ],
		[ 'Capacity', CapacityPanel ],
		[ 'Open RSVP', EnableOpenRsvpPanel ],
		[ 'RSVP', EnableRsvpPanel ],
		[ 'Guest limit', GuestLimitPanel ],
		[ 'Online event', OnlineEventPanel ],
		[ 'Venue information', VenueInformationPanel ],
	] )( 'each show their own setting: %s', ( setting, Panel ) => {
		expect( render( <Panel /> ).container.textContent ).toBe( setting );
	} );

	it( 'let a plugin add to the RSVP settings', () => {
		render(
			<SlotFillProvider>
				<RsvpPluginDocumentSettings.Slot />
				<RsvpPluginDocumentSettings>From a plugin</RsvpPluginDocumentSettings>
			</SlotFillProvider>,
		);

		expect( screen.getByText( 'From a plugin' ) ).toBeTruthy();
	} );
} );
