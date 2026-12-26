/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { fireEvent, render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import AnonymousRsvp from '@src/components/AnonymousRsvp';
import { getFromSettings } from '@src/helpers/editor-settings';

/**
 * The event being edited.
 *
 * @since TBD
 * @type {Object}
 */
let mockEvent;
const mockEditPost = jest.fn();
const mockUnlockPostSaving = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { editPost: mockEditPost, unlockPostSaving: mockUnlockPostSaving } ),
	useSelect: ( callback ) =>
		callback( () => ( {
			getEditedPostAttribute: () => mockEvent.meta,
			isCleanNewPost: () => mockEvent.isNew,
		} ) ),
} ) );
jest.mock( '@wordpress/components', () => ( {
	CheckboxControl: ( { label, checked, onChange } ) => (
		<input
			type="checkbox"
			aria-label={ label }
			checked={ checked }
			onChange={ ( event ) => onChange( event.target.checked ) }
		/>
	),
} ) );
jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: jest.fn() } ) );

/**
 * Shows the setting.
 *
 * @since TBD
 *
 * @param {Object}  event       The event.
 * @param {boolean} siteDefault Whether the site turns it on for new events.
 *
 * @return {HTMLElement} The checkbox.
 */
const show = ( event, siteDefault = false ) => {
	mockEvent = event;
	getFromSettings.mockReturnValue( siteDefault );
	render( <AnonymousRsvp /> );

	return screen.getByRole( 'checkbox', { name: 'Enable Anonymous RSVP' } );
};

describe( 'The Anonymous RSVP setting of an event', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( "starts a new event with the site's default, and saves it when it's on", () => {
		expect( show( { isNew: true }, true ) ).toBeChecked();
		expect( mockEditPost ).toHaveBeenCalledWith( { meta: { gatherpress_enable_anonymous_rsvp: true } } );
	} );

	it( 'changes nothing on a new event when the default is off', () => {
		expect( show( { isNew: true } ) ).not.toBeChecked();
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it.each( [
		[ 'on', { gatherpress_enable_anonymous_rsvp: 1 }, false ],
		[ 'off', { gatherpress_enable_anonymous_rsvp: 0 }, true ],
		[ 'off without a value', undefined, true ],
	] )( "keeps a saved event's own choice: %s", ( choice, meta, siteDefault ) => {
		expect( show( { isNew: false, meta }, siteDefault ).checked ).toBe( 'on' === choice );
		expect( mockEditPost ).not.toHaveBeenCalled();
	} );

	it( 'saves a change, and lets the event be saved', () => {
		const checkbox = show( { isNew: false, meta: {} } );

		fireEvent.click( checkbox );
		expect( checkbox ).toBeChecked();
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { gatherpress_enable_anonymous_rsvp: true } } );

		fireEvent.click( checkbox );
		expect( mockEditPost ).toHaveBeenLastCalledWith( { meta: { gatherpress_enable_anonymous_rsvp: false } } );
		expect( mockUnlockPostSaving ).toHaveBeenCalledTimes( 2 );
	} );
} );
