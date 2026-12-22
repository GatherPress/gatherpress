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
	OPENS_BEFORE_META: 'gatherpress_rsvp_opens_before',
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
	OpeningContext,
	OpeningProvider,
	useNotOpenReset,
	withOpeningDate,
} from '@src/supports/opening-date';

const meta = ( value ) => ( { gatherpress_rsvp_opens_before: value } );
const Block = withOpeningDate( ( { attributes, children } ) => (
	<div>
		{ attributes?.content }
		{ children }
	</div>
) );
const paragraph = ( props ) => (
	<Block name="core/paragraph" attributes={ { content: 'On [F j]' } } { ...props } />
);

describe( 'opening date in the editor', () => {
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
			<OpeningProvider attributes={ {} } context={ { postId: 5 } } isNotOpen>
				{ paragraph( { isSelected } ) }
			</OpeningProvider>
		);
		const { rerender } = render( tree( false ) );

		expect( screen.getByText( 'On December 6' ) ).toBeInTheDocument();
		rerender( tree( true ) );
		expect( screen.getByText( 'On [F j]' ) ).toBeInTheDocument();
	} );

	it( 'uses the event the block is set to, or its row in a list', () => {
		render(
			<>
				<OpeningProvider attributes={ { postId: 9 } } context={ { postId: 5 } } isNotOpen>
					{ paragraph() }
				</OpeningProvider>
				<OpeningProvider attributes={ {} } context={ { postId: 5, queryId: 0 } } isNotOpen>
					{ paragraph() }
				</OpeningProvider>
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
				<OpeningProvider attributes={ {} } context={ {} } isNotOpen>
					{ paragraph() }
				</OpeningProvider>
				<OpeningProvider attributes={ { postId: 9 } } context={ {} } isNotOpen>
					{ paragraph( { attributes: {} } ) }
					{ paragraph() }
				</OpeningProvider>
			</>,
		);

		expect( screen.getAllByText( 'On [F j]' ) ).toHaveLength( 3 );
	} );

	it( 'tells an event that is always open from one it cannot ask', () => {
		const Unset = () => (
			<OpeningContext.Consumer>{ ( { isUnset } ) => <p>{ String( isUnset ) }</p> }</OpeningContext.Consumer>
		);

		editor.getEditedPostAttribute = () => meta( '' );
		findEventPostById.mockReturnValue( { meta: meta( '' ) } );
		render(
			<>
				<OpeningProvider attributes={ {} } context={ { postId: 5 } }>
					<Unset />
				</OpeningProvider>
				<OpeningProvider attributes={ {} } context={ {} }>
					<Unset />
				</OpeningProvider>
				<OpeningProvider attributes={ {} } context={ { postId: 5, queryId: 0 } }>
					<Unset />
				</OpeningProvider>
				<OpeningProvider attributes={ { postId: 9 } } context={ { queryId: 0 } }>
					<Unset />
				</OpeningProvider>
			</>,
		);

		// Every row of a list shares its block, so a row decides only when the block is set to one event.
		expect( screen.getAllByText( /true|false/ ).map( ( { textContent } ) => textContent ) ).toEqual( [
			'true',
			'false',
			'false',
			'true',
		] );
	} );

	it( 'resets only the not open status, once the event is always open', () => {
		const reset = jest.fn();
		const { rerender } = renderHook(
			( [ isAlwaysOpen, current ] ) => useNotOpenReset( isAlwaysOpen, current, reset ),
			{ initialProps: [ false, 'not_open' ] },
		);

		rerender( [ true, 'past' ] );
		expect( reset ).not.toHaveBeenCalled();
		rerender( [ true, 'not_open' ] );
		expect( reset ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'fills only what a form shows before RSVPs open', () => {
		const notice = { metadata: { gatherpressRsvpFormVisibility: { whenNotOpen: 'show' } } };

		render(
			<OpeningProvider attributes={ {} } context={ { postId: 5 } }>
				{ paragraph( { attributes: { content: 'Field [F j]' } } ) }
				{ paragraph( { attributes: { ...notice, content: 'Own [F j]' } } ) }
				<Block name="core/group" attributes={ notice }>
					{ paragraph() }
					<Block name="core/code" attributes={ { content: 'Code [F j]' } } />
				</Block>
			</OpeningProvider>,
		);

		expect( screen.getByText( 'Field [F j]' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Own December 6' ) ).toBeInTheDocument();
		expect( screen.getByText( 'On December 6' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Code [F j]' ) ).toBeInTheDocument();
	} );
} );
