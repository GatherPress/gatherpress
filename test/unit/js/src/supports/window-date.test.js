/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import '@testing-library/jest-dom';
import { render, renderHook, screen } from '@testing-library/react';

jest.mock( '@wordpress/data', () => ( { select: jest.fn(), useSelect: jest.fn() } ) );
jest.mock( '@wordpress/hooks', () => ( { addFilter: jest.fn() } ) );
jest.mock( '@wordpress/compose', () => ( {
	createHigherOrderComponent: ( component ) => component,
} ) );
jest.mock( '@src/helpers/datetime', () => ( {
	createMomentWithTimezone: jest.requireActual( 'moment' ).tz,
	getTimezone: ( timezone ) => timezone,
	removeNonTimePHPFormatChars: () => '',
} ) );
jest.mock( '@src/components/RsvpWindow', () => ( {
	opensBeforeMeta: () => 'gatherpress_rsvp_opens_before',
	closesBeforeMeta: () => 'gatherpress_rsvp_closes_before',
} ) );
jest.mock( '@src/blocks/event-date/helpers', () => ( {
	isTimezoneAppended: jest.fn( () => false ),
	resolveEventDateData: jest.fn( () => ( {
		dateTimeStart: '2099-01-05 19:00:00',
		timezone: 'America/New_York',
	} ) ),
	withOccurrence: jest.fn( ( data ) => data ),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn(),
	getFromSettings: jest.fn(),
} ) );
jest.mock( '@src/helpers/event', () => ( { findEventPostById: jest.fn() } ) );

/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { findEventPostById } from '@src/helpers/event';
import {
	WindowDateContext,
	WindowDateProvider,
	useUnsetStateReset,
	withWindowDate,
} from '@src/supports/window-date';

const meta = ( opens, closes = '' ) => ( {
	gatherpress_rsvp_opens_before: opens,
	gatherpress_rsvp_closes_before: closes,
} );
const Block = withWindowDate( ( { attributes, children } ) => (
	<div>
		{ attributes?.content }
		{ children }
	</div>
) );
const paragraph = ( props ) => (
	<Block name="core/paragraph" attributes={ { content: 'On [F j]' } } { ...props } />
);

describe( 'RSVP window dates in the editor', () => {
	let editor;

	beforeEach( () => {
		editor = {
			getCurrentPostId: () => 5,
			getEditedPostAttribute: () => meta( '30*24' ),
		};
		useSelect.mockImplementation( ( callback ) => callback( () => editor ) );
		findEventPostById.mockReturnValue( { meta: meta( '1*24' ) } );
	} );

	it( 'shows the date, and the format while the block is selected', () => {
		const tree = ( isSelected ) => (
			<WindowDateProvider attributes={ {} } context={ { postId: 5 } } state="not_open_yet">
				{ paragraph( { isSelected } ) }
			</WindowDateProvider>
		);
		const { rerender } = render( tree( false ) );

		expect( screen.getByText( 'On December 6' ) ).toBeInTheDocument();
		rerender( tree( true ) );
		expect( screen.getByText( 'On [F j]' ) ).toBeInTheDocument();
	} );

	it( 'uses the event the block is set to, or its row in a list', () => {
		render(
			<>
				<WindowDateProvider attributes={ { postId: 9 } } context={ { postId: 5 } } state="not_open_yet">
					{ paragraph() }
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ { postId: 5, queryId: 0 } } state="not_open_yet">
					{ paragraph() }
				</WindowDateProvider>
			</>,
		);

		expect( screen.getAllByText( 'On January 4' ) ).toHaveLength( 2 );
	} );

	it( 'keeps the format when nothing says when RSVPs open', () => {
		findEventPostById.mockReturnValue( null );
		editor = null;
		render(
			<>
				{ paragraph() }
				<WindowDateProvider attributes={ {} } context={ {} } state="not_open_yet">
					{ paragraph() }
				</WindowDateProvider>
				<WindowDateProvider attributes={ { postId: 9 } } context={ {} } state="not_open_yet">
					{ paragraph( { attributes: {} } ) }
					{ paragraph() }
				</WindowDateProvider>
			</>,
		);

		expect( screen.getAllByText( 'On [F j]' ) ).toHaveLength( 3 );
	} );

	it( 'tells an event without an opening or a closing from one it cannot ask', () => {
		const Unset = () => (
			<WindowDateContext.Consumer>{ ( { unsetStates } ) => (
				<p>{ `${ unsetStates.not_open_yet } ${ unsetStates.closed }` }</p>
			) }</WindowDateContext.Consumer>
		);

		editor.getEditedPostAttribute = () => meta( '' );
		findEventPostById.mockReturnValue( { meta: meta( '1*24' ) } );
		render(
			<>
				<WindowDateProvider attributes={ {} } context={ { postId: 5 } }>
					<Unset />
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ {} }>
					<Unset />
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ { postId: 5, queryId: 0 } }>
					<Unset />
				</WindowDateProvider>
				<WindowDateProvider attributes={ { postId: 9 } } context={ { queryId: 0 } }>
					<Unset />
				</WindowDateProvider>
			</>,
		);

		// Every row of a list shares its block, so a row decides only when the block is set to one event.
		expect( screen.getAllByText( /true|false/ ).map( ( { textContent } ) => textContent ) ).toEqual( [
			'true true',
			'false false',
			'false false',
			'false true',
		] );
	} );

	it( 'resets a status only once its event no longer has it', () => {
		const reset = jest.fn();
		const { rerender } = renderHook(
			( [ unsetStates, current ] ) => useUnsetStateReset( unsetStates, current, reset ),
			{ initialProps: [ { closed: false }, 'closed' ] },
		);

		rerender( [ { closed: true }, 'past' ] );
		expect( reset ).not.toHaveBeenCalled();
		rerender( [ { closed: true }, 'closed' ] );
		expect( reset ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows when RSVPs closed in what is for then', () => {
		editor.getEditedPostAttribute = () => meta( '30*24', '2*24' );
		const notice = { metadata: { gatherpressRsvpFormVisibility: { whenClosed: 'show' } } };

		render(
			<>
				<WindowDateProvider attributes={ {} } context={ { postId: 5 } } state="closed">
					{ paragraph() }
					{ paragraph( { attributes: {} } ) }
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ { postId: 5 } }>
					{ paragraph( { attributes: { ...notice, content: 'Own [F j]' } } ) }
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ { postId: 5 } } preview="closed">
					{ paragraph( {
						attributes: {
							metadata: {
								gatherpressRsvpFormVisibility: { whenNotOpenYet: 'show', whenClosed: 'show' },
							},
							content: 'Both [F j]',
						},
					} ) }
				</WindowDateProvider>
				<WindowDateProvider attributes={ {} } context={ { postId: 5 } } state="no_status">
					{ paragraph( { attributes: { content: 'Default [F j]' } } ) }
				</WindowDateProvider>
			</>,
		);

		expect( screen.getByText( 'On January 3' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Own January 3' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Both January 3' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Default [F j]' ) ).toBeInTheDocument();
	} );

	it( 'fills only what a form shows before RSVPs open', () => {
		const notice = { metadata: { gatherpressRsvpFormVisibility: { whenNotOpenYet: 'show' } } };

		render(
			<WindowDateProvider attributes={ {} } context={ { postId: 5 } }>
				{ paragraph( { attributes: { content: 'Field [F j]' } } ) }
				{ paragraph( { attributes: { ...notice, content: 'Own [F j]' } } ) }
				<Block name="core/group" attributes={ notice }>
					{ paragraph() }
					<Block name="core/code" attributes={ { content: 'Code [F j]' } } />
				</Block>
			</WindowDateProvider>,
		);

		expect( screen.getByText( 'Field [F j]' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Own December 6' ) ).toBeInTheDocument();
		expect( screen.getByText( 'On December 6' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Code [F j]' ) ).toBeInTheDocument();
	} );
} );
