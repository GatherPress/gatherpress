/**
 * External dependencies
 */
import { beforeEach, describe, expect, it, jest } from '@jest/globals';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import { VenueComboboxProvider } from '@src/components/VenueComboboxProvider';
import { setEditor } from '../../fakes/occurrence-editor-data';

jest.mock( '@wordpress/data', () => require( '../../fakes/occurrence-editor-data' ) );
jest.mock( '@wordpress/core-data', () => ( { store: 'core' } ) );
jest.mock( '@src/components/VenueTermsCombobox', () => ( {
	VenueTermsCombobox: () => <div data-testid="terms" />,
} ) );
jest.mock( '@src/components/VenuePostsCombobox', () => ( {
	VenuePostsCombobox: () => <div data-testid="posts" />,
} ) );

/**
 * Which combobox the provider shows.
 *
 * @since TBD
 *
 * @return {string|null} `terms`, `posts` or null.
 */
const shown = () => screen.queryByTestId( 'terms' ) ? 'terms' : ( screen.queryByTestId( 'posts' ) && 'posts' );

describe( 'VenueComboboxProvider', () => {
	beforeEach( () => {
		setEditor();
	} );

	it( "picks a venue term in an occurrence's editor, for its event", () => {
		render( <VenueComboboxProvider search="" setSearch={ jest.fn() } /> );

		expect( shown() ).toBe( 'terms' );
	} );

	it( "picks a venue post in an occurrence's editor until its event loads", () => {
		setEditor( { series: null } );
		render( <VenueComboboxProvider search="" setSearch={ jest.fn() } /> );

		expect( shown() ).toBe( 'posts' );
	} );

	it( 'picks a venue term once the post types load', () => {
		setEditor( { loaded: false } );
		const { rerender } = render( <VenueComboboxProvider search="" setSearch={ jest.fn() } /> );

		expect( shown() ).toBe( 'posts' );

		setEditor();
		rerender( <VenueComboboxProvider search="" setSearch={ jest.fn() } /> );

		expect( shown() ).toBe( 'terms' );
	} );

	it( "follows a block's explicit context over the editor's", () => {
		render( <VenueComboboxProvider search="" setSearch={ jest.fn() } context={ { postType: 'post' } } /> );

		expect( shown() ).toBe( 'posts' );
	} );

	it( "picks a venue term for an event block's context outside an event's editor", () => {
		setEditor( { postType: 'page', series: null } );
		render(
			<VenueComboboxProvider search="" setSearch={ jest.fn() } context={ { postType: 'gatherpress_event' } } />,
		);

		expect( shown() ).toBe( 'terms' );
	} );
} );
