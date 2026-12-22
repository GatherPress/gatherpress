/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

jest.mock( '@src/helpers/editor-settings', () => ( {
	getFromConfig: jest.fn(),
	getFromSettings: jest.fn(),
} ) );

/**
 * Internal dependencies
 */
import STANDARD_RSVP_FORM_TEMPLATE from '@src/blocks/rsvp-form/templates/standard-rsvp-form';
import { shouldHideBlock } from '@src/blocks/rsvp-form/visibility';

describe( 'Standard RSVP Form template', () => {
	it.each( [
		[ 'open', 'not_open_yet' ],
		[ 'closed', 'closed' ],
	] )( 'shows when RSVPs %s only then', ( verb, state ) => {
		const [ , attributes ] = STANDARD_RSVP_FORM_TEMPLATE.find( ( [ , , inner ] ) =>
			inner?.some( ( [ , { content } ] ) => content?.startsWith( `RSVPs ${ verb } on [` ) ),
		);
		const visibility = attributes.metadata.gatherpressRsvpFormVisibility;

		expect( shouldHideBlock( visibility, state ) ).toBe( false );
		expect( shouldHideBlock( visibility, 'default' ) ).toBe( true );
	} );
} );
