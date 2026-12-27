/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Edit from '@src/blocks/online-event/edit';
import { ONLINE_TERM_ID, setEditor } from '../../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@wordpress/block-editor', () => ( {
	BlockContextProvider: ( { children } ) => children,
	InnerBlocks: () => null,
	InspectorControls: ( { children } ) => children,
	useBlockProps: ( props ) => props,
} ) );
jest.mock( '@wordpress/components', () => ( {
	PanelBody: ( { children } ) => children,
	TextControl: () => null,
	ToggleControl: ( { label, checked } ) => (
		<input type="checkbox" aria-label={ label } checked={ checked } readOnly />
	),
	__experimentalVStack: ( { children } ) => children,
} ) );

/**
 * The block's online toggle.
 *
 * @since TBD
 *
 * @return {HTMLElement} The toggle.
 */
const toggle = () => screen.getByRole( 'checkbox', { name: 'This is an online Event' } );

describe( 'Online Event edit in an occurrence editor', () => {
	beforeEach( () => {
		// The occurrence (55) is in person; its event (10) is saved as online.
		setEditor( { venueTerms: [ 7 ], savedTerms: { 10: [ ONLINE_TERM_ID ] } } );
	} );

	it( 'reads an event chosen by postId as saved, not as the occurrence being edited', () => {
		render( <Edit attributes={ { postId: 10 } } context={ { postType: 'gatherpress_event' } } /> );

		expect( toggle() ).toBeChecked();
	} );

	it( "reads the occurrence's own live terms for the event it inherits", () => {
		setEditor( { venueTerms: [ ONLINE_TERM_ID ], savedTerms: { 10: [ 7 ] } } );
		render( <Edit attributes={ {} } context={ { postId: 10, postType: 'gatherpress_event' } } /> );

		expect( toggle() ).toBeChecked();
	} );

	it( 'reads live terms when the chosen post is the one being edited', () => {
		setEditor( { postType: 'gatherpress_event', postId: 10, series: null, venueTerms: [ ONLINE_TERM_ID ] } );
		render( <Edit attributes={ { postId: 10 } } context={ { postType: 'gatherpress_event' } } /> );

		expect( toggle() ).toBeChecked();
	} );
} );
