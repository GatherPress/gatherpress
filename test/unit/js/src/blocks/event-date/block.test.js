/**
 * External dependencies
 */
import { afterAll, beforeAll, describe, expect, it } from '@jest/globals';

/**
 * WordPress dependencies
 */
import { createBlock, registerBlockType, serialize, unregisterBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from '../../../../../../src/blocks/event-date/block.json';

/**
 * The Event Date block's saved markup.
 *
 * @since TBD
 */
describe( 'Event Date block markup', () => {
	beforeAll( () => {
		// A core category, since the plugin registers its own only in the editor.
		registerBlockType( { ...metadata, category: 'widgets' }, { edit: () => null, save: () => null } );
	} );

	afterAll( () => {
		unregisterBlockType( metadata.name );
	} );

	it( 'keeps showRepeat when it is turned on, so a calendar cell shows the sentence', () => {
		expect( serialize( createBlock( metadata.name, { showRepeat: true } ) ) ).toContain( '"showRepeat":true' );
		expect( serialize( createBlock( metadata.name, { showRepeat: false } ) ) ).toContain( '"showRepeat":false' );
		expect( serialize( createBlock( metadata.name ) ) ).not.toContain( 'showRepeat' );
	} );
} );
