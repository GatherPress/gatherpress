/**
 * External dependencies
 */
import { describe, expect, it, jest } from '@jest/globals';

jest.mock( '@src/helpers/editor-settings', () => ( { getFromSettings: jest.fn() } ) );

/**
 * Internal dependencies
 */
import STANDARD_RSVP_FORM_TEMPLATE from '@src/blocks/rsvp-form/templates/standard-rsvp-form';
import { shouldHideBlock } from '@src/blocks/rsvp-form/visibility';

describe( 'Standard RSVP Form template', () => {
	it( 'shows when RSVPs open only before they do', () => {
		const [ , attributes ] = STANDARD_RSVP_FORM_TEMPLATE.find( ( [ , , inner ] ) =>
			inner?.some( ( [ , { content } ] ) => content?.startsWith( 'RSVPs open on [' ) ),
		);
		const visibility = attributes.metadata.gatherpressRsvpFormVisibility;

		expect( shouldHideBlock( visibility, 'not_open_yet' ) ).toBe( false );
		expect( shouldHideBlock( visibility, 'default' ) ).toBe( true );
	} );
} );
